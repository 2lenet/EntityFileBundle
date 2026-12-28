# Limit the size and the number of files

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
