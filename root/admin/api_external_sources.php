<?php
/**
 * JSON API for External Data Source Manager.
 *
 * GET  ?action=list
 * GET  ?action=history&source=<key>&limit=20
 * GET  ?action=events&source=<key>&limit=50
 * POST action=toggle_enabled
 * POST action=save_config
 * POST action=run
 * POST action=run_all
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Authentication required.']);
    exit;
}

require_once __DIR__ . '/auth.php';
if (!has_role('admin')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Admin access required.']);
    exit;
}

require_once __DIR__ . '/../db_connect.php';
require_once __DIR__ . '/../includes/external_sources/ExternalSourceManager.php';

function jsonResponse(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function formatUtcToEt(?string $utcDatetime): ?string
{
    if ($utcDatetime === null || trim($utcDatetime) === '') {
        return null;
    }
    try {
        $dt = new DateTimeImmutable($utcDatetime, new DateTimeZone('UTC'));
        return $dt->setTimezone(new DateTimeZone('America/New_York'))->format('M j, Y g:i A T');
    } catch (Throwable $e) {
        return $utcDatetime;
    }
}

function decorateSourceState(array $state): array
{
    $state['last_run_local'] = formatUtcToEt($state['last_run_at'] ?? null);
    $state['next_run_local'] = formatUtcToEt($state['next_run_at'] ?? null);
    $state['running_since_local'] = formatUtcToEt($state['running_since'] ?? null);
    return $state;
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$payload = $_POST;
if ($method === 'POST' && empty($payload)) {
    $rawBody = file_get_contents('php://input');
    if (is_string($rawBody) && trim($rawBody) !== '') {
        $decodedBody = json_decode($rawBody, true);
        if (is_array($decodedBody)) {
            $payload = $decodedBody;
        }
    }
}

$action = (string) ($method === 'GET' ? ($_GET['action'] ?? 'list') : ($payload['action'] ?? ''));

if ($method === 'POST') {
    $sessionCsrf = (string) ($_SESSION['csrf_token'] ?? '');
    $headerCsrf = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $bodyCsrf = (string) ($payload['csrf_token'] ?? '');
    $providedCsrf = $headerCsrf !== '' ? $headerCsrf : $bodyCsrf;

    if ($sessionCsrf === '' || $providedCsrf === '' || !hash_equals($sessionCsrf, $providedCsrf)) {
        jsonResponse(['success' => false, 'error' => 'Invalid or missing CSRF token. Refresh the page and try again.'], 403);
    }
}

$username = (string) ($_SESSION['username'] ?? 'admin');

try {
    $manager = new ExternalSourceManager($pdo);
    $manager->ensureSchema();

    if ($method === 'GET') {
        if ($action === 'list') {
            $states = array_map('decorateSourceState', $manager->listSourcesWithState());
            jsonResponse(['success' => true, 'sources' => $states]);
        }

        if ($action === 'history') {
            $sourceKey = trim((string) ($_GET['source'] ?? ''));
            $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 20;
            $runs = $manager->getRunHistory($sourceKey, $limit);
            foreach ($runs as &$run) {
                $run['started_local'] = formatUtcToEt($run['started_at'] ?? null);
                $run['finished_local'] = formatUtcToEt($run['finished_at'] ?? null);
            }
            unset($run);
            jsonResponse(['success' => true, 'source' => $sourceKey, 'runs' => $runs]);
        }

        if ($action === 'events') {
            $sourceKey = trim((string) ($_GET['source'] ?? ''));
            $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 50;
            $events = $manager->getUpcomingSyncedEvents($sourceKey, $limit);
            jsonResponse(['success' => true, 'source' => $sourceKey, 'events' => $events]);
        }

        jsonResponse(['success' => false, 'error' => 'Unknown GET action.'], 400);
    }

    if ($method !== 'POST') {
        jsonResponse(['success' => false, 'error' => 'Method not allowed.'], 405);
    }

    if ($action === 'toggle_enabled') {
        $sourceKey = trim((string) ($payload['source'] ?? ''));
        $enabled = filter_var($payload['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $state = decorateSourceState($manager->setEnabled($sourceKey, $enabled));
        jsonResponse([
            'success' => true,
            'message' => ($state['metadata']['name'] ?? $sourceKey) . ' ' . ($enabled ? 'enabled.' : 'disabled.'),
            'state' => $state,
        ]);
    }

    if ($action === 'save_config') {
        $sourceKey = trim((string) ($payload['source'] ?? ''));
        $enabled = filter_var($payload['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $intervalMinutes = isset($payload['interval_minutes']) ? (int) $payload['interval_minutes'] : 1440;
        $settings = $payload['settings'] ?? [];
        if (is_string($settings)) {
            $decodedSettings = json_decode($settings, true);
            $settings = is_array($decodedSettings) ? $decodedSettings : [];
        }
        if (!is_array($settings)) {
            $settings = [];
        }

        $state = decorateSourceState($manager->saveSourceConfig($sourceKey, $enabled, $intervalMinutes, $settings));
        jsonResponse([
            'success' => true,
            'message' => 'Saved configuration for ' . ($state['metadata']['name'] ?? $sourceKey) . '.',
            'state' => $state,
        ]);
    }

    if ($action === 'run') {
        $sourceKey = trim((string) ($payload['source'] ?? ''));
        $dryRun = !empty($payload['dry_run']) && filter_var($payload['dry_run'], FILTER_VALIDATE_BOOLEAN);
        $force = !empty($payload['force']) && filter_var($payload['force'], FILTER_VALIDATE_BOOLEAN);

        // Release session lock before external HTTP sync requests
        session_write_close();
        @set_time_limit(120);

        $result = $manager->runSource($sourceKey, [
            'dry_run' => $dryRun,
            'force' => $force,
            'trigger_type' => 'manual',
            'triggered_by' => $username,
        ]);
        $result['state'] = decorateSourceState($result['state']);
        jsonResponse(['success' => true, 'result' => $result]);
    }

    if ($action === 'run_all') {
        $dryRun = !empty($payload['dry_run']) && filter_var($payload['dry_run'], FILTER_VALIDATE_BOOLEAN);
        $force = !empty($payload['force']) && filter_var($payload['force'], FILTER_VALIDATE_BOOLEAN);

        session_write_close();
        @set_time_limit(300);

        $results = $manager->runAllEnabledSources([
            'dry_run' => $dryRun,
            'force' => $force,
            'trigger_type' => 'manual',
            'triggered_by' => $username,
        ]);

        foreach ($results as &$res) {
            if (isset($res['state']) && is_array($res['state'])) {
                $res['state'] = decorateSourceState($res['state']);
            }
        }
        unset($res);

        $states = array_map('decorateSourceState', $manager->listSourcesWithState());
        jsonResponse(['success' => true, 'results' => $results, 'sources' => $states]);
    }

    jsonResponse(['success' => false, 'error' => 'Unknown POST action.'], 400);
} catch (InvalidArgumentException $e) {
    jsonResponse(['success' => false, 'error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    jsonResponse(['success' => false, 'error' => $e->getMessage()], 500);
}
