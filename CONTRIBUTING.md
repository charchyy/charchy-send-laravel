# Contributing

Issues and pull requests are welcome. For a security problem, see [SECURITY.md](SECURITY.md) instead.

```bash
composer install
composer check   # pint --test, phpstan (level max) and phpunit
composer format  # fix the style
```

- CI runs the tests on PHP 8.2–8.5 against Laravel 11, 12 and 13, plus the lowest versions `composer.json` allows. To try one locally, in a scratch copy: `composer require --dev "laravel/framework:^11.0" "orchestra/testbench:^9.14" -W` (Laravel 11 has published advisories: add `--no-blocking`).
- `openapi/openapi.yaml` is a copy of https://charchy.krd/docs/openapi.yaml, synced daily by `.github/workflows/sync-openapi.yml`. `tests/ContractTest.php` fails when the API gains an error code or a webhook event type the package doesn't know yet.
- Add a `CHANGELOG.md` line under the next version for anything a user would notice.
