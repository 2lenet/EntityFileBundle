import Dropzone from "dropzone";
import previewTemplate from "./preview-template.html";
import fr from "./i18n/fr.json";
import en from "./i18n/en.json";

let onLoad = (callback) => {
    if (document.readyState !== "loading") {
        callback();
    } else {
        document.addEventListener("DOMContentLoaded", callback);
    }
}

onLoad(() => {
    document.querySelectorAll(".lle-entity-dropzone").forEach((form) => {
        // The script is loaded once per brick of the page: a form is attached only once
        if (form.dropzone) {
            return;
        }

        let canWrite = form.dataset.canWrite !== "0";
        let canDelete = form.dataset.canDelete !== "0";
        let badge = form.dataset.badgeId ? document.getElementById(form.dataset.badgeId) : null;
        let existingFiles = JSON.parse(form.dataset.files || "[]");
        let count = existingFiles.length;
        let updateBadge = () => {
            if (badge) {
                badge.textContent = String(count);
            }
        };

        let locale = (form.dataset.locale || "en").substring(0, 2);
        let messages;
        switch (locale) {
            case "fr":
                messages = fr;
                break;
            default:
                messages = en;
        }

        let options = {
            ...messages,
            // only a convenience, the server checks the role
            ...(canWrite ? {} : {dictDefaultMessage: ""}),
            ignoreHiddenFiles: false,
            previewTemplate: previewTemplate,
            // MiB: the smaller of "max_size" and of the limits of PHP, only a convenience, the server checks
            maxFilesize: parseFloat(form.dataset.maxFilesize) || 2048,
            // only a convenience, the server checks the type
            acceptedFiles: form.dataset.acceptedFiles || null,
            thumbnail: function (file, dataUrl) {

                for (let node of file.previewElement.querySelectorAll("[data-dz-remove]")) {
                    node.title = messages.dictRemoveFile;
                }
                for (let node of file.previewElement.querySelectorAll("[data-dz-download]")) {
                    node.title = messages.dictDownloadFile;
                    node.href = file.url;
                    node.download = file.path;
                }

                // override default function to disable thumbnails for non image files
                if (!file.disablePreview && file.previewElement) {
                    file.previewElement.classList.remove("dz-file-preview");
                    for (let thumbnailElement of file.previewElement.querySelectorAll("[data-dz-thumbnail]")){
                        thumbnailElement.alt = file.name;
                        thumbnailElement.src = dataUrl;
                    }

                    return setTimeout(() => file.previewElement.classList.add("dz-image-preview"), 1);
                }
            },
        };

        let dropzone = new Dropzone(form, options);

        // no sending without the role to write: neither drop nor click
        if (!canWrite) {
            dropzone.disable();
        }

        dropzone.on("addedfile", file => {
            if (!canDelete) {
                for (let node of file.previewElement.querySelectorAll("[data-dz-remove]")) {
                    node.remove();
                }
            }
        });

        // handle file deletion
        dropzone.on("removedfile", file => {
            if (file.deleteUrl) {
                count--;
                updateBadge();
                fetch(file.deleteUrl, {
                    method: "DELETE",
                }).then((response) => {
                    if (!response.ok) {
                        throw new Error("HTTP " + response.status);
                    }
                }).catch(() => {
                    // Refused (role, entity gone...) or unreachable: the file still exists, show it again
                    count++;
                    updateBadge();
                    dropzone.displayExistingFile(file, file.url, null, null, file.resizeThumbnail);
                    dropzone.files.push(file);
                    dropzone.emit("error", file, messages.dictResponseError);
                });
            }
        });

        // update delete & download url after adding a file
        dropzone.on("success", (file, responseData) => {
            file.url = responseData.url;
            file.deleteUrl = responseData.deleteUrl;
            count++;
            updateBadge();

            for (let node of file.previewElement.querySelectorAll("[data-dz-download]")) {
                // the download route, not the one of the deletion (a DELETE route only: 405)
                node.href = responseData.url;
                node.download = file.name;
            }
        });

        updateBadge();

        // https://github.com/dropzone/dropzone/discussions/1909
        for (let file of existingFiles) {
            dropzone.displayExistingFile(file, file.url, null, null, file.resizeThumbnail);
            dropzone.files.push(file);
        }
    });
});
