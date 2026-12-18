<?php

namespace Lle\EntityFileBundle\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Lle\EntityFileBundle\Entity\EntityFileInterface;
use Lle\EntityFileBundle\Service\EntityFileLoader;
use Lle\EntityFileBundle\Service\EntityFileManager;
use League\Flysystem\UnableToReadFile;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route("/lle-entity-file")]
class EntityFileController extends AbstractController
{
    // English message used as the translation key, so that it is also the message without translator
    private const REFUSED_TYPE_MESSAGE = "This file type is not accepted.";
    private const REFUSED_TYPE_WITH_EXTENSIONS_MESSAGE = "This file type is not accepted. Accepted extensions: %extensions%.";

    private const NAME_TOO_LONG_MESSAGE = "This file name is too long: %max% characters at most.";
    private const TOO_LARGE_MESSAGE = "This file is too large: %max% at most.";
    private const UPLOAD_FAILED_MESSAGE = "This file could not be uploaded.";
    private const TOO_MANY_FILES_MESSAGE = "This entity cannot have more than %max% files.";

    public function __construct(
        private EntityManagerInterface $em,
        private EntityFileLoader $entityFileLoader,
        private ?TranslatorInterface $translator = null,
        private ?LoggerInterface $logger = null,
    )
    {
    }

    #[Route("/{configName}/{id}", methods: ["GET"])]
    public function read(string $configName, mixed $id): StreamedResponse
    {
        $manager = $this->entityFileLoader->get($configName);
        $entityFile = $this->loadAuthorized($manager, "role", ["id" => $id]);

        return $this->getStreamedResponse($entityFile, $manager);
    }

    #[Route("/{configName}", methods: ["GET"])]
    public function readByPath(string $configName, Request $request): StreamedResponse
    {
        $manager = $this->entityFileLoader->get($configName);
        $entityFile = $this->loadAuthorized($manager, "role", ["path" => $request->query->get("path")]);

        return $this->getStreamedResponse($entityFile, $manager);
    }

    #[Route("/{configName}/{id}", methods: ["DELETE"])]
    public function delete(string $configName, mixed $id): JsonResponse
    {
        $manager = $this->entityFileLoader->get($configName);
        $entityFile = $this->loadAuthorized($manager, "role_delete", ["id" => $id]);

        $manager->delete($entityFile);

        return new JsonResponse();
    }

    #[Route("/{configName}", methods: ["DELETE"])]
    public function deleteByPath(string $configName, Request $request): JsonResponse
    {
        $manager = $this->entityFileLoader->get($configName);
        $entityFile = $this->loadAuthorized($manager, "role_delete", ["path" => $request->query->get("path")]);

        $manager->delete($entityFile);

        return new JsonResponse();
    }

    /**
     * Load a file of this configuration and check the role against the entity it is attached to,
     * which is the subject the voters of the application know (its client, its owner...),
     * and then against the file itself.
     *
     * @param "role"|"role_delete" $roleKey the option holding the role to check
     * @param array{id: mixed}|array{path: mixed} $criteria the file to load, by id or by path
     * @throws NotFoundHttpException if the file, or the entity it is attached to, does not exist
     */
    private function loadAuthorized(EntityFileManager $manager, string $roleKey, array $criteria): EntityFileInterface
    {
        $config = $manager->getConfig();
        $configName = $manager->getConfigName();

        /** @var class-string $entityFileClass */
        $entityFileClass = $config["entity_file_class"];
        $repository = $this->em->getRepository($entityFileClass);

        /** @var EntityFileInterface|null $entityFile */
        $entityFile = array_key_exists("id", $criteria)
            ? $repository->find($criteria["id"])
            : $repository->findOneBy(["path" => $criteria["path"], "configName" => $configName]);

        // The role and options of another configuration must not apply to this file
        if (!$entityFile || $entityFile->getConfigName() !== $configName) {
            throw $this->createNotFoundException();
        }

        /** @var class-string $entityClass */
        $entityClass = $config["class"];
        $entity = $this->em->find($entityClass, $entityFile->getEntityId());

        if (!$entity) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted($config[$roleKey], $entity);
        $this->denyAccessUnlessGranted($config[$roleKey], $entityFile);

        return $entityFile;
    }

    private function getStreamedResponse(EntityFileInterface $entityFile, EntityFileManager $manager): StreamedResponse
    {
        try {
            $resource = $manager->readStream($entityFile);
        } catch (UnableToReadFile $exception) {
            // The row exists, the contents do not: a lost file is not a server error for the visitor
            $this->logger?->error("The stored file of an EntityFile cannot be read.", [
                "configName" => $manager->getConfigName(),
                "id" => method_exists($entityFile, "getId") ? $entityFile->getId() : null,
                "path" => $entityFile->getPath(),
                "exception" => $exception,
            ]);

            throw $this->createNotFoundException();
        }
        $name = (string)$entityFile->getName() ?: "file";

        // Slug the basename only: slugging the whole name turns "toto.docx" into "toto-docx",
        // and the client then appends an extension of its own. The slug is only the ASCII
        // fallback, the original name is sent as the UTF-8 filename.
        $slugger = new AsciiSlugger();
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $fallbackName = $slugger->slug(pathinfo($name, PATHINFO_FILENAME))
            . ($extension ? "." . $extension : "");

        // A file stored before its type was refused (see "*_mime_types" options) is only offered as a download
        $allowed = $manager->isAllowedMimeType((string)$entityFile->getMimeType());

        $disposition = HeaderUtils::makeDisposition(
            $allowed ? $manager->getConfig()["disposition"] : HeaderUtils::DISPOSITION_ATTACHMENT,
            $name,
            $fallbackName ?: "file",
        );

        return new StreamedResponse(function () use ($resource) {
            try {
                fpassthru($resource);
            } finally {
                if (is_resource($resource)) {
                    fclose($resource);
                }
            }
        }, 200, [
            "Content-Type" => $allowed ? $entityFile->getMimeType() : "application/octet-stream",
            "Content-Length" => $entityFile->getSize(),
            "Content-Disposition" => $disposition,
            "X-Content-Type-Options" => "nosniff",
            // Scripts of an HTML or SVG file cannot run on this domain, even if such a type is accepted.
            // Not for PDF: browsers refuse to display it in a sandbox.
            ...($entityFile->getMimeType() === "application/pdf" ? [] : ["Content-Security-Policy" => "sandbox"]),
        ]);
    }

    #[Route("/{configName}/{id}", methods: ["POST"])]
    public function addFile(string $configName, mixed $id, Request $request): Response
    {
        $manager = $this->entityFileLoader->get($configName);

        $form = $this->createForm(FileType::class);
        $form->handleRequest($request);

        $config = $manager->getConfig();

        /** @var class-string $entityClass */
        $entityClass = $config["class"];
        $entity = $this->em->find($entityClass, $id);

        if (!$entity) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted($config["role_write"], $entity);

        $file = $form->isSubmitted() && $form->isValid() ? $form->getData() : null;

        if ($file instanceof UploadedFile && $file->isValid()) {
            if (strlen($file->getClientOriginalName()) > $manager->getMaxNameLength()) {
                return $this->getErrorResponse(
                    self::NAME_TOO_LONG_MESSAGE,
                    ["%max%" => (string)$manager->getMaxNameLength()],
                    Response::HTTP_BAD_REQUEST,
                );
            }

            $maxSize = $manager->getMaxSize();
            if ($maxSize !== null && (int)$file->getSize() > $maxSize) {
                return $this->getErrorResponse(
                    self::TOO_LARGE_MESSAGE,
                    ["%max%" => $this->formatSize($maxSize)],
                    Response::HTTP_REQUEST_ENTITY_TOO_LARGE,
                );
            }

            if ($manager->hasReachedMaxFiles($entity)) {
                return $this->getErrorResponse(
                    self::TOO_MANY_FILES_MESSAGE,
                    ["%max%" => (string)$config["max_files"]],
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                );
            }

            if (!$manager->isAllowed($file)) {
                return $this->getRefusedTypeResponse($manager);
            }

            $path = $file->getClientOriginalName();

            $entityFile = $manager->save($entity, $file, $path);
            $entityFile->setName($file->getClientOriginalName());

            // The contents are stored before the row: without it, nothing could ever delete them
            try {
                $this->em->persist($entityFile);
                $this->em->flush();
            } catch (\Throwable $exception) {
                $manager->discard($entityFile);

                throw $exception;
            }

            $url = $this->generateUrl("lle_entityfile_entityfile_readbypath", [
                "configName" => $configName,
                "path" => $entityFile->getPath(),
            ]);
            $deleteUrl = $this->generateUrl("lle_entityfile_entityfile_deletebypath", [
                "configName" => $configName,
                "path" => $entityFile->getPath(),
            ]);
            $isImage = str_starts_with((string)$entityFile->getMimeType(), "image/");

            return new JsonResponse([
                "url" => $url,
                "deleteUrl" => $deleteUrl,
                "name" => $entityFile->getName(),
                "path" => $entityFile->getPath(),
                "size" => $entityFile->getSize(),
                "resizeThumbnail" => $isImage,
                "disablePreview" => !$isImage,
            ]);
        }

        return $this->getFailedUploadResponse($request);
    }

    /**
     * No usable file reached the form. When PHP refused it (post_max_size, upload_max_filesize) it
     * empties $_POST and $_FILES: say so, instead of an empty 400 that the user cannot understand.
     */
    private function getFailedUploadResponse(Request $request): JsonResponse
    {
        $maxFilesize = UploadedFile::getMaxFilesize();
        $tooLarge = fn () => $this->getErrorResponse(
            self::TOO_LARGE_MESSAGE,
            ["%max%" => $this->formatSize((int)$maxFilesize)],
            Response::HTTP_REQUEST_ENTITY_TOO_LARGE,
        );

        foreach ($request->files->all() as $uploaded) {
            if (
                $uploaded instanceof UploadedFile
                && in_array($uploaded->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ) {
                return $tooLarge();
            }
        }

        // post_max_size exceeded: the request has a body, and nothing was parsed out of it
        if ($request->files->count() === 0 && (int)$request->server->get("CONTENT_LENGTH") > $maxFilesize) {
            return $tooLarge();
        }

        return $this->getErrorResponse(self::UPLOAD_FAILED_MESSAGE, [], Response::HTTP_BAD_REQUEST);
    }

    private function formatSize(int $bytes): string
    {
        return round($bytes / 1048576, 1) . " MB";
    }

    private function getRefusedTypeResponse(EntityFileManager $manager): JsonResponse
    {
        $extensions = $manager->getAllowedExtensions();
        // With "excluded_mime_types", every extension but a long list is accepted: nothing useful to list
        $id = $extensions === [] ? self::REFUSED_TYPE_MESSAGE : self::REFUSED_TYPE_WITH_EXTENSIONS_MESSAGE;

        return $this->getErrorResponse(
            $id,
            ["%extensions%" => implode(", ", $extensions)],
            Response::HTTP_UNSUPPORTED_MEDIA_TYPE,
        );
    }

    /**
     * Dropzone displays the "error" key of a JSON response.
     *
     * @param array<string, string> $parameters
     */
    private function getErrorResponse(string $id, array $parameters, int $status): JsonResponse
    {
        $message = $this->translator
            ? $this->translator->trans($id, $parameters, "LleEntityFileBundle")
            : strtr($id, $parameters);

        return new JsonResponse(["error" => $message], $status);
    }
}
