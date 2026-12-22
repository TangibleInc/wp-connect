# wp-connect

`tangible/wp-connect` connects a WordPress plugin to [tangible.one](https://tangible.one): the site's account connection, what people agreed to share, and the setup questions about both.

**Status: being ported. There's no release yet.** So far a plugin can register, the site can connect to tangible.one and disconnect, answers about usage data and marketing are kept and delivered, and a plugin's setup asks for both. Next comes the Tangible Hub page, where people can change their mind later. The code comes from [`tangible/framework`](https://github.com/TangibleInc/framework), extracted with its history at framework `main` `dc05e91`. What's left of it sits in [`legacy/`](legacy/), unloaded and unshipped, and moves into `src/` piece by piece.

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
- **`short_title`** is optional: the plugin's name in a sentence. The title otherwise.
- **`release_notes_title`** is optional: how the marketing question is worded.

## The connection

There is one per site, shared by every free Tangible plugin: connecting from one connects them all, and so does disconnecting. `$connect->isConnected()` says whether there is one, and `$connect->site()` has the rest, including the links that start and end it.

It is also shared with plugins still on `tangible/framework`, because tangible.one allows a site one verified connection. So these names and their formats are the framework's, and can't change here alone:

| Shared | What |
|---|---|
| `tangible_connect_site` | Option: the token, its status and the account |
| `tangible_connect_site_id` | Option: this site's identity for the grant |
| `tangible/v1/connect/verify` | The REST address tangible.one calls to verify the site |
| `tangible_connect_connected`, `tangible_connect_cleared` | Actions, after connecting and after the connection is gone |
| `tangible_connect_is_local_site` | Filter: whether tangible.one can't reach this site, so shouldn't try |

A site can point at another tangible.one in `wp-config.php`: `TANGIBLE_CLOUD_API`, or `TANGIBLE_CLOUD_URL` as the updater does. `TANGIBLE_CONNECT_APP_URL` overrides where the admin approves.

## Answers

Two questions have an answer: `telemetry` (usage data) and `marketing`. One answer covers the whole site, whichever plugin asked.

```php
if (!$connect->isAnswered('marketing')) {
    // ask, then:
    $connect->record('marketing', granted: true, wording: $exactTextShown, email: $typedAddress);
}
```

- An answer applies at once. If tangible.one can't be reached, it is sent later.
- On a site that isn't connected, a no stays on the site: sending it would be the contact the person just refused. A no that takes back a yes tangible.one already has is sent.
- The caller checks the nonce and that the person may answer for the site.

Usage data itself isn't collected or sent by this package, only the answer about it.

Answers are shared with `tangible/framework` too, so a no given to a plugin on either stops both: the option `tangible_consent_outbox`, and the action `tangible_consent_recorded` after each answer.

## In a plugin's setup

When the plugin also uses [`tangible/wp-onboarder`](https://github.com/TangibleInc/wp-onboarder), its setup gets these by itself. Registering in either order works.

| Question | Where | Asked when |
|---|---|---|
| `connect` | A card on Welcome, for a plugin that has a Welcome | Always; shows the account once connected |
| `telemetry` | A "Usage data" step | The site isn't connected and hasn't answered |
| `marketing` | A release notes band on Done | Nobody has answered, here or on the account |

A connected site isn't asked about usage data: its account accepted tangible.one's Terms.

The usage data step lists what would be sent, with this site's values. A plugin adds its own content to the list with the `tangible_connect_content_counts` filter, or changes whole rows with `tangible_connect_usage_rows`; `tangible_connect_host` names a hosting provider it doesn't recognise. See [`UsageData`](src/UsageData.php).

## Rules this package keeps

- Nothing is sent to tangible.one before someone chooses to.
- One file, `src/SiteConnection.php`, may make HTTP requests, and TLS is always verified.
- It works without [`tangible/wp-onboarder`](https://github.com/TangibleInc/wp-onboarder). When a plugin uses both, the setup questions are added through the onboarder's hooks.
- Classes only, no functions or namespace constants. PHP namespaces ignore case, so this package shares one with the framework's `tangible\connect`, and both can be on a site.
- `Connect::register()` is the only static entry point. Behind it are ordinary objects.

CI checks the ones it can: see [`tests/structure/check.sh`](tests/structure/check.sh).

## Development

Needs PHP 8.2+, Composer, Node 24 and, for PHPUnit, a MySQL or MariaDB server.

```sh
composer install

# PHPUnit, on the WordPress test suite. Needs an empty database, wp_connect_test by
# default; every table in it is dropped on each run.
WP_TESTS_DB_HOST=127.0.0.1 WP_TESTS_DB_USER=root WP_TESTS_DB_PASSWORD= composer test

composer check      # structural rules for what ships
composer cs-check   # code style; composer cs-fix to apply
composer phan       # static analysis

npm install
npm run dev         # a demo site on http://127.0.0.1:9410, logged in; src/ is live
npm run fixture     # rebuild the demo plugin, once and after changing composer.json
npm run test:e2e    # browser tests; screenshots go to test-results/screens/
```

| Path | What |
|---|---|
| `src/` | The package: PSR-4 `Tangible\Connect\`. Ships |
| `legacy/` | Framework code still to be ported, with its tests. Doesn't ship |
| `tests/phpunit/` | Integration tests |
| `tests/structure/` | Checks on what ships |
| `tests/e2e/`, `tests/e2e-without/` | Browser tests, on a demo plugin with and without Connect |
| `tests/fixtures/` | The demo plugin, and a stand-in for tangible.one: the demo sites never contact the real one |

## License

GPL-2.0-or-later.
