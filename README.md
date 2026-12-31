# Frosh Tools

[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE.md)
[![Shopware](https://img.shields.io/badge/Shopware-6.6%20%7C%206.7-189eff.svg)](https://www.shopware.com/)
[![Packagist](https://img.shields.io/packagist/v/frosh/tools.svg)](https://packagist.org/packages/frosh/tools)

**Operator toolkit for Shopware 6** — health checks, cache & queue ops, security audits, logs, Elasticsearch tooling, and more, directly in the Administration.

Maintained by [FriendsOfShopware](https://friendsofshopware.com).  
Repository: [github.com/FriendsOfShopware/FroshTools](https://github.com/FriendsOfShopware/FroshTools)

---

## Why Frosh Tools?

Shopware shops accumulate operational work that usually needs SSH, Redis CLIs, Elasticsearch dashboards, or ad-hoc scripts. Frosh Tools brings those day-to-day tasks into the Admin under **Settings → Plugins → Tools**, so merchants and developers can inspect and act without leaving the browser.

| For operators | For developers |
| --- | --- |
| Clear caches & compile themes | System health + performance recommendations |
| Inspect queues and scheduled tasks | Feature flags, state machines, webhooks |
| Read production logs | Elasticsearch console & index lifecycle |
| Security overview + SBOM export | File integrity for core and extensions |
| Monitor tasks/queues via CLI mail alerts | Redis namespace/tag cleanup helpers |

Compatible with **Shopware 6.6 and 6.7**.

---

## Shopmon integration

Create or remove monitoring credentials in the **Shopmon** tab.
FroshTools manages a dedicated ACL role and refreshes its permissions on plugin installation and updates.
Repeating setup preserves existing credentials.
The setup code and credentials are shown only once, immediately after manual creation.
Copy the code before leaving the tab; to obtain a new code later, remove and recreate the integration and reconnect Shopmon.
Credentials are no longer stored in system configuration, and updates delete previously stored copies.

For automated setup, set both `SHOPMON_ACCESS_KEY` and `SHOPMON_ACCESS_SECRET` before installing or updating FroshTools. `APP_URL` supplies the shop URL. With either credential missing, automatic setup leaves unconfigured shops unchanged; manual setup can generate credentials.

Existing integrations from FroshShopmon are adopted without rotating their credentials.
When uninstalling the old FroshShopmon plugin, keep its user data: its uninstall routine otherwise deletes the shared integration.
Removing the integration from FroshTools deletes the integration and ACL role for both plugins.

---

## Screenshots

### System Status

Live health checks (PHP, MySQL, queue, tasks, …) plus performance recommendations with documentation-oriented guidance.

![System Status](docs/images/system-status.webp)

### Security Center

Dependency advisories, runtime end-of-life checks, configuration risks, file integrity — and **Export SBOM** (CycloneDX 1.7 from `composer.lock`).

![Security Center](docs/images/security-center.webp)

### Security timeline

Open **Security → Timeline** to review administrator sign-ins, user and role changes,
integration and API-key changes, and password recovery activity. Extension lifecycle events
are captured when Shopware's core activity logging provides them.
Events are stored in `frosh_tools_security_activity`. Existing log entries are not imported.

Filter by actor, action, client IP, or UTC date range. JSON export includes every matching
event, across pages. Access requires the existing `frosh_tools_security:read` privilege.

Client IPs come from Symfony's main request and respect the shop's trusted-proxy configuration.
The timeline records allowed identifiers and changed field names, never passwords, recovery
tokens, or secret values. IP addresses and account identifiers are personal data; restrict
access and choose a retention period appropriate for your shop.

The daily `frosh_tools.security_activity.cleanup` scheduled task retains 90 days by default.
Keep scheduled-task and message-queue workers running. Override retention (1–3650 days) with
`security_activity.retention_days` in `config/packages/frosh_tools.php`, as shown under Configuration.

Uninstalling with **keep user data** preserves the timeline; removing user data drops its table.
Shopware's own logging remains available independently.

### Cache Manager

List cache pools, clear individual pools, compile the theme, and clear PHP OPcache.

![Cache Manager](docs/images/cache.webp)

### Statistics

OPcache hit rate/memory, cache backend metrics, and database server statistics.

![Statistics](docs/images/statistics.webp)

### Queue Manager

Transport overview (Doctrine, Redis, AMQP, …), message sizes, worker heartbeat, browse/retry/delete messages, purge or reset.

![Queue Manager](docs/images/queue.webp)

### Scheduled Tasks

Inspect all tasks, edit interval & next run, run a single task, register missing tasks.

![Scheduled Tasks](docs/images/scheduled-tasks.webp)

### State Machine Viewer

Interactive diagrams for order, payment, delivery, and other registered state machines.

![State Machine Viewer](docs/images/state-machines.webp)

### Log Viewer

Browse any file under `var/log/` from the Admin.

![Log Viewer](docs/images/log-viewer.webp)

### Feature Flags

List core and extension feature flags; toggle where supported.

![Feature Flags](docs/images/feature-flags.webp)

### Webhooks

Dedicated list/detail UI for Shopware webhooks (including inline search).

![Webhooks](docs/images/webhooks.webp)

---

## Features

### Administration — Tools module

| Area | Capabilities |
| --- | --- |
| **System Status** | Health checkers (PHP/FPM, MySQL, queue lag, scheduled tasks, composer audit summary, debug/prod mode, …) and a large set of **performance recommendations** (admin worker, mail-over-queue, increment storage, OPcache flags, ES, product-stream indexing, …). |
| **Data integrity** | Data that Shopware accepts but that breaks the storefront, checkout or administration, or makes the shop silently behave wrong. **Products:** canonical products of other products or on products without variants, missing or foreign main variants and covers, variants without options or with duplicate options, missing configurator settings, products hidden by a missing display group, gaps or overlaps in advanced prices, maximum below minimum order quantity, deleted delivery times, layouts of the wrong type, invalid main categories, dynamic product groups without filters that are still in use, descriptions too long for Elasticsearch on Shopware < 6.6.6.0. **Configuration:** invalid rules, flows and dynamic product groups, rule conditions and flow actions referencing deleted entities, rules with identical conditions, flow mail templates without complete default translation, payment methods and tax providers whose plugin or app is gone, tax rules for individual states that match no state, delivery times with unsupported units, currency roundings with interval zero and invalid currency factors, countries requiring a state without states, unavailable default countries, languages without translation code, inactive navigation categories, shop pages pointing to deleted layouts, link categories without target, media folders with a deleted configuration, product comparisons with a missing currency, promotion discounts for missing set groups, number ranges without type or for a sales channel, unassigned default payment/shipping methods and domain languages/currencies, active shipping methods without prices, duplicate delivery times, categories sorted after a non-sibling. **Customers:** shared email addresses (core uniqueness rules), missing or foreign default addresses, requested customer groups that no longer exist. Each check's **Info** dialog explains the problem and how to fix it, and lists the affected records (paginated) with links to their administration pages. Checkers from other plugins (tagged via `DataIntegrityCheckerInterface`) can provide such a list by also implementing `AffectedEntitiesProviderInterface` and declaring the affected entity in `getAffectedEntity()`; the matching `{entity}:read` privilege is required before the list is queried. Records of entities without a known administration page are listed by id. Results are cached for 5 minutes; **Refresh** runs the checks again. |
| **Security Center** | Severity overview; Packagist dependency advisories; PHP / MySQL / Symfony / Shopware EOL; environment risks; **core & extension file integrity**; **CycloneDX 1.7 SBOM export**. |
| **Cache** | Pool listing with clear actions, theme compile, OPcache clear. |
| **Statistics** | OPcache, Redis (cache, Messenger, increment storage), and database metrics for capacity troubleshooting. |
| **Queue** | Multi-transport support (Doctrine, Redis, AMQP, fallback); browse without consuming (or fetch+requeue); retry failed messages; purge transport; reset queue. |
| **Scheduled Tasks** | List, run, deactivate; edit interval & next execution; register tasks. |
| **State Machines** | Diagram viewer for any registered state machine. |
| **Log Viewer** | Read `var/log/*.log` in the browser. |
| **Feature Flags** | Inspect and toggle flags from core/plugins. |
| **Elasticsearch** | Status, indices, reindex, alias switch, unused/orphaned cleanup, console. Optional `show_all_indices`. |
| **Fastly** | Purge all / by URL and basic stats when Fastly is configured. |
| **Shopmon** | Optional integration setup for external Shopmon monitoring. |
| **Apps** | External reachability of APP_URL checked by the Cloudflare Worker, Shopware account login status, current Shop App ID with password-confirmed reveal/copy, installed app list, and password-confirmed reset of the Shop App ID with uninstall of all apps. |
| **Webhooks** | Separate Admin module to create, search, and manage webhooks. |

The Apps reachability check uses the public [Cloudflare Worker](workers/app-url-reachability/README.md) at `https://app-url-check.fos.gg`. The Worker calls the FroshTools probe on APP_URL and verifies a fresh challenge response.

### Status badge in the Admin sidebar

On Shopware 6.6 / 6.7.13 the existing `sw-version` layout and health status dot are preserved. On Shopware 6.7.15 / trunk, warning or critical health replaces the sidebar **Administration** title with a badge that links to Tools, with the Shopware version beside it. The badge stays inside the header `mt-text` so the 40px row is not stretched. When healthy, the Administration title remains visible with a green status dot that links to Tools.

### MCP tools

On Shopware **6.7.17** or newer, FroshTools adds the read-only toolset `frosh-tools` to Shopware's MCP server (`/api/_mcp`), so an AI agent can diagnose a shop. Older versions skip the tools.

| Tool | Purpose | Privileges |
| --- | --- | --- |
| `frosh-tools-health` | Health checks and performance recommendations that need attention | `frosh_tools:read` |
| `frosh-tools-data-integrity` | Run the data integrity checks, or list the records a check found | `frosh_tools:read`, `{entity}:read` for the records |
| `frosh-tools-log-files` | List the files in `var/log` | `frosh_tools_logs:read` |
| `frosh-tools-log-search` | Read log entries by minimum level, time range and text | `frosh_tools_logs:read` |
| `frosh-tools-queue-status` | Size, oldest message and last worker activity per transport | `frosh_tools_queue:read` |
| `frosh-tools-queue-messages` | Why messages failed, without their content | `frosh_tools_queue:read` |
| `frosh-tools-scheduled-tasks` | Last and next run, failed and overdue tasks | `frosh_tools_scheduled_task:read`, `scheduled_task:read` |

Grant the privileges through the role of the integration or user, and allow the tools in its MCP allowlist. Connect with `/api/_mcp?toolsets=frosh-tools` to offer the tools from the start. Log entries and error messages can contain personal data, and the agent's provider receives them.

State machines are not part of the toolset, because Shopware already provides them as the MCP resource `shopware://state-machines`.

### Console commands

| Command | Purpose |
| --- | --- |
| `frosh:dev:robots-txt` | Block crawlers on test shops (`-r` to revert) |
| `frosh:composer-plugin:update` | Update Composer-managed plugins |
| `frosh:monitor <sales-channel-id>` | Email alert when queues/tasks exceed grace times |
| `frosh:es:delete-unused-indices` | Delete unused Elasticsearch indices |
| `frosh:extension:checksum:check [name]` | Verify extension file integrity |
| `frosh:extension:checksum:create [name]` | Create extension checksum manifests |
| `frosh:redis-namespace:list` | List Redis namespaces *(experimental)* |
| `frosh:redis-namespace:cleanup` | Clean Redis namespaces (`--dry-run` supported) *(experimental)* |
| `frosh:redis-tag:cleanup` | Clean Redis tags |
| `frosh:twig:warmup` | Warm Twig template cache |
| `frosh-tools:health-check-json` | Print merged health-check results as JSON (CI / monitoring) |
| `frosh-tools:data-integrity-check-json` | Print data integrity check results as JSON |

---

## Requirements

- Shopware **6.6** or **6.7**
- PHP version required by your Shopware minor
- Admin ACL privileges under **Settings → Users & permissions** (Viewer / Editor per area):
  - **Frosh Tools** — system status, statistics, feature flags, state machines. Editor grants every Tools write privilege (and pulls in the other viewers).
  - **Cache / Queue / Scheduled tasks / Search indices / Security / Fastly / Shopmon / Apps** — Viewer to open the tab, Editor for mutations (clear cache, retry/purge, run tasks, reindex, restore files, purge CDN, setup integration, reset Shop App ID).
  - **Logs** — Viewer only (production log contents).
  - Webhook privileges remain a separate CRUD row.

  Existing roles that only had `frosh_tools:read` keep the overview tabs; re-open the role and tick the area viewers/editors they should keep. Super-admin is unchanged.

---

## Installation

### Composer (recommended)

```bash
composer require frosh/tools
bin/console plugin:refresh
bin/console plugin:install --activate FroshTools
bin/console cache:clear
```

### Shopware Store package

```bash
composer require store.shopware.com/froshtools
bin/console plugin:refresh
bin/console plugin:install --activate FroshTools
bin/console cache:clear
```

> Store installs need a valid `packages.shopware.com` Composer auth token.

### From Git (development)

```bash
git clone https://github.com/FriendsOfShopware/FroshTools.git custom/plugins/FroshTools
shopware-cli extension prepare custom/plugins/FroshTools
shopware-cli extension build custom/plugins/FroshTools
bin/console plugin:refresh
bin/console plugin:install --activate FroshTools
bin/console cache:clear
```

After activation, open **Settings → Plugins → Tools** (or search for “Tools” in the Admin).

---

## Configuration

Shop configuration for this plugin belongs in `config/packages/frosh_tools.php`. During an administration update, Shopware deactivates the plugins and reboots the kernel without them. Symfony still loads every file under `config/packages`. The PHP file below loads this extension only when it is registered. A `frosh_tools.yaml` file cannot do that and aborts the update with `There is no extension able to load the configuration for "frosh_tools"`.

A check can stay visible as info through `acknowledged_checks`. The current value and the recommendation do not change. The status becomes info and no longer counts as an error or a warning. The reason is required and is shown as a tooltip. The file is the record of who confirmed the check and why. `disabled_checks` still hides the row, and an id listed in both is hidden.

The Composer audit also reads `config.audit` from the root `composer.json`, so advisories and abandoned packages accepted for `composer audit` (for example in CI) are treated as acknowledged in the Security Center and in the `composer-audit` endpoint as well. `ignore`, `ignore-severity` and `ignore-abandoned` accept the list form or the id => reason map form; the reason is shown in the UI, and the API adds `acknowledgement` and `acknowledgementSource` (`composer.json` or `acknowledged_checks`). A matching entry in `acknowledged_checks` takes precedence.

Entries listed in `disabled_checks` (including the per-advisory `composer-audit-…` ids) stay in the `composer-audit` response but are marked `"disabled": true` and are excluded from `vulnerable`, matching the Security Center where they are hidden. The Dependencies tab and the health check treat them as accepted.

```php
<?php declare(strict_types=1);

use Symfony\Component\DependencyInjection\ContainerBuilder;

/** @var ContainerBuilder $container */
if (!$container->hasExtension('frosh_tools')) {
    return;
}

$container->loadFromExtension('frosh_tools', [
    // Skip specific checkers by id, or keep one visible as info with a required reason.
    // disabled_checks hides the row. acknowledged_checks leaves the computed value and
    // recommendation in place, sets the status to info, and shows the reason as a tooltip.
    // An id listed in both is hidden.
    'checker' => [
        'disabled_checks' => [],
        'acknowledged_checks' => [
            'php-version' => 'Ubuntu 24.04 revision 8.3.6-0ubuntu0.24.04.13 contains the PHP 8.3.36 security fixes',
        ],
    ],

    // Paths that File Checker should not offer to restore
    'file_checker' => [
        'exclude_files' => [
            'vendor/shopware/core/FirstFile.php',
            'vendor/shopware/core/SecondFile.php',
        ],
    ],

    // Elasticsearch manager: list every index instead of only Shopware prefixes
    'elasticsearch' => [
        'show_all_indices' => false,
    ],

    // Administration "forgot password" flow (backport of shopware.api.user_recovery.enabled).
    // It is generally recommended to disable it and reset passwords via
    // "bin/console user:change-password" when needed. Also useful when passwords
    // are managed externally, e.g. via SSO.
    'user_recovery' => [
        'enabled' => true,
    ],

    // Days to keep security timeline rows. Allowed range is 1–3650.
    'security_activity' => [
        'retention_days' => 90,
    ],
]);
```

Plugin system config (Admin → Extensions → Frosh Tools):

- **Monitor mail address** — recipient for `frosh:monitor`
- **Default queue grace time** (minutes) — when a pending message is considered stuck
- **Exclude failed queues** — ignore transports whose name contains `failed` (default on)
- **Queues to monitor** — optional allowlist, e.g. `async, low_priority`
- **Per-queue grace times** — optional overrides, e.g. `async:15, low_priority:60`
- **Task grace time** (minutes) — when a scheduled task is considered stuck

JSON Schema for IDE validation: [`frosh-tools-schema.json`](frosh-tools-schema.json).

---

## Monitoring & CI hooks

```bash
# Human-oriented mail alert (cron)
bin/console frosh:monitor <sales-channel-id>

# Machine-readable health snapshot
bin/console frosh-tools:health-check-json

# Machine-readable data integrity snapshot
bin/console frosh-tools:data-integrity-check-json
```

Wire the JSON command into uptime checks, deploy gates, or external monitors. The Security Center **Export SBOM** action produces a CycloneDX 1.7 document suitable for dependency scanners.

---

## Development

```bash
# Format / static checks via shopware-cli (Docker)
composer format
composer check

# PHPUnit (from a Shopware project that requires this plugin)
composer phpunit

# Administration unit tests (Shopware 6.6, 6.7, and trunk)
# Requires the Administration source + its node_modules; see
# https://github.com/FriendsOfShopware/vitest-shopware-admin-bridge
cd src/Resources/app/administration
npm ci
npm run test:unit:doctor
npm run test:unit
```

Admin sources live under `src/Resources/app/administration`. Rebuild with:

```bash
shopware-cli extension build custom/plugins/FroshTools
# or, from the Shopware root:
bin/build-administration.sh
```

---

## Links

- [GitHub Issues](https://github.com/FriendsOfShopware/FroshTools/issues) — bugs & feature requests  
- [FriendsOfShopware](https://friendsofshopware.com)  
- [Shopware Store listing](https://store.shopware.com/) (search “Frosh Tools”)  
- Maintainer: [Soner Sayakci (@shyim)](https://github.com/shyim)

---

## License

[MIT](LICENSE.md)
