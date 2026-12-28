# Development

## Tests

```bash
composer install
vendor/bin/phpunit -c tests/phpunit/phpunit.xml
vendor/bin/phpcs
vendor/bin/phpstan analyse -c tests/phpstan.neon
```

`2lenet/crudit-bundle` is a dev dependency only to test the brick: without it, those tests are skipped.

## Assets

The compiled JavaScript and CSS (`src/Resources/public/entityfile`) are versioned, with their source maps, because the bundle
is installed without any build step. After a change in `assets/` or in `package.json`:

```bash
npm ci        # Node 22.18+, exactly the versions of package-lock.json
npm run build
```

Commit the compiled files with the change: the `Assets` workflow rebuilds them and fails if they differ from the committed ones.
