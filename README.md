# pi-encoder-scheduler

A PHP/MySQL-based graphic scheduler for radio station automation. Designed for WRHU Radio at Hofstra University, this system manages the scheduling and playback of graphics/encoder assets across multiple output channels (tags).

## Features

### Core Scheduling
- **Event Management**: Create, edit, and delete scheduled events with start/end times and optional public descriptions
- **Asset Association**: Link graphics files to events for playback
- **Tag-based Routing**: Events are routed to specific output channels (tags)
- **Priority System**: Higher priority events preempt lower priority ones
- **Schedule Conflict Resolution**: Automatic handling of overlapping events based on priority
- **Public Read-Only Schedule**: Unauthenticated Day, Week, and Month schedule views served as the default landing page at `/` (as well as `/schedule` and `/schedule.php`) with channel filtering, read-only event details (including optional descriptions), and an Admin Login link to `/login.php`

### User Management
- **Role-based Access Control**:
  - `admin` - Full access to all features
  - `user` - Can create/edit events for all tags
  - `tag_editor` - Restricted to specific assigned tags
- **User CRUD**: Create, edit, delete users with role assignment
- **2FA Support**: TOTP-based two-factor authentication
- **Password Management**: Admin can reset user passwords

### Tag Management
- **CRUD Operations**: Create, update, and delete output tags
- **Storage Limits**: Configure per-tag storage limits
- **Default Assets**: Set fallback graphics for each tag when no event is active

### Import/Export (New)
- **Event Export**: Export events as JSON by date range, tag filter, or as a full backup
- **Bulk Import**: Import events from JSON with upsert logic
  - Events with existing ID > 0 are updated
  - Events with null/missing/0 ID (or non-existent ID) generate a new ID and are added
- **Tag Preservation**: Tag associations maintained during import and export

### Asset Management
- **Upload**: Upload graphic files with tag association
- **Preview**: View assets before assignment
- **File Storage**: Files stored with unique names and MD5 hashing

## Architecture

### Technology Stack
- **Backend**: PHP 8.x
- **Database**: MySQL/MariaDB with PDO
- **Web Server**: Nginx
- **Authentication**: Session-based with optional TOTP 2FA

### Database Schema
```
users           - User accounts with roles and 2FA secrets
tags            - Output channel definitions
assets          - Uploaded graphic files metadata
events          - One-off scheduled events
event_tags      - Many-to-many: events ↔ tags
asset_tags      - Many-to-many: assets ↔ tags
user_tags       - Many-to-many: users ↔ tags (for tag_editor role)
default_assets  - Fallback asset per tag
```

### Key Components
- `ScheduleLogic.php` - Priority-based schedule conflict resolution
- `EventRepository.php` (Event-Refactor) - Repository pattern for event data access
- `api_import_export.php` - REST API for event import/export
- `poller.php` - Background process for schedule enforcement

## Installation

### Requirements
- PHP 8.x with PDO MySQL extension
- MySQL/MariaDB database
- Nginx web server
- SSL/TLS certificate (recommended)

### Setup
1. Clone the repository
2.Configure database connection in `/etc/scheduler/db_info.conf`:
   ```conf
   username=your_db_user
   password=your_db_password
   ```
3. Run the database initialization:
   ```bash
   mysql -u root -p < initialize.sql
   ```
4. Run migration if needed:
   ```bash
   php root/admin/migrate_db.php
   ```
5. Create admin user:
   ```bash
   php root/create_admin.php
   ```
6. Configure Nginx using `nginx_default.conf`

## Event-Refactor Branch Analysis

The `Event-Refactor` branch contains experimental features that were being developed but never merged to main. Below is an analysis of the intent and value of each feature.

### ✅ Recommended for Integration

#### 1. Recurring Events System
**Commit**: `2add4b2` - Event Refactor

**Intent**: Add support for recurring events (daily/weekly) with exception handling.

**Value**: HIGH - This is a fundamental feature gap. Radio stations need recurring shows.

**Implementation**:
- New tables: `recurring_events`, `recurring_event_tags`
- `EventRepository.php` with expansion logic
- Exception handling for individual event overrides
- Series-based editing (update all instances)

**Concerns**:
- Schema changes via `migrate_db.php` rather than `initialize.sql`
- Complex timezone handling (local time for recurrence, UTC for storage)
- May need simplification - the expansion logic iterates day-by-day

---

#### 2. EventRepository Pattern
**Commit**: `2add4b2` - Event Refactor

**Intent**: Introduce repository pattern for data access abstraction.

**Value**: MEDIUM - Better code organization, but adds complexity.

**Implementation**:
- Centralized data access in `includes/EventRepository.php`
- Methods: `getEvents()`, `getCurrentEvent()`, `getRecurringSeries()`, `getFutureEvents()`

**Concerns**:
- Tightly coupled to specific schema
- May be over-engineering for a single-application use case

---

#### 3. Combined Create/Edit Event Pages
**Commit**: `6931ccb` - Combined Create and Edit Event pages

**Intent**: Consolidate event creation and editing into a single page.

**Value**: MEDIUM - Reduces code duplication, simpler maintenance.

**Concerns**:
- May have introduced complexity in the unified form logic
- Should verify the combined page handles both create and edit cleanly

---

#### 4. Chart.js for Statistics
**Commit**: `cb23f27` - Changed graphs to chart.js

**Intent**: Modernize statistics visualization.

**Value**: LOW-MEDIUM - Visual improvement only.

**Concerns**:
- Adds external dependency (CDN)
- Verify the chart implementation works correctly

---

#### 5. Superadmin Role
**Commit**: `10b4f46` - Added superadmin role to prevent account lockout

**Intent**: Add a higher-privilege role that cannot be locked out.

**Value**: LOW - Security through obscurity; admin should be able to manage all users.

**Concerns**:
- Adds role complexity without clear benefit
- The "prevent account lockout" rationale suggests a UX issue rather than needing a new role

---

### ⚠️ Needs Review Before Integration

#### 6. Gap Filler for Unscheduled Time
**Commit**: `5d31280` - Added gap filler for unscheduled time

**Intent**: Handle gaps in schedule when no event is active.

**Concerns**:
- Need to understand what "gap filler" actually does
- May conflict with default asset functionality

---

#### 7. Cleanup Events Script
**Commit**: `a8f1491` - Create cleanup_events.php

**Intent**: Maintenance utility for cleaning up old/expired events.

**Value**: MEDIUM - Useful utility if it works correctly.

**Concerns**:
- Need to review what cleanup operations it performs
- Should be run via cron, needs documentation

---

### ❌ Low Value / Potential Issues

#### 8. Priority Color Coding (Reverted then Re-added)
**Commits**: Multiple revisions

**Concerns**:
- Went through multiple iterations with reverts
- Suggests the implementation was problematic
- CSS-based priority indication may be simpler

---

## Current State vs Event-Refactor

| Feature | Main | Event-Refactor | Notes |
|---------|------|----------------|-------|
| One-off Events | ✅ | ✅ | Main has working implementation |
| Recurring Events | ❌ | ✅ | Event-Refactor has full implementation |
| Event Repository | ❌ | ✅ | Abstraction layer |
| Import/Export | ✅ (new) | ❓ | Need to check if Event-Refactor has this |
| Bulk JSON Import | ✅ (new) | ❓ | Need to check |
| Multi-tag Events | ✅ | ✅ | Both support via event_tags |
| Tag Editor Role | ✅ | ✅ | Both have user_tags |
| 2FA | ✅ | ✅ | Both have TOTP |
| Chart.js Stats | ❌ | ✅ | Event-Refactor has it |
| Superadmin | ❌ | ✅ | Event-Refactor has it |

## Usage

### Public Schedule (Read-Only)
- Visit `/` (or `/schedule` / `/schedule.php`) without logging in to browse **Day**, **Week**, and **Month** views, filter by output channel (`tag_id`) or date, see what is currently live, and inspect read-only show details. Use the **Admin Login** button (`/login.php`) to sign in to the Admin Dashboard (`/index.php`).

### Creating an Event
1. Log in as admin or user
2. Navigate to "Create Event"
3. Enter event name, optional description (shown on the public schedule), and select start/end times
4. Choose asset and tags
5. Set priority (`0` = Normal/Default, `1` = Low, `2` = Medium, `3` = High; higher = takes precedence)
6. Submit

### Importing Events
1. Navigate to "Import / Export" (admin only)
2. Export: Select date range and optional tag, or select Full Backup; click Export to view and download JSON
3. Import: Paste JSON or upload a `.json` file, click Import
4. Review results for created/updated counts and errors

### JSON Import Format
```json
[
  {
    "event_name": "Morning Show",
    "description": "Live morning music and campus news.",
    "start_time": "2025-06-01 09:00:00",
    "end_time": "2025-06-01 10:00:00",
    "asset_id": 5,
    "tag_ids": [1, 2],
    "priority": 2
  },
  {
    "id": 12,
    "event_name": "Updated Show",
    "description": null,
    "start_time": "2025-06-01 09:00:00",
    "end_time": "2025-06-01 10:00:00",
    "asset_id": 5,
    "tag_ids": [1],
    "priority": 3
  }
]
```

### External Data Source Manager
- **Admin UI (`root/admin/external_sources.php`)**: Manage all schedule integrations (Hofstra Sports, NY Islanders, Long Island Nets, and future plugins) from one place:
  - Toggle sources **enabled/disabled** and configure custom **sync intervals** (15 minutes to 30 days)
  - Customize **priority**, **output tags**, **pregame buffer**, **durations**, **associated assets**, and source-specific feed options
  - Trigger **Run Now**, **Dry Run**, **Force Update**, **Run All Enabled**, and inspect **Run History** and **Upcoming Synced Events**
- **Unified 15-Minute Dispatcher**: `install.sh` installs `etc/periodic/15min/external-sources-sync`, which runs `php root/run_external_sources.php --scheduled` every 15 minutes and executes any enabled source whose interval has elapsed (logging to `/var/log/external-sources-sync.log`).
- **Extensible Plugin Contract**: Drop new `*Source.php` plugins into `root/includes/sources/` to auto-register them in the UI, API, and cron dispatcher. See [docs/EXTERNAL_SOURCES.md](docs/EXTERNAL_SOURCES.md) for the full developer guide and starter template.

### Hofstra Sports Broadcast Sync (`gohofstra`)
`root/includes/sources/HofstraSportsSource.php` (CLI wrapper: `root/sync_hofstra_sports.php`) queries the GoHofstra composite schedule (`https://gohofstra.com/services/responsive-calendar.ashx`) for games carrying `WRHU (88.7 FM)` / `WRHU (88.7FM)` (mapped to tag `WRHU`) or `WRHU (HAWC)` (mapped to tag `HAWC`), and creates/updates/deletes **Medium priority (`2`)** events by default with sport-specific durations and 1920×1080 graphics from `root/assets/hofstra_sports/` (all configurable per sport in the External Sources UI).

- **Manual Run / Dry Run:**
  ```bash
  php root/run_external_sources.php --source=gohofstra --dry-run
  php root/sync_hofstra_sports.php
  ```
- **Sport Durations & Graphics:**
  Default values are defined in `root/includes/hofstra_sports_config.php` and can be overridden per sport in **External Sources -> Configure**. Graphics are auto-imported into `/uploads/` and `assets` with MD5 deduplication. To regenerate the 1920×1080 PNG graphics, run `python tools/generate_sports_graphics.py`.

### NY Islanders Broadcast Sync (`nhl_nyi`)
`root/includes/sources/IslandersSource.php` (CLI wrapper: `root/sync_islanders.php`) queries the NHL club schedule API (`https://api-web.nhle.com/v1/club-schedule-season/NYI/now`) for preseason, regular season, and playoff games, and creates/updates/deletes **High priority (`3`)** multi-tag events assigned to `WRHU` and `SPEV` by default.

- **Timing & Asset:** Defaults to **15 minutes before** scheduled puck drop, **3.5 hours (210 minutes)** duration, full team names in `[Visiting Team] @ [Home Team]` format, and `Islanders-Powered-By-WRHU.jpg` (all customizable in **External Sources -> Configure**).
- **Adopting Existing Entries:** Pre-existing season entries (such as `Islanders@CAR` or `NYR@Islanders` on `WRHU`/`SPEV`) are automatically matched, renamed, updated, and tracked in `external_event_sync`.
- **Manual Run / Dry Run:**
  ```bash
  php root/run_external_sources.php --source=nhl_nyi --dry-run
  php root/sync_islanders.php
  ```

### Long Island Nets Broadcast Sync (`gleague_lin`)
`root/includes/sources/LongIslandNetsSource.php` (CLI wrapper: `root/sync_long_island_nets.php`) queries the NBA G League schedule API (`https://stats.gleague.nba.com/stats/scheduleleaguev2?LeagueID=20&Season=...`) for Long Island Nets home games at Nassau Veterans Memorial Coliseum, and creates/updates/deletes **Low priority (`1`)** multi-tag events assigned to `WRHU` and `HAWC` by default.

- **Timing & Asset:** Defaults to **15 minutes before** scheduled tipoff, **2.5 hours (150 minutes)** duration, full team names in `[Visiting Team] @ [Home Team]` format, and auto-imports the 1920×1080 graphic `root/assets/long_island_nets/long_island_nets_wrhu.png` into `/uploads/` and `assets`. To regenerate the graphic, run `python tools/generate_lin_graphic.py`.
- **Venue Filtering & Lifecycle:** Excludes away games and non-Nassau Coliseum home sites (such as Place Bell) by default (configurable in the UI or via `--all-home-venues`), adopts pre-existing matching entries, updates rescheduled games in place, and deletes future games that are cancelled, postponed, TBD, relocated, or removed from the schedule.
- **Manual Run / Dry Run:**
  ```bash
  php root/run_external_sources.php --source=gleague_lin --dry-run
  php root/sync_long_island_nets.php
  ```

### Asset Scan & Preview Repair
`root/repair_assets.php` scans all entries in `assets`, restores missing/corrupted Hofstra and Long Island Nets bundled graphics, fixes file permissions (`0664` / `nginx:nginx`), repairs `mime_type`, `size_bytes`, `md5_hash`, and empty `display_name` metadata, and pre-generates missing 1920×1080 JPEG snapshots in `/uploads/cache/`.

- `install.sh` automatically runs `root/repair_assets.php` during setup/updates when `/etc/scheduler/db_info.conf` exists.
- Manual usage:
  ```bash
  php root/repair_assets.php --dry-run
  php root/repair_assets.php
  php root/repair_assets.php --rebuild-cache
  ```

## License

GPL-3.0

## Author

Gregory Pocali
WRHU Radio, Hofstra University

---

*Built with assistance from Google Gemini 3*
