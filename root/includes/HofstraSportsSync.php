<?php
/**
 * Backward-compatible facade for Hofstra Sports broadcast schedule sync.
 * Delegates schedule fetching/parsing to HofstraSportsSource and sync execution
 * to ExternalSourceSyncEngine.
 */

require_once __DIR__ . '/external_sources/ExternalSourceSyncEngine.php';
require_once __DIR__ . '/sources/HofstraSportsSource.php';

class HofstraSportsSync
{
    private PDO $pdo;
    private array $config;
    /** @var callable|null */
    private $httpFetcher;
    /** @var callable */
    private $clock;
    private HofstraSportsSource $source;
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
        $this->source = new HofstraSportsSource($config);
        $this->engine = new ExternalSourceSyncEngine($pdo);
    }

    public function ensureSchema(): void
    {
        $this->engine->ensureSchema();
    }

    /**
     * @return array{days: array, events_by_id: array, window_start_utc: string, window_end_utc: string}
     */
    public function fetchScheduleMonths(int $months = 3, ?DateTimeImmutable $anchorLocal = null): array
    {
        return $this->source->fetchScheduleMonths($months, $anchorLocal, $this->buildContext(), $this->config);
    }

    /**
     * @param array $eventsById
     * @return array{desired: array, cancelled_or_unbroadcast_ids: array<string, bool>}
     */
    public function parseEvents(array $eventsById, ?int $pregameMinutes = null): array
    {
        return $this->source->parseEvents($eventsById, $pregameMinutes, $this->config);
    }

    /**
     * @return string[]
     */
    public function matchRadioTags(string $radioRaw): array
    {
        return $this->source->matchRadioTags($radioRaw, $this->config);
    }

    public function resolveSportConfig($sportData): array
    {
        return $this->source->resolveSportConfig($sportData, $this->config);
    }

    /**
     * @param int[] $tagIds
     * @return array{asset_id: int, imported: bool}
     */
    public function ensureSportAsset(
        string $sportKey,
        array $tagIds,
        string $graphicsDir,
        string $uploadsDir,
        bool $dryRun = false
    ): array {
        $sports = $this->config['sports'] ?? [];
        $sport = $sports[$sportKey] ?? $sports['general'];
        $fallback = $sports['general']['graphic_filename'];

        return $this->engine->resolveAssetSpec([
            'bundled_path' => rtrim($graphicsDir, '/\\') . DIRECTORY_SEPARATOR . $sport['graphic_filename'],
            'fallback_bundled_path' => rtrim($graphicsDir, '/\\') . DIRECTORY_SEPARATOR . $fallback,
            'display_name' => $sport['display_name'] ?? $sport['graphic_filename'],
        ], $tagIds, $uploadsDir, $dryRun);
    }

    /**
     * @param int[] $tagIds
     */
    public function ensureAllSportAssets(
        array $tagIds,
        string $graphicsDir,
        string $uploadsDir,
        bool $dryRun = false
    ): int {
        $imported = 0;
        foreach (array_keys($this->config['sports'] ?? []) as $sportKey) {
            $res = $this->ensureSportAsset((string) $sportKey, $tagIds, $graphicsDir, $uploadsDir, $dryRun);
            if ($res['imported']) {
                $imported++;
            }
        }
        return $imported;
    }

    public function importAllGraphics(array $options = []): array
    {
        $dryRun = !empty($options['dry_run']);
        $createMissingTags = !empty($options['create_missing_tags']);
        $graphicsDir = $options['graphics_dir'] ?? (__DIR__ . '/../assets/hofstra_sports');
        $uploadsDir = $options['uploads_dir'] ?? '/uploads';

        $requiredTagNames = array_keys($this->config['stream_patterns'] ?? ['WRHU' => '', 'HAWC' => '']);
        $tagMap = $this->engine->resolveTagIds($requiredTagNames, $createMissingTags, $dryRun);
        $allStreamTagIds = array_values(array_filter($tagMap, static fn ($id): bool => $id > 0));

        $startedTx = false;
        if (!$dryRun) {
            $this->pdo->beginTransaction();
            $startedTx = true;
        }

        try {
            $imported = $this->ensureAllSportAssets($allStreamTagIds, $graphicsDir, $uploadsDir, $dryRun);
            if ($startedTx) {
                $this->pdo->commit();
            }
            return [
                'total_sports' => count($this->config['sports'] ?? []),
                'assets_imported' => $imported,
            ];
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
        if (isset($options['months'])) {
            $rawSettings['months_ahead'] = (int) $options['months'];
        }
        if (isset($options['pregame_minutes'])) {
            $rawSettings['pregame_minutes'] = (int) $options['pregame_minutes'];
        }
        if (!empty($options['create_missing_tags'])) {
            $rawSettings['create_missing_tags'] = true;
        }
        $settings = $this->source->validateAndNormalizeSettings($rawSettings);

        $summary = $this->engine->sync($this->source, $settings, [
            'dry_run' => !empty($options['dry_run']),
            'force' => !empty($options['force']),
            'create_missing_tags' => !empty($options['create_missing_tags']),
            'graphics_dir' => $options['graphics_dir'] ?? (__DIR__ . '/../assets/hofstra_sports'),
            'uploads_dir' => $options['uploads_dir'] ?? '/uploads',
            'schedule_data' => $options['schedule_data'] ?? null,
            'http_fetcher' => $this->httpFetcher,
            'clock' => $this->clock,
        ]);

        return [
            'created' => $summary['created'],
            'updated' => $summary['updated'],
            'deleted' => $summary['deleted'],
            'unchanged' => $summary['unchanged'],
            'adopted' => $summary['adopted'],
            'skipped_past' => $summary['skipped_past'],
            'assets_imported' => $summary['assets_imported'],
            'total_feed_events' => $summary['total_feed_items'],
            'matched_broadcasts' => $summary['matched_events'],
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
