# Installation and setting up

```bash
composer require 2lenet/entity-file-bundle
```

Then generate the migration of the `lle_entity_file` table, check it and run it:

```bash
php bin/console make:migration
php bin/console doctrine:migrations:migrate
```

If you did not use Symfony Flex, add the routes (see [Urls, roles and voters](urls_and_roles.md)).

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

The files are stored with the [FlySystem Symfony Bundle](https://flysystem.thephpleague.com/docs/): see [Storage](storage.md)
to change the adapter, the directory and the permissions.
