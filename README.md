<h1 align="center">EntityFileBundle</h1>

<p align="center">
    <a href="https://github.com/2lenet/EntityFileBundle/actions" target="_blank">
        <img src="https://github.com/2lenet/EntityFileBundle/actions/workflows/phpstan.yml/badge.svg?branch=main" alt="PHPStan status">
    </a>
    <a href="https://github.com/2lenet/EntityFileBundle/actions" target="_blank">
        <img src="https://github.com/2lenet/EntityFileBundle/actions/workflows/phpunit.yml/badge.svg?branch=main" alt="PHPUnit status">
    </a>
    <a href="https://github.com/2lenet/EntityFileBundle/actions" target="_blank">
        <img src="https://github.com/2lenet/EntityFileBundle/actions/workflows/validate.yml/badge.svg?branch=main" alt="PHPCS status">
    </a>
</p>

With this bundle, you can attach files to entities: they are stored with [Flysystem](https://flysystem.thephpleague.com/docs/)
(local disk, FTP, cloud...), served by routes protected by roles and voters, and can be managed from a dropzone in [Crudit](https://github.com/2lenet/CruditBundle).

This bundle works with configurations. A configuration = 1 entity 1 file system.
For example, you may have a configuration for the logo of multiple sellers, and a configuration for the pictures of the products they sell.

## Installation

```bash
composer require 2lenet/entity-file-bundle
```

Declare a configuration in `config/packages/lle_entity_file.yaml`:

```yaml
lle_entity_file:
    configurations:
        seller_logos:
            class: "App\\Entity\\Seller"
            storage_adapter: "lle_entity_file.storage.default"
```

That's it! With the default storage adapter, those files are saved under `data/seller_logos`.
See [Installation and setting up](docs/installation.md) for the migration and the routes.

```php
$manager = $entityFileLoader->get("seller_logos");

$entityFile = $manager->save($seller, $data, "logo.png");
$this->em->persist($entityFile);
$this->em->flush();
```

## Upgrade

- From 1.3 to 1.4: see [UPGRADE-1.4.md](UPGRADE-1.4.md).

## Translations

The bundle ships with a translation for `fr`. The keys are the English messages, which are displayed for every other locale.

To translate them in another locale, add the keys to your own translation file under the `LleEntityFileBundle` domain.

## Recipes

- [Installation and setting up](docs/installation.md)
- [Create, read and delete files](docs/usage.md)
- [Storage (adapter, directory, permissions)](docs/storage.md)
- [Urls, roles and voters](docs/urls_and_roles.md)
- [Limit the size and the number of files](docs/limits.md)
- [Accepted file types](docs/file_types.md)
- [Files of a removed entity (and soft delete)](docs/removed_entity.md)
- [Crudit brick (dropzone)](docs/crudit.md)
- [Development (tests, assets)](docs/development.md)
