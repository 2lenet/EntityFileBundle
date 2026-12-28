# Upgrade from 1.3 to 1.4

EntityFileBundle 1.4 hardens the security of the bundle (security audit, 2le/crudit#709).
Most changes need nothing from your application, but some of them can break a page, a voter, a migration or a test.
Read the [checklist](#checklist) first, then the [behavior changes](#behavior-changes-without-action).

The commands below are run from the root of your project.

## Checklist

### 1. Make your voters accept both subjects

Reading, downloading and deleting a file check the role (`role`, `role_delete`) against the entity the file is attached to
(`class` of the configuration) **and** against the `EntityFile` itself. `role_write` (upload) is checked against the entity.
Before, only the `EntityFile` was checked.

A voter that supports only one of the two subjects (for example a `CLIENT_FILES` attribute handled for the client only) makes every
other voter abstain on the other one: Symfony denies by default, and reads and deletions that worked answer **403**.

```php
protected function supports(string $attribute, mixed $subject): bool
{
    return $attribute === 'CLIENT_FILES'
        && ($subject instanceof Client || $subject instanceof EntityFileInterface);
}
```

For an `EntityFile`, the client is found through `getEntityId()`. Test every role of `role`, `role_write` and `role_delete`.

```bash
grep -rn "role\(_write\|_delete\)\?:" config/packages/lle_entity_file.yaml
grep -rn "EntityFileInterface\|extends Voter" src/Security/
```

### 2. Migrate the database: unique path

The table `lle_entity_file` gets a unique index on `(config_name, path)`, and the stored paths now start with a random prefix.
Look for duplicates **before** generating the migration, then run it (`make:migration`, `doctrine:migrations:migrate`):

```sql
SELECT config_name, path, COUNT(*) FROM lle_entity_file GROUP BY config_name, path HAVING COUNT(*) > 1;
```

If you use your own `entity_file_class`, add the same index to it. On an old MySQL or MariaDB limited to 767 bytes per index,
use `DYNAMIC` rows (3072 bytes, the default since MySQL 5.7.9 and MariaDB 10.2) or shorten the columns: an index on `(config_name, path)` in `utf8mb4` is about 2 KB.
The duplicates share one stored file (the second upload overwrote the first one): decide which row to keep.

### 3. Fix the permissions of the stored files

The default storage creates files in `0640` and directories in `0750` (it was `0777`). Only the new ones get them: change the existing ones,
and check that your backup, antivirus or cron accounts can still read `data`:

```bash
chmod -R u=rwX,g=rX,o= data
grep -rn "511" config/packages/flysystem.yaml
```

A storage copied from the old README (`511`) is `0777`: use `416` (`0640`) for files and `488` (`0750`) for directories.

### 4. Check the refused extensions, and replace `mime_types`

**Every configuration in exclusion mode (`excluded_mime_types`, the default) now refuses many more extensions, whatever the types.**
`Configuration::DEFAULT_EXCLUDED_EXTENSIONS` only held PHP, `cgi`, `asp`, `aspx`, `jsp`, `cmd`, `wsf` and `htaccess` in 1.3.2. It now also refuses (HTTP 415):

| Family | Extensions |
|---|---|
| Windows executables | `exe`, `com`, `scr`, `dll`, `msi` |
| Windows scripts | `bat`, `wsh`, `vbs`, `vbe`, `js`, `jse`, `ps1`, `psm1`, `psd1`, `hta`, `lnk`, `reg` (`cmd` and `wsf` were already refused) |
| Unix scripts | `sh` |
| Java archives | `jar`, `war`, `ear` |
| Office documents with macros | `docm`, `dotm`, `xlsm`, `xltm`, `xlam`, `pptm`, `potm`, `ppam`, `ppsm`, `sldm` |

Uploads that worked, typically `.xlsm` workbooks in a business application, are now refused. If your users need one of them, switch the configuration
to the inclusion mode and list the types you accept (the default exclusions no longer apply, so list only what you want):

```yaml
reports:
    # ...
    included_mime_types:
        - "application/pdf"
        - "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" # the type detected in an xlsm
        - "application/vnd.ms-excel.sheet.macroEnabled.12"                    # lets the extension xlsm through
```

Both types are needed: the type is detected from the contents, and libmagic only sees an Office Open XML workbook (`xl/` in the archive), so it gives an `.xlsm`
the type of an `.xlsx`. The extension, however, must belong to one of the listed types, and only `xlsm` belongs to the macro-enabled one.
The type stored and sent as `Content-Type` is the detected one (the `.xlsx` type, or `application/zip` with an older libmagic, which then needs `application/zip` in the list too).
The same goes for the other Office formats with macros (`docm`, `pptm`...).

Check what your users upload (a macro document is a way to run code on the machine of whoever opens it), and consider `disposition: attachment`.

```bash
grep -rn "excluded_mime_types\|included_mime_types" config/
```

**From 1.3.0 or 1.3.1 only:** the `mime_types` option no longer exists, it was replaced by `included_mime_types` in 1.3.2. Without it, a configuration accepts everything
but the default exclusions. To keep the previous behavior (images and PDF only):

```yaml
seller_logos:
    # ...
    included_mime_types: ["image/jpeg", "image/png", "image/webp", "application/pdf"]
```

```bash
grep -rn "mime_types" config/
```

See [Accepted file types](docs/file_types.md).
Files already stored with a type that is no longer accepted are downloaded, no longer displayed in the browser.

### 5. Decide what happens to the files of a removed entity

`delete_with_entity` is `true` by default: removing an entity with the ORM (`$em->remove()`) removes its files, rows and stored contents,
once the flush went through. A DQL or SQL `DELETE`, a `TRUNCATE` and a database cascade trigger nothing.

- A Gedmo `SoftDeleteable` entity keeps its files while it is only marked as deleted. Other soft delete mechanisms are not detected:
  set `delete_with_entity: false` for them.
- If your own code deleted the stored contents after `$em->remove($file)`, it is now done by the bundle (once).
- The removal of a row and of its content are not recoverable: set `delete_with_entity: false` if you rely on database backups to restore a deletion.

```bash
grep -rn -e "->remove(" -e "->delete(" src/ | grep -i "file"
```

See [Files of a removed entity](docs/removed_entity.md).

### 6. Give an integer identifier to the entities that have files

`save()` and `create()` refuse (`EntityFileException`) an entity without an integer identifier: a UUID or a text identifier,
or an entity that was not flushed yet. `entityId` is an integer column.

### 7. Check the configuration at `cache:clear`

`class` and `entity_file_class` must be existing classes (`entity_file_class` implementing `EntityFileInterface`) and `disposition` must be
`inline` or `attachment`. A mistake is now an error at `cache:clear`, not at the first request.

```bash
php bin/console cache:clear
```

### 8. Update what extends or instantiates the services of the bundle

- `EntityFileManager` and `EntityFileLoader` take an optional `?LoggerInterface` as their last constructor argument.
- `EntityFileManager::delete()` removes the row, flushes, and leaves the stored contents to `DeleteFilesWithEntityListener` (they are removed once the flush went through).
  It no longer calls `discard()` itself: do not disable the listener.
- `save()` also checks the type of an `UploadedFile` (`FileTypeNotAllowedException`): an import that passed it on is no longer unchecked.
- `EntityFileManager` has new methods (`getMaxNameLength()`, `getMaxSize()`, `hasReachedMaxFiles()`, `discard()`, `getConfigName()`): a subclass that declares one of the same name must match.

```bash
grep -rn "EntityFileManager\|EntityFileLoader\|EntityFileController" src/ config/
```

### 9. Crudit and the assets

- The Crudit brick needs `2lenet/crudit-bundle` 1.24.2 or later (Composer refuses an older one).
- Run `php bin/console assets:install`. The compiled assets are built from `package-lock.json` (Encore 7, Dropzone 6.3.5).
- The brick reads the locale of the request: if your routes have a `{_locale}` parameter, restrict it with a requirement (`_locale: 'en|fr'`), see [Crudit](docs/crudit.md).
- If you override `@LleEntityFile/crudit/brick/entity_file/index.html.twig`, take the new version: the inline script is gone, the counter is handled by the JavaScript.

```bash
grep -rn "entity_file/index.html.twig" templates/
```

### 10. Dependencies

PHP 8.4 and Symfony 7 or 8 (Doctrine ORM 2 or 3). `composer.json` now declares the packages the bundle uses
(`league/flysystem`, `symfony/security-bundle`, `symfony/yaml`, `psr/log`...): run `composer update 2lenet/entity-file-bundle`.

## Behavior changes (without action)

- The URL `?path=` of `lle_entityfile_entityfile_readbypath` is the **stored path** (random prefix, underscore and name): it cannot be guessed from the name of the file.
  Generate the URL with the router, do not build it by hand.
- A file name longer than 222 **bytes** is refused with a 400. A name with a control or direction-changing character, or an invalid UTF-8 sequence, is always refused.
- New options `max_size` (bytes) and `max_files` (per entity). `max_files` is a soft limit: simultaneous uploads can go a little over it.
  Without them, only `upload_max_filesize` and `post_max_size` of PHP apply, and a refused upload is now explained in the dropzone.
- Files are written as a stream, and the row is deleted before the contents. A file that could not be saved in the database is removed from the storage.
- A stored file that cannot be read answers 404 and logs an error, no more `exit()` in the streamed response.
- A content that cannot be removed is logged as a warning (it stays orphaned).
- The dropzone follows `role_write` and `role_delete`: it is read-only without them.
