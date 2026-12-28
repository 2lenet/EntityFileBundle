# Urls, roles and voters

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

## Protect your urls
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

## Change content disposition (Show in browser or automatically download)
By default, files are served inline. You can change the disposition key under your configuration:
```yaml
zip_reports:
    # ...
    disposition: "attachment"
```
