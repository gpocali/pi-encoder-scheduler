<?php
/**
 * Backward-compatible facade for NY Islanders schedule sync.
 * Delegates schedule fetching/parsing to IslandersSource and sync execution
 * to ExternalSourceSyncEngine.
 */

require_once __DIR__ . '/external_sources/ExternalSourceSyncEngine.php';
require_once __DIR__ . '/sources/IslandersSource.php';

class IslandersSync
{
    private PDO $pdo;
    private array $config;
    /** @var callable|null */
    private $httpFetcher;
    /** @var callable */
    private $clock;
    private IslandersSource $source;
    private ExternalSourceSyncEngine $engine;

    public function __construct(
        PDO $pdo,
        array $config,
        ?callable $httpFetcher = null,
        ?callable $clock = null
    ) {
        $this->pdo = $pdo;
        $this->config = $config;
        $this->httpFetcher = $httpFetcher;
        $this->clock = $clock ?? static function (): DateTimeImmutable {
            return new DateTimeImmutable('now', new DateTimeZone('UTC'));
        };
        $this->source = new IslandersSource($config);
        $this->engine = new ExternalSourceSyncEngine($pdo);
    }

    public function ensureSchema(): void
    {
        $this->engine->ensureSchema();
    }

    public function fetchSchedule(string $season = 'now'): array
    {
        return $this->source->fetchSchedule($season, $this->buildContext(), $this->config);
    }

    public function parseSchedulePayload(array $decoded): array
    {
        return $this->source->parseSchedulePayload($decoded);
    }

    public function resolveTeamFullName(array $teamData): string
    {
        return $this->source->resolveTeamFullName($teamData);
    }

    /**
     * @return string[]
     */
    public function buildTeamMatchTokens(array $teamData): array
    {
        return $this->source->buildTeamMatchTokens($teamData);
    }

    public function formatEventName(array $awayTeam, array $homeTeam): string
    {
        return $this->source->formatEventName($awayTeam, $homeTeam);
    }

    public function parseGames(
        array $gamesById,
        ?int $pregameMinutes = null,
        ?int $durationMinutes = null,
        ?int $priority = null,
        ?array $allowedGameTypes = null
    ): array {
        return $this->source->parseGames(
            $gamesById,
            $pregameMinutes,
            $durationMinutes,
            $priority,
            $allowedGameTypes,
            $this->config
        );
    }

    /**
     * @param int[] $tagIds
     */
    public function resolveAssetId(
        array $tagIds,
        ?int $assetIdOverride,
        string $assetName,
        bool $dryRun = false
    ): int {
        $res = $this->engine->resolveAssetSpec([
            'asset_id' => $assetIdOverride,
            'asset_name' => $assetName,
        ], $tagIds, '/uploads', $dryRun);
        return $res['asset_id'];
    }

    /**
     * @param string[] $awayTokens
     * @param string[] $homeTokens
     */
    public function eventNameMatchesGame(string $eventName, array $awayTokens, array $homeTokens): bool
    {
        return $this->source->eventNameMatchesGame($eventName, $awayTokens, $homeTokens);
    }

    public function sync(array $options = []): array
    {
        $rawSettings = [];
        foreach (['season', 'pregame_minutes', 'duration_minutes', 'priority', 'asset_name', 'asset_id', 'create_missing_tags'] as $k) {
            if (array_key_exists($k, $options)) {
                $rawSettings[$k] = $options[$k];
            }
        }
        if (isset($options['game_types']) && is_array($options['game_types'])) {
            $rawSettings['game_types'] = array_map('strval', $options['game_types']);
        }
        $settings = $this->source->validateAndNormalizeSettings($rawSettings);

        $summary = $this->engine->sync($this->source, $settings, [
            'dry_run' => !empty($options['dry_run']),
            'force' => !empty($options['force']),
            'create_missing_tags' => !empty($options['create_missing_tags']),
            'schedule_data' => $options['schedule_data'] ?? null,
            'http_fetcher' => $this->httpFetcher,
            'clock' => $this->clock,
        ]);

        return [
            'created' => $summary['created'],
            'updated' => $summary['updated'],
            'adopted' => $summary['adopted'],
            'merged_duplicates' => $summary['merged_duplicates'],
            'deleted' => $summary['deleted'],
            'unchanged' => $summary['unchanged'],
            'skipped_past' => $summary['skipped_past'],
            'total_feed_games' => $summary['total_feed_items'],
            'matched_games' => $summary['matched_events'],
            'asset_id' => $summary['asset_id'],
            'actions' => $summary['actions'],
        ];
    }

    private function buildContext(): array
    {
        return [
            'http_fetcher' => $this->httpFetcher,
            'clock' => $this->clock,
        ];
    }
}
