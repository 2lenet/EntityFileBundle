# Crudit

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
