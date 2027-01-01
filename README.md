# PayPal POS for WooCommerce

Connect your WooCommerce store to PayPal POS (Point of Sale) and keep your products and stock in sync across both. Manage your catalog in WooCommerce, push it to your PayPal POS product library, and let stock levels stay accurate on both sides as sales come in.

## Installation

The best way to use this package is through Composer:

```bash
$ composer require inpsyde/paypal-point-of-sale
```

## Requirements

* PHP >= 8.2
* WordPress >= 6.8
* WooCommerce >= 10.2

## Development

0. Install Docker and [DDEV](https://ddev.readthedocs.io/en/stable/). Edit the configuration in the [`.ddev/config.yml`](.ddev/config.yaml) file if needed.
1. Get your [packagist token](https://packagist.com/orgs/inpsyde),
copy/hardlink your Composer `auth.json` (from `~/.config/composer/auth.json` or `~/.composer/auth.json`)
to `~/.ddev/homeadditions/.composer/auth.json`
2. Run `make setup` to set up DDEV and install dependencies. Go to https://paypal-point-of-sale.ddev.site
3. Run `make lint test` to run the linter and tests.

Use `make reset` for reinstallation (will destroy all site data).
You may also need `make restart` to apply the config changes.

See [Makefile](/Makefile) for other useful commands.

For Windows users: `make` is not included out-of-the-box, but you can simply copy the commands from [Makefile](/Makefile) to `cmd`,
e.g. `ddev exec phpcs`, `ddev exec phpstan analyze` instead of `make lint`.

### Webhooks

For testing webhooks locally, follow these steps to set up ngrok:

0. Install [ngrok](https://ngrok.com/).

1. Run our wrapper Bash script, which will start `ddev share` and replace the URLs in the WP database:
   ```
   make ngrok
   ```

For other environments, you can instead run `ngrok http -host-header=rewrite paypal-point-of-sale.myhost`
and set the `NGROK_HOST` env variable to the host that you got from `ngrok`, like `abcd1234.ngrok.io`.
In this case, ngrok will be used only for the webhook listening URL (`paypal-pos.webhook.listener.url` service).
The URLs displayed on the WordPress pages, used in redirects, etc. will still remain local.

### Tests

Set the API key in `.env.phpunit` and run this to execute all tests in all modules:

```text
make test
```

`make test-unit` runs only the unit tests, without calling the PayPal POS API.

You can also run

```bash
vendor/bin/phpunit
```

to execute tests only in a single module (after `cd` to its directory inside `modules.local`),
or to execute only integration/acceptance tests in the repository root.

The end-to-end (Playwright) tests are documented in [docs/qa/README.md](docs/qa/README.md).

### Linter

Run this to execute PHP_CodeSniffer and PHPStan, checking code style and quality in all modules:

```bash
make lint
```

You can also run

```bash
../../vendor/bin/phpcs .
```

to execute it only in a single module (after `cd` to its directory inside `modules.local`).

### Publishing to WordPress.org

Two GitHub Actions write to the plugin's SVN repository on WordPress.org:

* [`WordPress.org release`](.github/workflows/wordpress-org-release.yml) publishes a new plugin version.
* [`WordPress.org plugin page`](.github/workflows/wordpress-org-plugin-page.yml) updates the plugin page between releases: `readme.txt`, banners, icons, and screenshots.

#### Releasing a version

The [`WordPress.org release`](.github/workflows/wordpress-org-release.yml) workflow wraps [`inpsyde/reusable-workflows`' `wordpress-org-release.yml`](https://github.com/inpsyde/reusable-workflows/blob/main/docs/wordpress-org-release.md).

Trigger it manually (`workflow_dispatch`) with:

* **`PLUGIN_VERSION`** — the version to publish, as `MAJOR.MINOR.PATCH`. Must match both the `Version:` header in
  `zettle-pos-integration.php` and the `Stable tag` in `readme.txt`.
* **`GIT_REF`** — the build branch or tag to publish, e.g. `main`. This must be a *build* branch (created by the
  [`Build`](.github/workflows/build.yml) workflow, `dev/main` → `main`), never a `dev/*` source branch — those still
  carry a `{VERSION}` placeholder instead of a real version number, and the workflow will refuse to run against one.
* **`UPDATE_TRUNK_ONLY`** — when `true` (default), only SVN trunk is updated; set to `false` to also cut a new SVN tag.

#### Updating the plugin page without a release

The plugin page assets live in [`.wordpress-org/`](.wordpress-org), which mirrors the SVN `/assets` folder. The plugin zip does not include it.

To change the plugin page, for example a new `Tested up to` value or a new screenshot:

1. Change `readme.txt` or the files in `.wordpress-org/`, and merge the change into `dev/develop`.
2. Run the [`WordPress.org plugin page`](.github/workflows/wordpress-org-plugin-page.yml) workflow from `dev/develop` with `DRY_RUN` on, and check the uploaded artifact. The workflow skips every other branch.
3. Run it again with `DRY_RUN` off.

The inputs:

* **`SYNC_README`**: copies `readme.txt` to the SVN tag named in its `Stable tag`, and to trunk unless trunk holds unreleased changes. The `Stable tag` must match the one in SVN trunk: a new version goes out through a release.
* **`SYNC_ASSETS`**: mirrors `.wordpress-org/` to SVN `/assets`. A file removed from `.wordpress-org/` is deleted on WordPress.org.

The workflow wraps `wordpress-org-plugin-page.yml` from [`inpsyde/reusable-workflows`](https://github.com/inpsyde/reusable-workflows).

## Crafted by Syde

The team at [Syde](https://syde.com) is engineering the Web since 2006.

## License

Copyright (c) 2025 Syde

Good news, this plugin is free for everyone! Since it's released under the [GPL-2.0 License](LICENSE) you can use it free of charge on your personal or commercial website.

## Contributing

All feedback / bug reports / pull requests are welcome.
