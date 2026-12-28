# Storage

This bundle uses the [FlySystem Symfony Bundle](https://flysystem.thephpleague.com/docs/). You can create your own storage adapters (local disk, FTP, Drive...).

For that, you need to [configure a new adapter](https://github.com/thephpleague/flysystem-bundle/blob/master/docs/B-configuration-reference.md). Then, change the `storage_adapter` of your configuration:

```yaml
lle_entity_file:
    configurations:
        seller_logos:
            class: "App\\Entity\\Seller"
            storage_adapter: "unicorn.storage"
```

## Save the files somewhere else than `data`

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

> :warning: **Do not copy `511` from an old copy of this documentation.** It is `0777` in octal: every file and directory would be readable, writable and
> (for files) executable by every account of the machine. In YAML write the permissions in decimal (`416` is `0640`, `488` is `0750`):
> a number with a leading zero is not read as octal by every version of Symfony YAML, and is not an integer for the configuration.
