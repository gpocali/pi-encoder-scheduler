# External Data Sources Developer Guide

`pi-encoder-scheduler` includes an extensible **External Data Source Manager** that turns any remote schedule feed (sports calendars, station APIs, ICS/JSON feeds, etc.) into a self-contained plugin with:

- **Auto-discovery** in the Admin UI (`root/admin/external_sources.php`) and CLI (`root/run_external_sources.php`).
- **Declarative UI controls** generated automatically from your plugin's `getSettingsSchema()` (priority, output tags, associated assets, durations, toggles, numbers, dropdowns, and text options).
- **Per-source enable/disable and sync intervals** (15 minutes up to 30 days) executed by a single 15-minute cron dispatcher (`etc/periodic/15min/external-sources-sync`)—no cron or `install.sh` edits needed when adding a new source.
- **Unified, transaction-safe sync engine** (`ExternalSourceSyncEngine`) handling tag validation, bundled graphic import/repair, SHA-256 change detection, event creation/update, pre-existing untracked event adoption, safe future-only deletion, concurrency locking, and run history tracking.

---

## Architecture Overview

| Component | Path | Responsibility |
| --- | --- | --- |
| Plugin Interface | `root/includes/external_sources/ExternalSourceInterface.php` | Defines `getMetadata()`, `getSettingsSchema()`, `fetchNormalizedSchedule()` |
| Base Class | `root/includes/external_sources/AbstractExternalSource.php` | Schema-driven validation/normalization, `httpGet()`, `nowUtc()`, `truncateEventName()` |
| Sync Engine | `root/includes/external_sources/ExternalSourceSyncEngine.php` | Upserts, adoption, deletions, asset resolution/import, SHA-256 diffing |
| Registry | `root/includes/external_sources/ExternalSourceRegistry.php` | Auto-discovers `root/includes/sources/*Source.php` |
| Manager | `root/includes/external_sources/ExternalSourceManager.php` | DB state (`external_sources`), locking, run history (`external_source_runs`), due-run scheduling |
| Dispatcher | `root/run_external_sources.php` | Unified CLI & cron entrypoint (`--scheduled`, `--source=KEY`, `--all`, `--list`) |
| Admin UI & API | `root/admin/external_sources.php`, `root/admin/api_external_sources.php` | Web controls, manual run/dry-run, asset picker, run history, synced events |

---

## Step-by-Step: Adding a New External Source

1. **Create a class file** named `root/includes/sources/<YourName>Source.php` (the filename **must** end with `Source.php`).
2. **Extend `AbstractExternalSource`** (which implements `ExternalSourceInterface`).
3. **Define `getMetadata()`** with a unique `id` slug matching `/^[a-z0-9_-]{1,64}$/`.
4. **Define `getSettingsSchema()`** to expose configurable options in the Admin UI.
5. **Implement `fetchNormalizedSchedule(array $settings, array $context = [])`** to fetch your external feed and return the normalized schedule structure.
6. **Test it** via CLI (`php root/run_external_sources.php --list` and `--source=<your_id> --dry-run`) and with an automated PHP test using `TestDbHelper`.

Once the file is placed in `root/includes/sources/`, it is automatically picked up by the Admin UI, database migration, and cron dispatcher.

---

## Plugin Syntax Reference

### 1. `getMetadata(): array`

```php
public function getMetadata(): array
{
    return [
        'id' => 'my_league',                  // Unique slug stored in external_event_sync.source & external_sources.source_key
        'name' => 'My League Broadcasts',     // Card heading in Admin UI
        'description' => 'Syncs broadcasts.', // Short summary shown under title
        'category' => 'Sports Broadcasts',    // Pill badge on card
        'icon' => 'bi-calendar-event',        // Bootstrap Icons class name
        'default_enabled' => true,            // Initial enabled state on first discovery
        'default_interval_minutes' => 1440,   // Initial cadence in minutes (min 15, max 43200)
        'version' => '1.0.0',
    ];
}
```

> **Note:** Keep `id` stable once deployed; it links `external_sources`, `external_source_runs`, and `external_event_sync.source`.

---

### 2. `getSettingsSchema(): array`

Return an ordered list of field definitions. `AbstractExternalSource::validateAndNormalizeSettings()` validates incoming UI/API/CLI values against this schema before passing `$settings` to `fetchNormalizedSchedule()`.

#### Supported Field Types

| `type` | Stored PHP Value | Extra Keys | UI Control Rendered |
| --- | --- | --- | --- |
| `priority` | `int` (`0..3`) | `default` | Priority dropdown (`0` Normal, `1` Low, `2` Medium, `3` High) |
| `tags` | `string[]` | `default`, `required` | Multi-select pill toggles populated from `tags` table |
| `tag_single` | `string` | `default` | Single tag dropdown populated from `tags` table |
| `asset` | `?int` (`null` = auto) | `default`, `auto_label` | Asset picker button with thumbnail preview + "Use Default" reset |
| `asset_map` | `array<key, ['duration_minutes'=>int, 'asset_id'=>?int]>` | `items`, `min_duration`, `max_duration` | Scrollable per-category table of duration inputs and asset pickers |
| `number` | `int` | `default`, `min`, `max`, `step`, `unit` | Numeric input clamped to `[min, max]` |
| `boolean` | `bool` | `default` | Native `<input type="checkbox" switch>` toggle |
| `select` | `string` | `default`, `options` (`val => label`) | Single-select dropdown |
| `multiselect` | `string[]` | `default`, `options` (`val => label`), `required` | Checkbox chips |
| `text` | `string` | `default`, `placeholder`, `required` | Text input |

Common keys supported on all fields:
- `key` (`string`, required): Key used in `$settings[$key]`.
- `type` (`string`, required): One of the types above.
- `label` (`string`, required): Visible label.
- `group` (`string`, optional): Fieldset legend grouping in the Configure panel (e.g. `'Event Integration'`, `'Associated Assets'`, `'Feed Options'`).
- `description` (`string`, optional): Helper text linked via `aria-describedby`.
- `default` (`mixed`): Default value.

For `asset_map`, `items` is keyed by category/sport slug:

```php
'items' => [
    'basketball' => [
        'label' => 'Basketball',
        'default_duration' => 120,
        'default_graphic_filename' => 'basketball.png',
    ],
]
```

---

### 3. `fetchNormalizedSchedule(array $settings, array $context = []): array`

**Important:** Never open a database transaction or mutate database tables inside `fetchNormalizedSchedule()`. Perform only remote/fixture fetching and pure parsing; return the normalized structure below so `ExternalSourceSyncEngine` can execute all DB writes atomically after network requests succeed.

Use the inherited helpers:
- `$this->httpGet($url, $context, $headers, $userAgent, $timeout)` — automatically uses `$context['http_fetcher']` during tests/fixtures and falls back to cURL / stream HTTP in production.
- `$this->nowUtc($context)` — returns `DateTimeImmutable` in UTC, honoring `$context['clock']` during tests.
- `$this->truncateEventName($name)` — collapses whitespace and caps length at 255 characters.

#### Return Payload Structure

```php
return [
    'events' => [
        [
            'external_id' => 'game-12345',          // Required, unique within this source
            'event_name' => 'Team A @ Team B',      // Required
            'start_time' => '2026-12-15 23:45:00',  // Required, UTC 'Y-m-d H:i:s'
            'end_time' => '2026-12-16 02:15:00',    // Required, UTC 'Y-m-d H:i:s'
            'start_local' => '2026-12-15 18:45:00', // Optional, used for CLI/UI diff logs
            'end_local' => '2026-12-15 21:15:00',   // Optional, used for CLI/UI diff logs
            'tag_names' => ['WRHU', 'SPEV'],        // Required, array of output tag names
            'priority' => 2,                        // Required, 0..3
            'category_key' => 'basketball',         // Stored in external_event_sync.sport_key
            'asset' => [                            // See Asset Specification below
                'asset_id' => $settings['asset_id'],
                'asset_name' => 'Default-Graphic.jpg',
            ],
            'adopt' => [                            // Optional, see Adoption Strategies below
                'mode' => 'exact',
            ],
        ],
    ],
    'cancelled_ids' => [
        'game-99999' => true, // Tracked future events with these IDs are deleted
    ],
    'cancelled_matchups' => [],                // Optional untracked cancellation descriptors
    'window_start_utc' => '2026-12-01 05:00:00', // Nullable UTC lower bound for window deletion
    'window_end_utc' => '2027-01-01 05:00:00',   // Nullable UTC upper bound for window deletion
    'deletion_scope_matcher' => null,          // Optional fn(string $extId, array $trackedRow): bool
    'feed_total_count' => 42,                  // Raw feed item count for summary metrics
    'required_tags' => ['WRHU', 'SPEV'],       // Tags resolved upfront before DB writes
    'pre_import_bundled_assets' => [],         // Optional bundled PNGs to ensure even if 0 events match
    'default_asset' => null,                   // Optional asset spec to resolve even if 0 events match
];
```

#### Asset Specification (`asset` and `default_asset`)

`ExternalSourceSyncEngine::resolveAssetSpec()` resolves assets in the following priority order:

1. **Explicit DB Asset ID** (`'asset_id' => (int) $id` when `> 0`): Uses that exact row from `assets` and ensures `asset_tags` links exist.
2. **Asset Name Lookup** (`'asset_name' => 'MyGraphic.jpg'`): Case-insensitively matches `assets.filename_original`, `assets.display_name`, or `assets.filename_disk`. Throws if not uploaded.
3. **Bundled PNG Auto-Import & Repair** (`'bundled_path' => __DIR__ . '/../../assets/.../graphic.png'`, optional `'fallback_bundled_path'`, optional `'display_name'`): Validates PNG header, deduplicates by `md5_hash`, copies into `/uploads/`, repairs corrupted system-imported assets in place, and links `asset_tags`.

#### Untracked Event Adoption (`adopt`)

- `'mode' => 'exact'`: Adopts an existing untracked event if `event_name`, `start_time`, and primary tag match exactly.
- `'mode' => 'matchup'`: Searches untracked events within ±18 hours on the target tags, filters by same local date or ±6 hours of `game_start_utc` and `'matcher' => fn(string $candidateName): bool`, adopts the best match, and merges strict-subset single-tag duplicates within 1 hour.

#### Deletion Scoping

Future tracked events (`start_time > nowUtc`) that are omitted from `events` are deleted **only** if at least one of the following is true:
1. `!empty($cancelledIds[$extId])`
2. `$deletionScopeMatcher($extId, $trackedRow)` returns `true` (e.g., matching the fetched season code)
3. `$existing['start_time']` falls within `[window_start_utc, window_end_utc)`

Past and currently airing events (`start_time <= nowUtc`) are **never** deleted.

---

## Starter Template (`root/includes/sources/SampleFeedSource.php`)

```php
<?php

require_once __DIR__ . '/../external_sources/AbstractExternalSource.php';

class SampleFeedSource extends AbstractExternalSource
{
    public function getMetadata(): array
    {
        return [
            'id' => 'sample_feed',
            'name' => 'Sample Broadcast Feed',
            'description' => 'Example external schedule integration.',
            'category' => 'Custom Feeds',
            'icon' => 'bi-rss',
            'default_enabled' => false,
            'default_interval_minutes' => 360,
            'version' => '1.0.0',
        ];
    }

    public function getSettingsSchema(): array
    {
        return [
            [
                'key' => 'endpoint_url',
                'type' => 'text',
                'label' => 'Schedule JSON URL',
                'group' => 'Feed Options',
                'default' => 'https://example.com/schedule.json',
                'required' => true,
            ],
            [
                'key' => 'priority',
                'type' => 'priority',
                'label' => 'Event Priority',
                'group' => 'Event Integration',
                'default' => 1,
            ],
            [
                'key' => 'tags',
                'type' => 'tags',
                'label' => 'Output Tags',
                'group' => 'Event Integration',
                'default' => ['WRHU'],
                'required' => true,
            ],
            [
                'key' => 'duration_minutes',
                'type' => 'number',
                'label' => 'Default Duration',
                'group' => 'Event Integration',
                'default' => 120,
                'min' => 15,
                'max' => 480,
                'step' => 15,
                'unit' => 'minutes',
            ],
            [
                'key' => 'asset_id',
                'type' => 'asset',
                'label' => 'Associated Asset',
                'group' => 'Associated Assets',
                'default' => null,
                'auto_label' => 'Match SampleGraphic.png by filename',
            ],
        ];
    }

    public function fetchNormalizedSchedule(array $settings, array $context = []): array
    {
        $raw = $this->httpGet((string) $settings['endpoint_url'], $context);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new RuntimeException('Invalid JSON returned by sample feed.');
        }

        $tzUtc = new DateTimeZone('UTC');
        $tzLocal = new DateTimeZone('America/New_York');
        $events = [];
        $cancelledIds = [];

        foreach ($data as $row) {
            $extId = trim((string) ($row['id'] ?? ''));
            if ($extId === '') {
                continue;
            }
            if (!empty($row['cancelled'])) {
                $cancelledIds[$extId] = true;
                continue;
            }

            $startUtc = (new DateTimeImmutable((string) $row['start_utc'], $tzUtc))->setTimezone($tzUtc);
            $endUtc = $startUtc->modify('+' . (int) $settings['duration_minutes'] . ' minutes');

            $events[] = [
                'external_id' => $extId,
                'event_name' => $this->truncateEventName((string) $row['title']),
                'start_time' => $startUtc->format('Y-m-d H:i:s'),
                'end_time' => $endUtc->format('Y-m-d H:i:s'),
                'start_local' => $startUtc->setTimezone($tzLocal)->format('Y-m-d H:i:s'),
                'end_local' => $endUtc->setTimezone($tzLocal)->format('Y-m-d H:i:s'),
                'tag_names' => $settings['tags'],
                'priority' => (int) $settings['priority'],
                'category_key' => 'sample_feed',
                'asset' => !empty($settings['asset_id'])
                    ? ['asset_id' => (int) $settings['asset_id']]
                    : ['asset_name' => 'SampleGraphic.png'],
                'adopt' => ['mode' => 'exact'],
            ];
        }

        return [
            'events' => $events,
            'cancelled_ids' => $cancelledIds,
            'window_start_utc' => null,
            'window_end_utc' => null,
            'feed_total_count' => count($data),
            'required_tags' => $settings['tags'],
        ];
    }
}
```

---

## Testing & Production Compatibility Checklist

- **Alpine PHP 8.4 Extensions**: Only `pdo`, `pdo_mysql`, `mbstring`, `json`, `session`, `gd`, `cli`, `curl`, and `openssl` are installed in production. **Do not use `ctype_*` functions** (use `preg_match()` instead), and guard optional extensions with `function_exists()`.
- **PDO Prepared Statements**: Production uses `PDO::ATTR_EMULATE_PREPARES => false`. Always use positional `?` placeholders (never reuse a `:named` parameter twice) and bind integer `LIMIT` values explicitly with `PDO::PARAM_INT`.
- **Unit & Integration Tests**: Use `TestDbHelper::createIsolatedSchedulerDb(true)` (MariaDB `pdo_mysql`) and inject mock `$http_fetcher` and `$clock` callables via `$manager->runSource($id, ['http_fetcher' => ..., 'clock' => ...])`. See `root/test_external_source_manager.php` for examples.

---

## CLI & Cron Reference

```bash
# List all discovered external sources and their schedule state
php root/run_external_sources.php --list

# Run only enabled sources whose next_run_at is due (invoked every 15 min by cron)
php root/run_external_sources.php --scheduled

# Preview a specific source without writing to the database
php root/run_external_sources.php --source=gohofstra --dry-run

# Force re-sync all enabled sources immediately
php root/run_external_sources.php --all --force
```
