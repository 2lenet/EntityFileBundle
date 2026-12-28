# Files of a removed entity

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
