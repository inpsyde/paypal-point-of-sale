# E2E Test Setup & Run Instructions

End-to-end tests use [Playwright](https://playwright.dev/) and run against a local WordPress environment managed by [`@wordpress/env`](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-env/) (Docker).

---

## Prerequisites

- Docker Desktop running
- Node.js 22+
- Composer
- `rsync` and `zip` available in your shell (standard on macOS/Linux)

---

## Local Setup

### 1. Install Node dependencies

```bash
npm ci
```

### 2. Copy and fill in environment variables

```bash
cp .env.example.e2e .env
```

Edit `.env` and fill in at minimum:

| Variable | Description |
|----------|-------------|
| `WP_BASE_URL` | WordPress URL — default `http://127.0.0.1:8100` |
| `WP_USERNAME` | WordPress admin username — default `admin` |
| `WP_PASSWORD` | WordPress admin password — default `password` |
| `STORAGE_STATE_PATH` | Auth state directory — default `./storage-states` |
| `STORAGE_STATE_PATH_ADMIN` | Admin auth state file — default `./storage-states/admin.json` |
| `PAYPAL_POS_API_KEY` | PayPal POS sandbox API key (required for upgrade/connect tests only) |

### 3. Start wp-env

```bash
npx wp-env start
```

### 4. Run the full setup script

```bash
npm run e2e:setup
```

This builds a plugin zip from your working tree (`composer install` + asset build), installs it into wp-env via WP-CLI, and prepares WordPress (pretty permalinks, WooCommerce activation). Tests install from this zip rather than a source bind-mount, so they exercise the real end-user install path. CI tests the Build and distribute package instead (see [CI](#ci)); to test that package locally, download it from a Build and distribute run and save it as `tests/qa/resources/files/paypal-point-of-sale.zip`.

---

## Running Tests

```bash
# All tests
npm run e2e:test

# Smoke suite only
npm run e2e:smoke

# Critical path suite
npm run e2e:critical

# Regression suite
npm run e2e:regression
```

To run just one test, add `--no-deps` so it skips the full setup chain (see [Test Dependency Model](#test-dependency-model)):

```bash
npx playwright test --grep "POS-581" --no-deps
```

### Test Suite Layout

Tests live under `tests/qa/tests/`, one numbered folder per shard:

| Folder | Covers |
|--------|--------|
| `01-plugin-foundation/` | Install, reinstall, activate, deactivate, delete the plugin |
| `02-onboarding/` | Connecting to the PayPal POS sandbox via the onboarding wizard |
| `03-product-sync/` | WooCommerce ↔ POS product sync |
| `04-stock-sync/` | WooCommerce ↔ POS stock/inventory sync |
| `05-webhook/` | Webhook registration with PayPal POS |

Each test's title ends with one or more tags: `@smoke`, `@critical` or `@regression`. The `e2e:smoke`, `e2e:critical` and `e2e:regression` scripts above select tests by these tags with `--grep`.

---

## PHP Development Workflow (live reload)

By default the plugin source is NOT bind-mounted to the WordPress plugins directory, so PHP file changes require rebuilding the zip and re-running `e2e:setup`.

For faster PHP iteration during development, create a `.wp-env.override.json` at the project root (it is gitignored):

```json
{
  "mappings": {
    "wp-content/plugins/paypal-point-of-sale": ".",
    "plugin-source": "."
  }
}
```

Then restart wp-env:

```bash
npx wp-env start --update
```

PHP changes are now reflected immediately without rebuilding. Remove the override before final test runs so CI conditions are reproduced locally.

---

## Stopping / Resetting the Environment

```bash
# Stop containers (keeps database)
npx wp-env stop

# Full reset — destroys database and reinstalls WordPress
npx wp-env destroy && npx wp-env start && npm run e2e:setup
```

There's also a Playwright-native reset that works against whatever target your `.env` points to (`wpenv` or a remote host like Kinsta):

```bash
npm run e2e:env:reset
```

This resets WordPress + WooCommerce and configures the store for sync testing (permalinks, site visibility, tax settings, WooCommerce REST API keys). It's manual-only — no test suite or CI job triggers it automatically — and it does **not** install the PayPal POS plugin itself, so follow it with `npm run e2e:setup` (local) or the manual install steps in [Remote Environment](#remote-environment-kinsta-tst) (Kinsta).

> ⚠️ Destructive and irreversible — deletes all WordPress files and the database on the target environment. Double-check `WP_BASE_URL`/`WPCLI_ENV_TYPE`/`SSH_HOST` in your `.env` before running this against Kinsta.

### Running everything, in order, on a fresh environment

```bash
npx wp-env start                 # or point .env at Kinsta instead
npm run e2e:setup                # build + install the plugin (wpenv only — see Kinsta section for remote)
npm run e2e:env:reset            # WordPress/WooCommerce reset + store config
npm run e2e:test                 # or e2e:smoke / e2e:critical / e2e:regression
```

---

## Test Dependency Model

A run always follows this order: environment reset (opt-in) → WooCommerce store settings → plugin foundation → onboarding → connect to PayPal POS → product sync, stock sync and webhook → disconnect. The store is set up once, and PayPal POS is connected once and shared by product sync, stock sync and webhook. Playwright doesn't fix the order of these three, so none of them relies on another's state.

With `--no-deps`, the product sync and stock sync specs still check once per worker that the plugin is active, PayPal POS is connected and the WooCommerce API keys work, and fix what isn't. The other store settings (site visibility, general settings, taxes) come only from the store setup, so on a fresh site run a full suite once, or `npx playwright test --project=setup:woocommerce`, before you use `--no-deps`.

You'll always see one test show as skipped — that's `setup:env`'s destructive reset, which only runs when you explicitly call `npm run e2e:env:reset`.

---

## Remote Environment (Kinsta tst)

To run against `https://stg-tstpaypalpospaypal-ppostest.kinsta.cloud/`, configure `.env` with SSH vars (see `.env.example.e2e` for the full list). Retrieve the host, port, login, and path from the Kinsta dashboard → `tst` environment → SSH/SFTP info.

Optionally start from a clean database with `npm run e2e:env:reset` (see above).

No `wp-env start` or `e2e:setup` needed. Pre-install the plugin on Kinsta first:

```bash
composer install --no-dev --prefer-dist
npm run e2e:build-zip        # or run the rsync+zip block from e2e:setup manually

scp -P <port> tests/qa/resources/files/paypal-point-of-sale.zip <login>@<host>:/tmp/
ssh -p <port> <login>@<host> \
  "wp plugin install woocommerce --activate; \
   wp plugin install /tmp/paypal-point-of-sale.zip --force && \
   wp rewrite structure '/%postname%/' --hard && \
   wp plugin activate woocommerce"
```

WooCommerce is a hard prerequisite for the PayPal POS plugin — install it before installing the zip above (the `;` lets the chain continue even if WooCommerce is already present). Skip it entirely if you already ran `npm run e2e:env:reset`, which installs it for you.

Then run tests normally — the CLI routes over SSH automatically:

```bash
npm run e2e:smoke
```

---

## CI

Tests run automatically via `.github/workflows/e2e-tests.yml`:

| Job | Trigger | Target |
|-----|---------|--------|
| Smoke tests | Every push to a `dev/**` branch | wp-env (local) |
| Full E2E suite | `workflow_dispatch` → `TARGET=wpenv` | wp-env (local) |
| Kinsta E2E suite | `workflow_dispatch` → `TARGET=kinsta` | Kinsta tst (`stg-tstpaypalpospaypal-ppostest.kinsta.cloud`) |

Every job tests the package we ship: the `build` job runs the reusable Build and distribute workflow, so PHP-Scoper and `.distignore` apply, and each test job zips that package as `paypal-point-of-sale.zip`, the file the tests install. The plugin folder stays `zettle-pos-integration/`, as on WordPress.org. The smoke tests run on push rather than on `pull_request`, because Build and distribute can't check out the pull request merge ref. The wp-env PRE_SCRIPT then prepares WordPress like `npm run e2e:setup`. The Kinsta job first reinstalls the Kinsta site (`E2E_CONFIRM_RESET=true`) by running the reset script on Kinsta over SSH. The tests then install the zip through wp-admin, as on wp-env, and run their WP-CLI commands on Kinsta over SSH. Because every run reinstalls the one shared site, Kinsta runs from all branches go one at a time (concurrency group `kinsta-tst`). Smoke and wp-env runs from different branches run in parallel.

**Why Kinsta:** ngrok isn't configured for PayPal POS yet, so the wp-env site in CI can't receive webhooks from PayPal POS. The webhook tests (POS-585, POS-591) skip on wp-env and run only on Kinsta, which is publicly reachable.

**Kinsta CI requires four GitHub secrets** (Settings → Secrets and variables → Actions):

| Secret | Value |
|--------|-------|
| `QA_KINSTA_ENV_FILE` | Full `.env.ci` contents (template: `.env.example.ci`) with `WP_BASE_URL=https://stg-tstpaypalpospaypal-ppostest.kinsta.cloud`, `WPCLI_ENV_TYPE=ssh`, and SSH vars |
| `QA_KINSTA_SSH_KEY` | Private SSH key (add the matching public key in Kinsta dashboard → SSH keys) |
| `QA_KINSTA_SSH_HOST` | Kinsta SSH hostname |
| `QA_KINSTA_SSH_PORT` | Kinsta SSH port |
