# EntityFileBundle

With this bundle, you can attach files to entities.

* [Installation](#installation)
* [Configuration](#configuration)
  * [Basic configuration](#basic-configuration)
  * [Change the storage adapter](#change-the-storage-adapter)
* [Usage](#usage)
  * [Retrieve files](#retrieve-files)
  * [Retrieve files from URL](#retrieve-files-from-url)
  * [Restrict accepted file types](#restrict-accepted-file-types)
  * [Access file contents](#access-file-contents)
  * [Delete a file](#delete-a-file)
  * [Rename or move a file](#rename-or-move-a-file)
  * [Exception handling](#exception-handling)
* [Upgrade](#upgrade)
* [Crudit](#crudit)

## Installation

```
composer require 2lenet/entity-file-bundle
```

## Configuration

This bundle works with configurations. A configuration = 1 entity 1 file system.

For example, you may have a configuration for the logo of multiple sellers, and a configuration for the pictures of the products they sell.

### Basic configuration

In  `lle_entity_file.yaml`
```yaml
lle_entity_file:
    configurations:
        seller_logos:
            class: "App\\Entity\\Seller"
            storage_adapter: "lle_entity_file.storage.default"

```

That's it! With the default storage adapter configuration, those files will be saved under data/seller_logos

### Change the storage adapter

This bundle uses the [FlySystem Symfony Bundle](https://flysystem.thephpleague.com/docs/). You can create your own storage adapters, (Local disk, FTP, Drive...).

For that, you need to [configure a new adapter](https://github.com/thephpleague/flysystem-bundle/blob/master/docs/B-configuration-reference.md). Then, change the `storage_adapter` of your configuration.

## Usage

First of all, you need to get the manager for your configuration. For that, use the `Lle\EntityFileBundle\Service\EntityFileLoader`

```php
$manager = $entityFileLoader->get("seller_logos");
```

### Create a file

```php
$manager = $entityFileLoader->get("seller_logos");

$entityFile = $manager->save($seller, $data, $path);

$this->em->persist($entityFile);
$this->em->flush();
```

$data may be a string, a Symfony File object (including UploadedFile) or a resource.

> :warning: **Never forget to persist and flush the EntityFile.**

* I want my EntityFile to contain additional properties!

You can use your own Entity class, it needs to be a Doctrine entity that implements `Lle\EntityFileBundle\Entity\EntityFileInterface`. For your convenience, the trait `LleEntityFileBundle\Entity\Trait\EntityFileTrait` exists.

You will also have to update your configuration:
```yaml
unicorn:
    # ...
    entity_file_class: "App\\Entity\\UnicornEntityFile"
```

* I want to edit my new properties!

```php
$manager = $entityFileLoader->get("unicorn");

$entityFile = $manager->save($seller, $data, "unicorn.png");

$entityFile->setDescription("Picture of a very sexy unicorn");
$this->em->persist($entityFile);
$this->em->flush();
```

* I want to have a dynamic path in my file structure!

The path of the file is a random prefix followed by this name (`<random>_you/can/do/this`), so the first directory carries the prefix. Read it with `$entityFile->getPath()`.

```php
$manager = $entityFileLoader->get("seller_logos");

$manager->save($order, $data, "you/can/do/this");

// example:

$dir = $order->getDate()->format("Y-m");
$name = $order->getId() . ".xml";

$manager->save($order, $data, $dir . "/" . $name)
```

* For some reason, I want to save my files somewhere else than data

Create your own storage adapter in `flysystem.yaml`, which is basically a copy of the default one with different directory option.
Keep the permissions: files are readable by the account of the application and its group only, and are not accessible to any other account of the machine.
```yaml
flysystem:
    storages:
        unicorn.storage:
            adapter: "local"
            options:
                directory: "%kernel.project_dir%/unicorns"
                permissions:
                    file:
                        public: 416 # 0640
                        private: 416 # 0640
                    dir:
                        public: 488 # 0750
                        private: 488 # 0750
```

> :warning: **Do not copy `511` from older versions of this README.** It is `0777` in octal: every file and directory would be readable, writable and
> (for files) executable by every account of the machine. In YAML write the permissions in decimal (`416` is `0640`, `488` is `0750`):
> a number with a leading zero is not read as octal by every version of Symfony YAML, and is not an integer for the configuration.

#### Upgrade from 1.3: configuration checks

`class` and `entity_file_class` must be existing classes (`entity_file_class` implementing `EntityFileInterface`), and `disposition` must be `inline` or `attachment`:
a mistake is now an error at `cache:clear`, not at the first request.

#### Upgrade from 1.3: breaking change, roles are checked on two subjects

> :warning: **Breaking change for the applications that have voters.** Reading, downloading and deleting a file now check the role against the entity the file is attached
> (`class` of the configuration) **and** against the `EntityFile` itself; `role_write` is checked against the entity. Before, only the `EntityFile` was checked.
> A voter that supports only one of the two subjects (for example a `CLIENT_FILES` attribute handled for the client only) makes every other voter abstain on the other subject:
> Symfony then denies by default, and reads and deletions that worked answer 403.
> Make your voters accept both subjects (`$subject instanceof Client || $subject instanceof EntityFileInterface`, the file giving its client through `entityId`),
> and test every role of `role`, `role_write` and `role_delete` before deploying.

#### Upgrade from 1.3: unique path

The table `lle_entity_file` gets a unique index on `(config_name, path)`. Generate and run a migration (`make:migration`): it fails if two rows already share a path,
which the old `time()_name` paths allowed when two files of the same name were sent within the same second. Look for them first:
```sql
SELECT config_name, path, COUNT(*) FROM lle_entity_file GROUP BY config_name, path HAVING COUNT(*) > 1;
```
Those rows share one stored file (the second upload overwrote the first one): decide which one to keep. If you use your own `entity_file_class`, add the same index to it.

> :warning: On an old MySQL or MariaDB whose index keys are limited to 767 bytes (`innodb_large_prefix` off, `COMPACT` or `REDUNDANT` row format),
> an index on `(config_name, path)` in `utf8mb4` (2 x 255 x 4 bytes, about 2 KB) fails. Use `DYNAMIC` rows (3072 bytes, the default since MySQL 5.7.9 and MariaDB 10.2),
> or shorten the columns, before running the migration.

#### Upgrade from 1.3: permissions of the existing files

The default storage used to create files and directories with the permissions `0777`. Only the new ones get the new permissions: change the existing ones by hand,
with the account of the application, then check that the other programs that read `data` (backup, antivirus, a cron under another account) still can:
```bash
chmod -R u=rwX,g=rX,o= data
```
The same goes for any storage copied from the old README (`511`), here and in your `flysystem.yaml`.

### Retrieve files

```php
$manager = $entityFileLoader->get("seller_logos");

$manager->get($seller);
$manager->getOne($seller);
```

### Retrieve files from URL

If you didn't use Symfony Flex, you need to add the routes in routes.yaml:
```yaml
lle_entity_file:
    resource: "@LleEntityFileBundle/Resources/config/routes.yaml"
```

Two routes are available:

* lle_entityfile_entityfile_read (requires configName and id)  
Example: /lle-entity-file/seller_logos/1
* lle_entityfile_entityfile_readbypath (requires configName and path)  
  Example: /lle-entity-file/seller_logos?path=0f8e5c1d2b7a4e3f9a6d1c0b8e7f2a43_2le.png  
  The path is the one of the EntityFile (`$entityFile->getPath()`): a random prefix, an underscore and the name given to `save()`.
  It is unique in a configuration, and cannot be guessed from the name of the file. Generate the URL with the router, do not build it by hand.

A file is only found through the configuration it was uploaded with: its `role`, `disposition`, `included_mime_types` and `excluded_mime_types` always apply.

#### Protect your urls
By default, only logged in users can access those urls. You can change the `role` key in the configuration:
```yaml
operation_reports:
    # ...
    role: "ROLE_OPERATOR"
```

Uploading and deleting have their own roles, `role_write` and `role_delete`. Both default to `ROLE_USER`, and are independent of `role`:
```yaml
operation_reports:
    # ...
    role: "ROLE_USER"
    role_write: "ROLE_OPERATOR"
    role_delete: "ROLE_ADMIN"
```

`role`, `role_write` and `role_delete` are all checked against the entity the file is attached to (`class` of the configuration), then `role` and `role_delete` against the file itself too.
A voter written for these roles must therefore accept both subjects. A file whose entity no longer exists is not found.

> :warning: **`ROLE_USER` alone does not separate your entities from each other:** with the default roles, every logged in user reaches the files of every entity.
> Use roles, or a voter on the entity, as soon as users must not see each other's data (several customers, several owners...).

* I want the files to be public !

You can use "PUBLIC_ACCESS" in the `role` key.

* I want to do something more complex !

[Create a custom voter.](https://symfony.com/doc/current/security/voters.html)

#### Change content disposition (Show in browser or automatically download)
By default, files are served inline. You can change the disposition key under your configuration:
```yaml
zip_reports:
    # ...
    disposition: "attachment"
```

### Limit the size and the number of files

By default the bundle sets no limit: only `upload_max_filesize` and `post_max_size` of PHP apply, which you should keep low. Two options are checked by the server on every upload:
```yaml
operation_reports:
    # ...
    max_size: 5242880 # bytes (5 MiB), per file
    max_files: 10     # per entity
```
A file that is too large is refused with a 413, an entity that already has `max_files` files with a 422. The browser (Dropzone) only displays the error, it is not a control.

`max_files` is a soft limit: the count and the insertion are not atomic, so simultaneous uploads can go a little over it. Do not rely on it for a hard quota.

A file name longer than 222 **bytes** (not characters: an accented letter takes two or more) is refused with a 400: the stored path, with its random prefix, must fit in the 255 bytes of a file name and the `path` column.
Files are written to the storage as a stream, and a file that could not be saved in the database is removed from the storage again.

### Restrict accepted file types

Two options restrict the types the upload route accepts. **Declare only one of them**: a configuration declaring both
throws an `InvalidConfigurationException`, even if one of the lists is empty.

#### Exclude types (default)

`excluded_mime_types` lists the refused types, every other type is accepted.
By default, it refuses executable and script types: PHP, SQL, shell, Python, Perl, Ruby, Windows and Linux executables, Java archives,
macOS executables, and the types that run scripts in a browser (HTML, XHTML, SVG, JavaScript, XML).
See `Configuration::DEFAULT_EXCLUDED_MIME_TYPES` for the complete list.

Replace the list:
```yaml
seller_logos:
    # ...
    excluded_mime_types: ["text/x-php", "application/x-php", "application/sql"]
```

Use an empty list to accept any file (be careful, see the warning below):
```yaml
seller_logos:
    # ...
    excluded_mime_types: []
```

An uploaded file is then refused (HTTP 415, the message is shown in the dropzone) if:
* its type is in the list,
* or its extension belongs to one of the listed types (`php`, `sql`... here), even if its contents are of another type,
* or its extension is in `Configuration::DEFAULT_EXCLUDED_EXTENSIONS` (`phtml`, `phar`, `cgi`, `asp`, `jsp`, `htaccess`...),
  whatever the list. These extensions are executed by a web server and most belong to no type known to `symfony/mime`:
  a GIF holding PHP named `shell.phtml` is detected as `image/gif`, only its extension refuses it.

Unlike `included_mime_types`, a type unknown to `symfony/mime` is accepted here: `finfo` detects types such as `text/x-php` or
`text/x-shellscript`, which `symfony/mime` has no extension for. Such a type is only refused from the contents, so also list a type
with extensions (`application/x-php` for `.php`).

XML (`application/xml`, `text/xml`) is refused by default: served inline, an XML file with the XHTML namespace runs scripts.
To accept XML files, replace the list without these types, and prefer `disposition: attachment`.

The dropzone proposes every extension, the server check remains the one that counts.

#### Include types

`included_mime_types` lists the accepted types, every other type is refused. The default exclusions no longer apply.
```yaml
seller_logos:
    # ...
    included_mime_types: ["image/jpeg", "image/png", "image/webp", "application/pdf"]
```

An uploaded file is then refused (HTTP 415, the message is shown in the dropzone) unless:
* its type is in the list,
* and its extension belongs to one of the listed types (`jpg`, `jpeg`, `png`, `webp`, `pdf` here), not necessarily to its own type.

The dropzone only proposes and accepts the listed extensions, the server check remains the one that counts.

A type unknown to `symfony/mime` (a typo like `image/jpg` for instance) makes `cache:clear` fail, since every file would be refused.

#### Detection

The type is detected from the contents. When the contents are inconclusive (`text/plain`, `application/octet-stream`, empty file),
the extension decides: a CSV is `text/csv`, not `text/plain`, so list the precise type (`text/csv`, `application/json`...).
This detected type is also the one stored and sent as `Content-Type`.

The extension is read once the trailing dots and spaces of the name are dropped (`shell.php.` and `shell.php ` are `php` files, as they are on Windows).
A name with a control character (including NUL), a character that changes the direction of the text (which hides an extension once displayed), or an invalid UTF-8 sequence is always refused, even without any list.

With `excluded_mime_types`, a list of extensions is refused whatever the types (`Configuration::DEFAULT_EXCLUDED_EXTENSIONS`): PHP and server-side scripts, Windows executables and scripts
(`exe`, `bat`, `ps1`, `vbs`, `lnk`...), `sh`, Java archives and the Office documents with macros (`docm`, `xlsm`, `pptm`...).

Files already stored with a type that is no longer accepted are no longer displayed in the browser, only downloaded.

> :warning: **Do not accept `image/svg+xml`, `text/html` or `application/xhtml+xml` on a configuration served inline:** they could run scripts on your domain.
> They are excluded by default. Files are sent with `Content-Security-Policy: sandbox` (except PDF, which browsers do not display in a sandbox),
> which blocks these scripts in current browsers, but do not rely on it alone.

#### Upgrade from 1.3

The `mime_types` option is replaced by `included_mime_types`. Without it, a configuration no longer accepts only images and PDF:
it accepts everything but the default exclusions. To keep the previous behavior:
```yaml
seller_logos:
    # ...
    included_mime_types: ["image/jpeg", "image/png", "image/webp", "application/pdf"]
```

The check is also available in your own code:
```php
$manager->isAllowed($file); // Symfony File or UploadedFile
```

`save()` runs this check itself on an `UploadedFile` (what a client sent) and throws a `Lle\EntityFileBundle\Exception\FileTypeNotAllowedException` if it is refused.
A `File` or a string made by your application is not checked: its name is yours, not a client's.

### Access file contents

```php
$manager = $entityFileLoader->get("seller_logos");

$manager->read($file);
$manager->readStream($file);
```

### Files of a removed entity

When an entity is removed with the ORM (`$em->remove($entity)`), the files of every configuration whose `class` it is are removed too: the rows in the same flush,
the stored contents once the flush went through. Disable it for a configuration with `delete_with_entity: false`.

What is deleted is decided when the flush runs, from what it really deletes: an entity that was removed and then persisted again or detached (`$em->clear()`) keeps its files.
An `EntityFile` that you remove yourself (`$em->remove($file)`) loses its stored contents too. If a content cannot be removed, a warning is logged (PSR logger) and it stays orphaned.

> :warning: **Soft delete:** an entity with Gedmo `SoftDeleteable` is only marked as deleted by `remove()`, so its files are **kept**, and are removed when it is really deleted
> (a second `remove()` once it is marked, unless `hardDelete: false`). Gedmo is asked, so any mapping format and inheritance work. Other soft delete mechanisms are not detected: set `delete_with_entity: false` for them.
> The rows and contents of a file that was removed are not recoverable.

A DQL or SQL `DELETE`, a `TRUNCATE` or a database cascade trigger nothing: delete the files yourself (`$manager->get($entity)` then `$manager->delete($file)`) before.

The files are linked to their entity by an integer `entityId`, without a foreign key. An entity with a UUID or a text identifier is refused by `save()` and `create()`
(`EntityFileException`), like an entity that was not flushed yet and has no identifier.

### Delete a file
```php
$manager = $entityFileLoader->get("seller_logos");

// deletes the entity and the actual file
$manager->delete($file);
```

### Rename or move a file
```php
$manager = $entityFileLoader->get("seller_logos");

$manager->move($file, "actually_not_an_unicorn.png");
$this->em->flush();
```

> :warning: **Never forget to flush the EntityFile.**

### Exception handling

https://flysystem.thephpleague.com/docs/usage/exception-handling/

## Upgrade

- From 1.3 to 1.4: see [UPGRADE-1.4.md](UPGRADE-1.4.md).

## Crudit

This bundle is compatible with 2LE's Crudit bundle.

You can use the EntityFileBrick, for example in tabs:

```php
  public function getTabs(): array
  {
      return [
          "tab.files" => EntityFileBrickConfig::new("seller_logos"),
      ];
  }
```

It features a dropzone where you can see, add, remove and download files.

The dropzone follows the configuration: it announces `max_size` (or the limit of PHP, the smaller one) as the largest file,
and it is read-only without `role_write` / `role_delete`. The server checks everything again.

The brick reads the locale of the request (`app.request.locale`) to choose its messages. If your routes have a `{_locale}`
parameter, restrict it, as Symfony accepts any value by default:

```yaml
# config/routes.yaml
controllers:
    resource: ../src/Controller/
    type: attribute
    prefix: /{_locale}
    requirements:
        _locale: 'en|fr'
```

The brick needs `2lenet/crudit-bundle` 1.24.2 or later (Composer refuses an older one).

## Development

### Tests

```bash
composer install
vendor/bin/phpunit -c tests/phpunit/phpunit.xml
vendor/bin/phpcs
vendor/bin/phpstan analyse -c tests/phpstan.neon
```

`2lenet/crudit-bundle` is a dev dependency only to test the brick: without it, those tests are skipped.

### Assets

The compiled JavaScript and CSS (`src/Resources/public/entityfile`) are versioned, with their source maps, because the bundle
is installed without any build step. After a change in `assets/` or in `package.json`:

```bash
npm ci        # Node 22.18+, exactly the versions of package-lock.json
npm run build
```

Commit the compiled files with the change: the `Assets` workflow rebuilds them and fails if they differ from the committed ones.
