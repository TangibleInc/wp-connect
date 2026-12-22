# wp-connect

`tangible/wp-connect` connects a WordPress plugin to [tangible.one](https://tangible.one): the site's account connection, what people agreed to share, and the setup questions about both.

**Status: being ported. There's no release yet.** So far a plugin can register. Next come the connection itself, consent, the setup questions and the Tangible Hub page. The code comes from [`tangible/framework`](https://github.com/TangibleInc/framework), extracted with its history at framework `main` `dc05e91`. What's left of it sits in [`legacy/`](legacy/), unloaded and unshipped, and moves into `src/` piece by piece.

## What a plugin writes

```php
use Tangible\Connect\Connect;
use Tangible\Connect\Identity;
use Tangible\Foundation\Plugin;

$plugin = new Plugin(
    slug: 'example-plugin',
    title: 'Example Plugin',
    version: '1.2.0',
    file: __FILE__,
);

$connect = Connect::register($plugin, [
    'identity' => Identity::siteConnection(),
]);
```

- **`identity`** is required: how the plugin identifies itself to tangible.one. A free plugin uses the connection shared by the whole site. Paid plugins will use their license key instead, never the site's connection.
- **`onboarding`** is optional: the questions the plugin's setup may ask, from `connect`, `telemetry` and `marketing`. All of them by default; `false` for none.

## Rules this package keeps

- Nothing is sent to tangible.one before someone chooses to.
- One file, `src/SiteConnection.php`, may make HTTP requests, and TLS is always verified.
- It works without [`tangible/wp-onboarder`](https://github.com/TangibleInc/wp-onboarder). When a plugin uses both, the setup questions are added through the onboarder's hooks.
- Classes only, no functions or namespace constants. PHP namespaces ignore case, so this package shares one with the framework's `tangible\connect`, and both can be on a site.
- `Connect::register()` is the only static entry point. Behind it are ordinary objects.

CI checks the ones it can: see [`tests/structure/check.sh`](tests/structure/check.sh).

## Development

Needs PHP 8.2+, Composer and a MySQL or MariaDB server.

```sh
composer install

# PHPUnit, on the WordPress test suite. Needs an empty database, wp_connect_test by
# default; every table in it is dropped on each run.
WP_TESTS_DB_HOST=127.0.0.1 WP_TESTS_DB_USER=root WP_TESTS_DB_PASSWORD= composer test

composer check      # structural rules for what ships
composer cs-check   # code style; composer cs-fix to apply
composer phan       # static analysis
```

| Path | What |
|---|---|
| `src/` | The package: PSR-4 `Tangible\Connect\`. Ships |
| `legacy/` | Framework code still to be ported, with its tests. Doesn't ship |
| `tests/phpunit/` | Integration tests |
| `tests/structure/` | Checks on what ships |

## License

GPL-2.0-or-later.
