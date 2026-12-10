<?php
/**
 * Backward-compatible facade for Long Island Nets home schedule sync.
 * Delegates schedule fetching/parsing to LongIslandNetsSource and sync execution
 * to ExternalSourceSyncEngine.
 */

require_once __DIR__ . '/external_sources/ExternalSourceSyncEngine.php';
require_once __DIR__ . '/sources/LongIslandNetsSource.php';

class LongIslandNetsSync
{
    private PDO $pdo;
    private array $config;
    /** @var callable|null */
    private $httpFetcher;
    /** @var callable */
    private $clock;
    private LongIslandNetsSource $source;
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
        $this->source = new LongIslandNetsSource($config);
        $this->engine = new ExternalSourceSyncEngine($pdo);
    }

    public function ensureSchema(): void
    {
        $this->engine->ensureSchema();
    }

    public function detectCurrentSeason(?DateTimeImmutable $nowLocal = null): string
    {
        return $this->source->detectCurrentSeason($nowLocal, $this->buildContext(), $this->config);
    }

    public function nextSeasonString(string $season): string
    {
        return $this->source->nextSeasonString($season);
    }

    public function fetchSchedule(string $season = 'auto', ?bool $nassauColiseumOnly = null): array
    {
        return $this->source->fetchSchedule($season, $nassauColiseumOnly, $this->buildContext(), $this->config);
    }

    public function parseSchedulePayload(array $decoded): array
    {
        return $this->source->parseSchedulePayload($decoded);
    }

    public function isLongIslandHomeGame(array $game): bool
    {
        return $this->source->isLongIslandHomeGame($game);
    }

    public function isNassauColiseumVenue(array $game): bool
    {
        return $this->source->isNassauColiseumVenue($game);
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

    /**
     * @param string[] $awayTokens
     * @param string[] $homeTokens
     */
    public function eventNameMatchesGame(string $eventName, array $awayTokens, array $homeTokens): bool
    {
        return $this->source->eventNameMatchesGame($eventName, $awayTokens, $homeTokens);
    }

    public function parseGames(
        array $gamesById,
        ?int $pregameMinutes = null,
        ?int $durationMinutes = null,
        ?int $priority = null,
        ?bool $nassauColiseumOnly = null
    ): array {
        return $this->source->parseGames(
            $gamesById,
            $pregameMinutes,
            $durationMinutes,
            $priority,
            $nassauColiseumOnly,
            $this->config
        );
    }

    /**
     * @param int[] $tagIds
     * @return array{asset_id: int, imported: bool}
     */
    public function ensureGraphicAsset(
        array $tagIds,
        string $graphicsDir,
        string $uploadsDir,
        ?int $assetIdOverride = null,
        bool $dryRun = false
    ): array {
        $filename = (string) ($this->config['graphic_filename'] ?? 'long_island_nets_wrhu.png');
        $displayName = (string) ($this->config['asset_display_name'] ?? 'Long Island Nets - Powered by WRHU');

        return $this->engine->resolveAssetSpec([
            'asset_id' => $assetIdOverride,
            'bundled_path' => rtrim($graphicsDir, '/\\') . DIRECTORY_SEPARATOR . $filename,
            'display_name' => $displayName,
        ], $tagIds, $uploadsDir, $dryRun);
    }

    public function importGraphicOnly(array $options = []): array
    {
        $dryRun = !empty($options['dry_run']);
        $createMissingTags = !empty($options['create_missing_tags']);
        $graphicsDir = $options['graphics_dir'] ?? (__DIR__ . '/../assets/long_island_nets');
        $uploadsDir = $options['uploads_dir'] ?? '/uploads';
        $assetIdOverride = isset($options['asset_id']) ? (int) $options['asset_id'] : null;

        $requiredTagNames = array_values($this->config['tags'] ?? ['WRHU', 'HAWC']);
        $tagMap = $this->engine->resolveTagIds($requiredTagNames, $createMissingTags, $dryRun);
        $targetTagIds = array_values(array_filter($tagMap, static fn ($id): bool => $id > 0));

        $startedTx = false;
        if (!$dryRun) {
            $this->pdo->beginTransaction();
            $startedTx = true;
        }

        try {
            $res = $this->ensureGraphicAsset($targetTagIds, $graphicsDir, $uploadsDir, $assetIdOverride, $dryRun);
            if ($startedTx) {
                $this->pdo->commit();
            }
            return $res;
        } catch (Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function sync(array $options = []): array
    {
        $rawSettings = [];
        foreach (['season', 'pregame_minutes', 'duration_minutes', 'priority', 'nassau_coliseum_only', 'asset_id', 'create_missing_tags'] as $k) {
            if (array_key_exists($k, $options)) {
                $rawSettings[$k] = $options[$k];
            }
        }
        $settings = $this->source->validateAndNormalizeSettings($rawSettings);

        $summary = $this->engine->sync($this->source, $settings, [
            'dry_run' => !empty($options['dry_run']),
            'force' => !empty($options['force']),
            'create_missing_tags' => !empty($options['create_missing_tags']),
            'graphics_dir' => $options['graphics_dir'] ?? (__DIR__ . '/../assets/long_island_nets'),
            'uploads_dir' => $options['uploads_dir'] ?? '/uploads',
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
            'asset_imported' => $summary['asset_imported'],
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
