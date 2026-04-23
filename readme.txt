=== WP Hook Permissions ===
Contributors: namithjawahar
Tags: hooks, security, permissions, actions, filters
Requires at least: 6.0
Tested up to: 6.9.4
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Tracks, attributes, and permission-gates WordPress hook callbacks at runtime. Give administrators full visibility and control over which plugins can fire which hooks.

== Description ==

WP Hook Permissions is a must-use plugin that brings full transparency to the WordPress hook system. It tracks every `add_action()` and `add_filter()` call made by installed plugins and themes, attributes each callback to its source, and lets administrators allow or deny individual hooks per plugin — all without touching plugin code.

**Key features**

* **Runtime tracking** — passively observes hook registrations on every request and builds a persistent inventory.
* **Permission gating** — removes denied callbacks before they run. Only an explicit *Deny* blocks a hook; unknown plugins and new hooks are allowed by default (fail-open).
* **Activation review modal** — intercepts the Activate button on Plugins and Themes screens to show a grouped hook table before the plugin/theme goes live.
* **Update monitoring** — when a plugin is updated, newly discovered hooks are flagged and set to Deny-by-default until reviewed.
* **Admin UI** — Tools → Hook Permissions lists every tracked plugin with per-hook Allow/Deny toggles, grouped by category (system, admin, frontend, content, database, auth).
* **Static scanner** — tokenises plugin PHP files to discover hooks without executing code.
* **Blocked-execution log** — a rolling log of every callback that was removed, capped at 100 entries.
* **`permissions.json` support** — plugin authors can ship a `permissions.json` in their plugin root to document why hooks are registered; descriptions appear as notes in the UI.

**Fail-open defaults**

* A plugin not yet in the inventory → all its hooks are allowed.
* A hook not yet mapped for a known plugin → allowed.
* Only an explicit `false` stored in the permissions option blocks a hook.

**Hardened bypass list**

Core bootstrap hooks (`muplugins_loaded`, `plugins_loaded`, `setup_theme`, `after_setup_theme`, `init`, `wp_loaded`, `shutdown`) are never gated, preventing accidental site breakage.

== Installation ==

1. Download the latest release zip from the [GitHub Releases page](https://github.com/smartlogix/wp-hook-permissions/releases).
2. Unzip the archive.
3. Upload the `wp-hook-permissions/` folder to `wp-content/mu-plugins/`.
4. Upload (or create) `wp-content/mu-plugins/plugins.php` as the universal MU loader — it is included in the release zip.
5. Must-use plugins are activated automatically; no activation step is needed.

Alternatively, if you manage MU plugins via Git, clone the repository directly into `wp-content/mu-plugins/wp-hook-permissions/`.

== Frequently Asked Questions ==

= Does this plugin slow down my site? =

The overhead is minimal. Hook scanning runs on the `all` pseudo-hook using a fast in-memory set to skip already-seen callbacks. The permission store is warmed with a single `get_option()` call per request.

= What happens if I deny a hook a plugin needs? =

The plugin/theme will lose that functionality. The blocked-execution log (Tools → Hook Permissions → Log) records every removed callback so you can identify and re-allow anything that breaks.

= Can plugin authors document their hooks? =

Yes. Place a `permissions.json` file at your plugin root mapping hook names to description strings. WP Hook Permissions displays these notes in the review modal and the settings table. The file never auto-grants permissions; it is informational only.

= Is this compatible with WordPress Multisite? =

The plugin is designed for single-site installs. Multisite compatibility has not been tested in this release.

= Where are permissions stored? =

In the `wphp_permissions` wp_options row (autoload: no). The hook inventory is in `wphp_hook_inventory` (autoload: no). Both are removed on uninstall.

== Screenshots ==

1. Tools → Hook Permissions — per-plugin hook table with Allow/Deny toggles.
2. Activation review modal — shows every hook before a plugin goes live.
3. Blocked-execution log — rolling audit trail of removed callbacks.

== Changelog ==

= 0.1.0 =
* Initial release.
* Runtime hook tracker with source attribution.
* Permission store with fail-open defaults and schema migration.
* Execution controller with bypass-hook list.
* Static scanner (tokeniser-based, no code execution).
* Update monitor — new hooks on upgrade are denied by default.
* Admin UI under Tools → Hook Permissions.
* Activation review modal on Plugins and Themes screens.
* Blocked-execution log (rolling, capped at 100 entries).
* `permissions.json` support for plugin-authored hook notes.
* Uninstall cleanup script.

== Upgrade Notice ==

= 0.1.0 =
Initial release — no upgrade steps required.
