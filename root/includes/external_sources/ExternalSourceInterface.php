<?php
/**
 * Contract for extensible external schedule data source plugins.
 *
 * Implementations live in `root/includes/sources/*Source.php` and are
 * automatically discovered by ExternalSourceRegistry.
 */

interface ExternalSourceInterface
{
    /**
     * Return static metadata describing this external data source.
     *
     * Required keys:
     *   - id (string): Unique source slug matching /^[a-z0-9_-]{1,64}$/ (stored in external_event_sync.source)
     *   - name (string): Human-readable title shown in the Admin UI
     *   - description (string): Concise explanation of what feed/events this source manages
     *   - category (string): Grouping label (e.g., "Sports Broadcasts", "Community Calendar")
     *   - icon (string): Bootstrap Icons class (e.g., "bi-trophy-fill")
     *   - default_enabled (bool): Initial enabled state when registered in the database
     *   - default_interval_minutes (int): Initial sync cadence in minutes (e.g., 1440 for daily)
     *   - version (string): Semantic version string
     *
     * @return array<string, mixed>
     */
    public function getMetadata(): array;

    /**
     * Return the declarative configuration schema exposed in the Admin UI and CLI.
     *
     * Supported field types:
     *   - 'priority'    : Event priority selector (0=Normal, 1=Low, 2=Medium, 3=High)
     *   - 'tags'        : Multi-tag pill selector (array of tag names)
     *   - 'tag_single'  : Single output tag selector (string tag name)
     *   - 'asset'       : Graphic/video asset picker (?int asset_id, null = source auto/default)
     *   - 'asset_map'   : Per-item map of ['duration_minutes' => int, 'asset_id' => ?int]
     *   - 'number'      : Integer input with min/max/step/unit
     *   - 'boolean'     : Toggle switch (bool)
     *   - 'select'      : Single choice dropdown (options: value => label)
     *   - 'multiselect' : Multiple choice checkboxes (options: value => label)
     *   - 'text'        : Single-line text input
     *
     * @return array<int, array<string, mixed>>
     */
    public function getSettingsSchema(): array;

    /**
     * Fetch and normalize external schedule items into the unified scheduler contract.
     *
     * Returned structure:
     *   - events (array<int, array>): Normalized desired events, each containing:
     *       - external_id (string): Unique stable ID within this source
     *       - event_name (string): Display name (<= 255 chars)
     *       - start_time (string): UTC datetime 'Y-m-d H:i:s'
     *       - end_time (string): UTC datetime 'Y-m-d H:i:s'
     *       - start_local (string, optional): Local display datetime 'Y-m-d H:i:s'
     *       - end_local (string, optional): Local display datetime 'Y-m-d H:i:s'
     *       - tag_names (string[]): Target output channel tag names
     *       - priority (int): 0=Normal, 1=Low, 2=Medium, 3=High
     *       - category_key (string): Stored in external_event_sync.sport_key
     *       - asset (array): Asset spec with optional keys:
     *           'asset_id' (?int), 'asset_name' (?string), 'bundled_path' (?string),
     *           'fallback_bundled_path' (?string), 'display_name' (?string)
     *       - adopt (array, optional): Untracked-event adoption strategy:
     *           'mode' ('exact'|'matchup'), 'game_start_utc' (string),
     *           'game_date_local' (string), 'matcher' (callable(string): bool)
     *   - cancelled_ids (array<string, bool>): External IDs explicitly cancelled/TBD/excluded
     *   - cancelled_matchups (array<int, array>, optional): Untracked cancellation descriptors
     *   - window_start_utc (?string): Feed start bound in UTC 'Y-m-d H:i:s'
     *   - window_end_utc (?string): Feed end bound in UTC 'Y-m-d H:i:s'
     *   - deletion_scope_matcher (?callable): fn(string $extId, array $trackedRow): bool
     *   - feed_total_count (int): Total raw items inspected from the external feed
     *   - required_tags (string[]): All tag names that must exist before DB writes
     *   - pre_import_bundled_assets (array<int, array>, optional): Bundled graphics to ensure upfront
     *   - default_asset (array|null, optional): Default asset spec to resolve even if 0 events match
     *
     * @param array<string, mixed> $settings Validated/normalized settings for this source
     * @param array<string, mixed> $context  Execution context ('http_fetcher', 'clock', 'schedule_data', 'graphics_dir', 'uploads_dir')
     * @return array<string, mixed>
     */
    public function fetchNormalizedSchedule(array $settings, array $context = []): array;
}
