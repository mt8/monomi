# Monomi

[![Try Monomi in WordPress Playground](https://img.shields.io/badge/WordPress_Playground-Try_the_demo-3858e9?logo=wordpress&logoColor=white)](https://playground.wordpress.net/?blueprint-url=https://raw.githubusercontent.com/mt8/monomi/main/playground/blueprint.json)

A WordPress plugin that scores the risk (0–100) of each pending plugin update on your site, with the reasons, so you can decide what to update first and what to test. The reasons come from the changelog, the size of the version change and this site's setup, as well as theme template overrides, a diff of the old and new code, and bug reports in the plugin's WordPress.org support forum.

The design is described in [docs/DESIGN.md](docs/DESIGN.md). The user-facing description is in [readme.txt](readme.txt).

> Scores are triage hints, not predictions. Monomi does not guarantee that an update is safe.

## Features

- **Risk score per pending update**: a 0–100 score, a level (low / medium / high, or *blocker* when the new version's WordPress or PHP requirements are not met), the confidence, the reasons and a recommended action (OK to update / update after a backup / test on staging first / hold).
- **Rule-based scoring**: version change, skipped releases, WordPress/PHP requirements, "Tested up to", release age, dependent plugins and plugin type. Security fixes in the changelog are shown separately as urgency.
- **Template overrides**: compares the active theme's overrides of plugin templates (WooCommerce, The Events Calendar, LearnPress, or any plugin's templates found in the theme by folder name or contents) with the installed and the new templates (`@version` and SHA-256).
- **Code diff**: on a manual analysis, downloads the new version's zip from WordPress.org, verifies it against the WordPress.org checksums, reads it without extracting or executing anything, and finds where the theme, other plugins, mu-plugins and published posts use the functions, classes, hooks, blocks and other symbols the update removes or changes.
- **Support forum**: reads the plugin's WordPress.org support forum RSS and counts bug-report-like topics since the new version was released, compared with what is usual for that forum.
- **Optional AI correction**: when an AI provider is configured in WordPress, it reads the changelog for the version range and corrects the rule score (−20 to +30).
- **AI fix suggestions (experimental, off by default)**: for a usage the code diff found, "Suggest a fix" sends the lines around it, with the symbol's old and new definitions and changelog lines, to the configured AI provider and shows the answer as a diff. Files are never changed. Lines that look like they hold a password or key are not sent without a confirmation.
- **Where it shows up**: a badge in the update rows of the Plugins screen and Dashboard > Updates, Tools > Monomi (list, details, re-analysis, settings, template overrides), the REST API (`monomi/v1`, with `GET monomi/v1/summary` for tools that manage many sites), MainWP (sites that run MainWP Child answer their Dashboard, see `docs/DESIGN.md` §10.1), WP-CLI (`wp monomi list|analyze|diff|forum|templates|suggest|cleanup`) and the Abilities API (`monomi/get-scores`, `monomi/analyze`, `monomi/get-job`, `monomi/get-template-overrides`).

## Try it in WordPress Playground

The button at the top opens a demo site in [WordPress Playground](https://playground.wordpress.net/) with Monomi from the `main` branch ([playground/blueprint.json](playground/blueprint.json)). It sets up the same kinds of cases the integration tests check, with real plugins from WordPress.org:

| Pending update | What Monomi finds |
|---|---|
| WooCommerce 10.0.0 → latest | Template overrides in the child theme: `cart/cart.php` and `checkout/review-order.php` become outdated (checkout path), `single-product/meta.php` is already outdated, `loop/add-to-cart.php` is fine |
| Contact Form 7 5.9 → latest (major) | Code diff: the child theme calls removed functions (`wpcf7_add_shortcode`, `wpcf7_scan_shortcode`), one only behind `function_exists()`, a function that now needs more arguments, and a hook that is no longer fired |
| Classic Editor 1.6 → latest | A small update with no usages |

The child theme ([playground/monomi-demo-child](playground/monomi-demo-child)) is built on Storefront. The WooCommerce overrides are copied from the installed templates when the site starts. Click **Analyze update risk for all plugins** on Dashboard > Updates; it takes about a minute. No AI provider is configured, so the scores are rule-based. `playground/` is not part of the plugin zip.

## Requirements

- WordPress 6.8 or later. The AI correction needs 7.0 or later (AI Client and Connectors API) and the abilities need 6.9 or later (Abilities API)
- PHP 7.4 or later
- AI is optional. Monomi only uses the provider configured in **Settings > Connectors**. The plugin has no API keys or secrets of its own; without a provider it works with rule-based scores only.

## Development

```sh
composer install

composer run lint      # PHPCS (WordPress Coding Standards + PHPCompatibilityWP, PHP 7.4+)
composer run phpcbf    # Fix what PHPCBF can fix
composer run test      # Unit tests (no WordPress needed)
```

### Local site with wp-env

`.wp-env.json` runs WordPress 7.2 on PHP 8.3 with this plugin active and debugging on (the log is mapped to `./debug.log`).

```sh
npx @wordpress/env start          # http://localhost:8888 (admin / password)
npx @wordpress/env run cli wp plugin install contact-form-7 --version=5.9 --activate
npx @wordpress/env run cli wp monomi list
npx @wordpress/env run cli wp monomi analyze --all
```

To try the AI correction, configure a provider (an Anthropic, Google or OpenAI provider plugin) in Settings > Connectors. The key is stored in WordPress, never in this repository.

### Integration tests

The integration tests run on the WordPress test suite and need Docker (wp-env) or MySQL. Requests to WordPress.org are mocked.

```sh
# With wp-env
npx @wordpress/env start
npx @wordpress/env run tests-cli --env-cwd=wp-content/plugins/monomi \
  vendor/bin/phpunit --testsuite integration --bootstrap tests/phpunit/bootstrap.php

# Or with a local MySQL
bin/install-wp-tests.sh wordpress_test root '' localhost latest
vendor/bin/phpunit --testsuite integration --bootstrap tests/phpunit/bootstrap.php
```

### CI

`.github/workflows/ci.yml` runs on pushes and pull requests to `main`:

- PHPCS, a PHP syntax check and the unit tests on PHP 7.4, 8.2, 8.3, 8.4 and 8.5
- the integration tests on the same PHP versions with the latest WordPress, and on WordPress 6.8 (the minimum) with PHP 7.4 to 8.4, with MySQL 8.0
- Plugin Check (`wordpress/plugin-check-action`)

## Releasing

1. Set the same version in the plugin header (`Version:`) and the `VERSION` constant in `monomi.php`, and in `Stable tag:` in `readme.txt`. Add a `= <version> =` entry under `== Changelog ==` in `readme.txt`.
2. Push a version tag (`0.9.0` or `v0.9.0`).

`.github/workflows/release.yml` checks that the three versions and the tag match, builds `monomi-<version>.zip` without the files listed in `.distignore` (tests, docs, configuration, `vendor/` and so on), and creates a GitHub Release with the zip attached. The release notes come from the version's changelog entry in `readme.txt`. A tag with a hyphen (for example `1.0.0-rc.1`) makes a pre-release. On pull requests the workflow only builds the zip as a workflow artifact.

### WordPress.org

After the GitHub Release, the `wporg` job publishes the tag to the plugin's SVN repository with [10up/action-wordpress-plugin-deploy](https://github.com/10up/action-wordpress-plugin-deploy): `trunk`, `tags/<version>` and the banners and icons in `.wordpress-org` (to SVN `assets/`), leaving out the files in `.distignore`. Pre-releases are not deployed. To deploy a tag that already exists, run the Release workflow by hand with `deploy_tag` set to it.

`.github/workflows/wporg-assets.yml` pushes only `readme.txt` and `.wordpress-org` when they change on `main` (for example after raising `Tested up to`), using [10up/action-wordpress-plugin-asset-update](https://github.com/10up/action-wordpress-plugin-asset-update). It skips while the readme's `Stable tag` has no git tag yet, so a release PR waits for its tag.

Both need the repository secrets `SVN_USERNAME` and `SVN_PASSWORD` (the SVN password set in the WordPress.org profile, not the login password) and run in the `wordpress.org` environment, where required reviewers can be added.

To build the zip locally, use [wp-cli/dist-archive-command](https://github.com/wp-cli/dist-archive-command):

```sh
wp dist-archive . ./build
```

## Translations

The plugin does not bundle or load translation files: WordPress installs them from [translate.wordpress.org](https://translate.wordpress.org/projects/wp-plugins/monomi/). The Japanese translation is kept in `languages/` as the source to import there. The directory is not part of the plugin zip (`.distignore`).

| File | Project on translate.wordpress.org |
|---|---|
| `languages/monomi-ja.po` | The plugin's strings: "Stable (latest release)" and "Development (trunk)" |
| `languages/monomi-readme-ja.po` | `readme.txt`: "Stable Readme (latest release)" and "Development Readme (trunk)" |

To upload: open the project's Japanese page, choose **Import Translations** at the bottom and select the file. To bring the files up to date with what is on translate.wordpress.org, use **Export** there (all current, as `.po`) and replace them.

After strings change in the code, add the new ones to the plugin's file before translating them:

```sh
wp i18n make-pot . /tmp/monomi.pot --exclude=vendor,node_modules,tests,build,playground
msgmerge --update --no-fuzzy-matching --backup=none languages/monomi-ja.po /tmp/monomi.pot
```

The readme's strings are cut by translate.wordpress.org from `readme.txt` (paragraphs as HTML), so they cannot be generated here: after a release, translate the new ones there, or add them to the file in the same form as its other entries, and import.

## Filters

| Filter | Purpose |
|---|---|
| `monomi_rule_weights` | Rule weights (`Rule_Scorer::DEFAULT_WEIGHTS`, including `template_*`, `code_*` and `forum_*`) |
| `monomi_evidence_caps` | Most points each kind of evidence adds (templates 30 / code 60 / forum 25) |
| `monomi_rule_score` | Rule score after the kinds of evidence are combined |
| `monomi_ai_adjustment` | Points the AI's correction moves the rule score |
| `monomi_level_thresholds` | Level thresholds (medium 30 / high 60) |
| `monomi_recommendation` | Recommended action |
| `monomi_template_sources` | Template override definitions (`Template_Sources::KNOWN`) |
| `monomi_forum_keywords` | Patterns for bug-report-like forum topics (`Forum_Monitor::DEFAULT_KEYWORDS`) |
| `monomi_plugin_categories` | Known slugs per plugin type |
| `monomi_job_time_budget` | Seconds one job slice may use |
| `monomi_remote_enabled` | Whether the site answers a remote management tool (second argument: the tool, `mainwp`). Return false to turn it off; the tool then sees the site as one without Monomi |
| `monomi_max_package_bytes` | Largest zip downloaded for the code diff, in bytes |
| `monomi_package_limits` | Limits when reading a zip |
| `monomi_changelog_max_length` | Longest changelog sent to the AI, in characters |
| `monomi_history_size` | History entries kept per plugin |
| `monomi_analysis_result` | Analysis result before it is stored |
| `monomi_ai_client` | Replaces the AI client (for tests) |

## License

GPL-2.0-or-later. See the plugin header in `monomi.php` and [readme.txt](readme.txt).
