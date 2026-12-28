# Accepted file types

Two options restrict the types the upload route accepts. **Declare only one of them**: a configuration declaring both
throws an `InvalidConfigurationException`, even if one of the lists is empty.

## Exclude types (default)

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

## Include types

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

## Detection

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

## In your own code

The check is also available in your own code:
```php
$manager->isAllowed($file); // Symfony File or UploadedFile
```

`save()` runs this check itself on an `UploadedFile` (what a client sent) and throws a `Lle\EntityFileBundle\Exception\FileTypeNotAllowedException` if it is refused.
A `File` or a string made by your application is not checked: its name is yours, not a client's.
