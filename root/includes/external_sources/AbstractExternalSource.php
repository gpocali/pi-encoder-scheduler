<?php
/**
 * Base class providing schema-driven settings validation, HTTP fetching,
 * clock injection, and utility helpers for ExternalSourceInterface plugins.
 */

require_once __DIR__ . '/ExternalSourceInterface.php';

abstract class AbstractExternalSource implements ExternalSourceInterface
{
    public function getId(): string
    {
        $meta = $this->getMetadata();
        return (string) ($meta['id'] ?? '');
    }

    /**
     * Extract default values for every field declared in getSettingsSchema().
     *
     * @return array<string, mixed>
     */
    public function getDefaultSettings(): array
    {
        $defaults = [];
        foreach ($this->getSettingsSchema() as $field) {
            if (!is_array($field) || empty($field['key'])) {
                continue;
            }
            $key = (string) $field['key'];
            $type = (string) ($field['type'] ?? 'text');

            if ($type === 'asset_map') {
                $mapDefault = [];
                foreach (($field['items'] ?? []) as $itemKey => $itemDef) {
                    $mapDefault[(string) $itemKey] = [
                        'duration_minutes' => (int) ($itemDef['default_duration'] ?? 120),
                        'asset_id' => isset($itemDef['default_asset_id']) && (int) $itemDef['default_asset_id'] > 0
                            ? (int) $itemDef['default_asset_id']
                            : null,
                    ];
                }
                $defaults[$key] = $mapDefault;
                continue;
            }

            if (array_key_exists('default', $field)) {
                $defaults[$key] = $field['default'];
            } else {
                $defaults[$key] = null;
            }
        }
        return $defaults;
    }

    /**
     * Validate and normalize raw settings against getSettingsSchema().
     *
     * @param array<string, mixed> $rawSettings
     * @return array<string, mixed>
     */
    public function validateAndNormalizeSettings(array $rawSettings): array
    {
        $defaults = $this->getDefaultSettings();
        $normalized = [];

        foreach ($this->getSettingsSchema() as $field) {
            if (!is_array($field) || empty($field['key'])) {
                continue;
            }
            $key = (string) $field['key'];
            $type = (string) ($field['type'] ?? 'text');
            $hasValue = array_key_exists($key, $rawSettings);
            $raw = $hasValue ? $rawSettings[$key] : ($defaults[$key] ?? null);

            switch ($type) {
                case 'priority':
                    $val = is_numeric($raw) ? (int) $raw : (int) ($defaults[$key] ?? 0);
                    $normalized[$key] = max(0, min(3, $val));
                    break;

                case 'tags':
                    if (is_string($raw)) {
                        $raw = array_filter(array_map('trim', explode(',', $raw)), static fn ($v): bool => $v !== '');
                    }
                    $list = [];
                    if (is_array($raw)) {
                        foreach ($raw as $tag) {
                            $t = trim((string) $tag);
                            if ($t !== '' && !in_array($t, $list, true)) {
                                $list[] = $t;
                            }
                        }
                    }
                    if (empty($list) && !empty($field['required']) && is_array($defaults[$key] ?? null)) {
                        $list = $defaults[$key];
                    }
                    $normalized[$key] = $list;
                    break;

                case 'tag_single':
                    $val = trim((string) $raw);
                    if ($val === '') {
                        $val = trim((string) ($defaults[$key] ?? ''));
                    }
                    $normalized[$key] = $val;
                    break;

                case 'asset':
                    $id = is_numeric($raw) ? (int) $raw : 0;
                    $normalized[$key] = $id > 0 ? $id : null;
                    break;

                case 'asset_map':
                    $items = is_array($field['items'] ?? null) ? $field['items'] : [];
                    $rawMap = is_array($raw) ? $raw : [];
                    $minDur = isset($field['min_duration']) ? (int) $field['min_duration'] : 15;
                    $maxDur = isset($field['max_duration']) ? (int) $field['max_duration'] : 720;
                    $cleanMap = [];
                    foreach ($items as $itemKey => $itemDef) {
                        $k = (string) $itemKey;
                        $entry = is_array($rawMap[$k] ?? null) ? $rawMap[$k] : [];
                        $defDur = (int) ($itemDef['default_duration'] ?? 120);
                        $dur = isset($entry['duration_minutes']) && is_numeric($entry['duration_minutes'])
                            ? (int) $entry['duration_minutes']
                            : $defDur;
                        $dur = max($minDur, min($maxDur, $dur));

                        $assetId = isset($entry['asset_id']) && is_numeric($entry['asset_id']) && (int) $entry['asset_id'] > 0
                            ? (int) $entry['asset_id']
                            : null;

                        $cleanMap[$k] = [
                            'duration_minutes' => $dur,
                            'asset_id' => $assetId,
                        ];
                    }
                    $normalized[$key] = $cleanMap;
                    break;

                case 'number':
                    $val = is_numeric($raw) ? (int) $raw : (int) ($defaults[$key] ?? 0);
                    if (isset($field['min'])) {
                        $val = max((int) $field['min'], $val);
                    }
                    if (isset($field['max'])) {
                        $val = min((int) $field['max'], $val);
                    }
                    $normalized[$key] = $val;
                    break;

                case 'boolean':
                    $normalized[$key] = self::parseBool($raw, (bool) ($defaults[$key] ?? false));
                    break;

                case 'select':
                    $options = is_array($field['options'] ?? null) ? $field['options'] : [];
                    $str = (string) $raw;
                    if (!array_key_exists($str, $options)) {
                        $str = (string) ($defaults[$key] ?? '');
                    }
                    $normalized[$key] = $str;
                    break;

                case 'multiselect':
                    $options = is_array($field['options'] ?? null) ? $field['options'] : [];
                    if (is_string($raw)) {
                        $raw = array_filter(array_map('trim', explode(',', $raw)), static fn ($v): bool => $v !== '');
                    }
                    $selected = [];
                    if (is_array($raw)) {
                        foreach ($raw as $item) {
                            $s = (string) $item;
                            if (array_key_exists($s, $options) && !in_array($s, $selected, true)) {
                                $selected[] = $s;
                            }
                        }
                    }
                    if (!$hasValue && is_array($defaults[$key] ?? null)) {
                        $selected = array_values(array_map('strval', $defaults[$key]));
                    } elseif (empty($selected) && !empty($field['required']) && is_array($defaults[$key] ?? null)) {
                        $selected = array_values(array_map('strval', $defaults[$key]));
                    }
                    $normalized[$key] = $selected;
                    break;

                case 'text':
                default:
                    $str = trim((string) ($raw ?? ''));
                    if ($str === '' && !empty($field['required'])) {
                        $str = trim((string) ($defaults[$key] ?? ''));
                    }
                    $normalized[$key] = $str;
                    break;
            }
        }

        return $normalized;
    }

    /**
     * Parse boolean values consistently across JSON, form POST, and CLI inputs.
     */
    protected static function parseBool($value, bool $default = false): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return ((int) $value) !== 0;
        }
        if (is_string($value)) {
            $lower = strtolower(trim($value));
            if (in_array($lower, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($lower, ['0', 'false', 'no', 'off', ''], true)) {
                return false;
            }
        }
        return $default;
    }

    /**
     * Perform an HTTP GET request, honoring an injected $context['http_fetcher'] callable for tests/fixtures.
     *
     * @param string[] $headers HTTP headers in "Header-Name: value" format
     */
    protected function httpGet(
        string $url,
        array $context = [],
        array $headers = ['Accept: application/json'],
        string $userAgent = 'pi-encoder-scheduler/1.0',
        int $timeout = 20
    ): string {
        if (isset($context['http_fetcher']) && is_callable($context['http_fetcher'])) {
            return (string) ($context['http_fetcher'])($url);
        }

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_ENCODING => '',
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_USERAGENT => $userAgent,
                CURLOPT_HTTPHEADER => $headers,
            ]);
            $body = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);

            if ($body !== false && $httpCode >= 200 && $httpCode < 300) {
                return (string) $body;
            }
            throw new RuntimeException("HTTP GET failed for $url (status=$httpCode): $err");
        }

        $headerBlock = "User-Agent: $userAgent\r\n" . implode("\r\n", $headers) . "\r\n";
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => $timeout,
                'header' => $headerBlock,
            ],
        ]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body !== false) {
            return $body;
        }

        throw new RuntimeException("Failed fetching URL (no curl extension and stream fetch failed): $url");
    }

    /**
     * Return current UTC timestamp, honoring an injected $context['clock'] callable for deterministic tests.
     */
    protected function nowUtc(array $context = []): DateTimeImmutable
    {
        if (isset($context['clock']) && is_callable($context['clock'])) {
            $dt = ($context['clock'])();
            if ($dt instanceof DateTimeImmutable) {
                return $dt->setTimezone(new DateTimeZone('UTC'));
            }
        }
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /**
     * Collapse excess whitespace and truncate event names to the database column limit.
     */
    protected function truncateEventName(string $name, int $maxLen = 255): string
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', $name));
        if (function_exists('mb_substr')) {
            return mb_substr($clean, 0, $maxLen);
        }
        return substr($clean, 0, $maxLen);
    }
}
