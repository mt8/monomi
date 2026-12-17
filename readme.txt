=== WPMonomi – Update Risk Score ===
Contributors: mt8biz, next-season, websoudan
Tags: updates, plugins, risk, ai, maintenance
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Scores the risk (0–100) of each pending plugin update on your site, with reasons, so you can decide what to update first and what to test.

== Description ==

Monomi ("scout" in Japanese) looks ahead at your pending plugin updates and tells you which ones are likely to break *this* site.

For each plugin with an update it shows:

* a score from 0 to 100 and a level: low, medium or high, or *blocker* when the new version's WordPress or PHP requirements are not met,
* the confidence of the score,
* the reasons, with the evidence found on this site,
* a recommended action: OK to update, update after a backup, test on staging first, or hold.

**Scores are triage hints, not predictions. Monomi does not guarantee that an update is safe. Always take a backup before updating.**

= What it checks =

* **The update itself**: the version change, skipped releases, WordPress/PHP requirements, "Tested up to", release age, breaking changes in the upgrade notice, dependent plugins and the plugin type. Security fixes are shown separately as urgency.
* **Template overrides**: theme copies of plugin templates (WooCommerce, The Events Calendar, LearnPress and others) that the update makes outdated.
* **Code diff**: functions, classes, hooks, blocks and other code the update removes or changes, and where your theme, other plugins, mu-plugins and posts use them. Only when you start an analysis yourself.
* **Support forum**: bug reports in the plugin's WordPress.org forum since the release, compared with what is usual for that forum.
* **AI (optional, WordPress 7.0 or later)**: if an AI provider is set up in **Settings > Connectors**, it reads the changelog and corrects the score. Monomi has no API keys of its own; without a provider it uses rule-based scores only.

How the points are combined is explained in the [design document](https://github.com/mt8/monomi/blob/main/docs/DESIGN.md).

= Where it shows up =

* Plugins screen and Dashboard > Updates: a badge in each update row, and an "analyze all" button.
* Tools > Monomi: the full list, details, re-analysis, settings and template overrides.
* REST API (`monomi/v1`), WP-CLI (`wp monomi`) and the Abilities API, for scripts and AI agents.
* MainWP: a connected MainWP Dashboard can read the summary and start an analysis through MainWP Child.

Analysis runs only when you ask for it, so no AI cost is incurred until you click "Analyze". Automatic analysis with WP-Cron can be turned on, with limits per run and per day.

= External services =

Monomi connects only to the hosts below, over HTTPS. It never runs or installs downloaded code, sends nothing to its authors and does no tracking. The template, code diff and forum checks can each be turned off in Tools > Monomi.

**WordPress.org** ([privacy policy](https://wordpress.org/about/privacy/)): only the plugin slug and version are sent, in the URL, and only for plugins hosted on WordPress.org.

* api.wordpress.org: the changelog, release date and requirements, on every analysis.
* downloads.wordpress.org and plugins.svn.wordpress.org: file checksums, the templates your theme overrides, and, when you start an analysis yourself, the new version's zip for the code diff. Files are checked against the checksums and read as text; the zip is deleted right after.
* wordpress.org/support: the plugin's support forum RSS feed, at most once every 6 hours per plugin.

**The AI provider you set up in Settings > Connectors**, through the WordPress AI Client, only when you run an analysis or turn on automatic analysis. See the terms of your provider, for example OpenAI ([terms](https://openai.com/policies/terms-of-use/), [privacy](https://openai.com/policies/privacy-policy/)), Anthropic ([terms](https://www.anthropic.com/legal/commercial-terms), [privacy](https://www.anthropic.com/legal/privacy)) or Google ([terms](https://ai.google.dev/gemini-api/terms), [privacy](https://policies.google.com/privacy)).

* Sent: the plugin's name, slug, versions, changelog and upgrade notice; the WordPress, PHP and theme versions; and, unless turned off, the slugs and versions of active plugins, the paths of outdated template overrides, the names and locations (file and line) of code uses found by the diff, and the titles of forum bug reports.
* Never sent: your site URL, users, content, option values or code.
* Exception: the experimental "AI fix suggestions" (off by default) sends about 30 lines of your file around one usage when you click "Suggest a fix". Lines that look like a password or key are shown to you first. Monomi never changes files.

== Frequently Asked Questions ==

= Does it work without AI? =

Yes. Monomi then shows rule-based scores only.

= Does it update or block updates? =

No. Monomi only shows scores. It never updates, rolls back or holds updates.

= Does it run code downloaded from WordPress.org? =

No. Templates and the new version's zip are read as text after checking them against the WordPress.org checksums. Nothing is extracted, executed or installed.

= Does "no use found" mean the update is safe? =

No. The code diff is static and cannot follow dynamic calls, CSS or JavaScript. Uses it cannot confirm are listed as "possible".

= My theme overrides templates of another plugin. Can Monomi check them? =

Usually yes: Monomi finds copies of plugin files in the theme by folder name or contents. Use the `monomi_template_sources` filter to describe other layouts.

= Can I change the weights? =

Yes, with filters such as `monomi_rule_weights`, `monomi_evidence_caps`, `monomi_level_thresholds` and `monomi_recommendation`. See the [full list](https://github.com/mt8/monomi#filters).

== Changelog ==

= 1.2.3 =
* Change: the plugin is now named "WPMonomi – Update Risk Score". The slug, settings and hooks stay the same.
* Change: works on WordPress 6.8 and later. The AI correction still needs WordPress 7.0 or later; older versions show rule-based scores.

= 1.2.2 =
* Change: a shorter readme. The details of the scoring are in the design document.

= 1.2.1 =
* New: template overrides of plugins outside the built-in list are also found by matching the theme's files against the plugin's own, by folder name or contents.
* Change: these matches are cached until the plugin or the theme changes.

= 1.2.0 =
* New: `GET /wp-json/monomi/v1/summary`, a short summary of the scores for tools that manage many sites.
* New: a connected MainWP Dashboard can read the summary and start an analysis through MainWP Child. Turn it off with the `monomi_remote_enabled` filter.

= 1.1.1 =
* New: an upgrade notice that describes a breaking change, a migration or a manual update adds 12 points.
* Change: no 5-point "no use found" discount while "possible" uses remain.
* Tested up to WordPress 7.2.

= 1.1.0 =
* New (experimental, off by default): AI fix suggestions for code the update removes or changes, shown as a diff. Also `wp monomi suggest` and `POST /wp-json/monomi/v1/suggest`.
* Change: the admin script and style are versioned by modification time.

= 1.0.0 =
* First release on WordPress.org.

Earlier versions: see [GitHub Releases](https://github.com/mt8/monomi/releases).
