<?php
/**
 * Shared MariaDB (pdo_mysql) ephemeral database helper for CLI test suites.
 *
 * Uses the exact same PDO driver and connection options as root/db_connect.php
 * while isolating every test run in a temporary `scheduler_test_*` database
 * that is automatically dropped on completion or failure.
 */

declare(strict_types=1);

class TestDbHelper
{
    /** @var array<int, array{dsn: string, user: string, pass: string, db_name: string}> */
    private static array $createdDatabases = [];
    private static bool $shutdownRegistered = false;

    /**
     * Create an isolated MariaDB test database with the scheduler schema and return a PDO connected to it.
     */
    public static function createIsolatedSchedulerDb(bool $seedDefaultTags = true): PDO
    {
        if (!extension_loaded('pdo_mysql')) {
            throw new RuntimeException(
                'Required PHP extension pdo_mysql is not loaded. Install php84-pdo_mysql (the production database driver).'
            );
        }

        $opts = self::resolveOptions();
        if ($opts['db_name'] !== '') {
            $suffix = count(self::$createdDatabases) > 0 ? ('_' . (count(self::$createdDatabases) + 1)) : '';
            $dbName = $opts['db_name'] . $suffix;
        } else {
            $dbName = self::generateTempDbName();
        }

        self::assertSafeTestDbName($dbName);

        $admin = self::connectAdminForDatabaseCreation($opts, $dbName);
        $adminPdo = $admin['pdo'];
        $adminPdo->exec(
            "CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        );

        self::registerShutdownCleanup();
        self::$createdDatabases[] = [
            'dsn' => $admin['dsn'],
            'user' => $admin['user'],
            'pass' => $admin['pass'],
            'db_name' => $dbName,
        ];

        $dbDsn = self::buildDsn($admin['host'], $admin['port'], $admin['socket'], $dbName);
        $pdo = new PDO($dbDsn, $admin['user'], $admin['pass'], self::pdoOptions());

        self::createSchedulerSchema($pdo, $seedDefaultTags);
        return $pdo;
    }

    /**
     * Check whether a table exists in the currently selected MariaDB database.
     */
    public static function tableExists(PDO $pdo, string $tableName): bool
    {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $stmt->execute([$tableName]);
        return ((int) $stmt->fetchColumn()) > 0;
    }

    /**
     * Drop all ephemeral test databases created during the current PHP process.
     */
    public static function cleanupAll(): void
    {
        if (empty(self::$createdDatabases)) {
            return;
        }

        $pending = self::$createdDatabases;
        self::$createdDatabases = [];

        foreach ($pending as $entry) {
            try {
                $pdo = new PDO($entry['dsn'], $entry['user'], $entry['pass'], self::pdoOptions());
                $dbName = $entry['db_name'];
                if (preg_match('/^[A-Za-z0-9_]+$/', $dbName) === 1) {
                    $pdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
                }
            } catch (Throwable $e) {
                fwrite(STDERR, "[WARN] Failed dropping test database {$entry['db_name']}: {$e->getMessage()}\n");
            }
        }
    }

    private static function createSchedulerSchema(PDO $pdo, bool $seedDefaultTags): void
    {
        $pdo->exec(
            "CREATE TABLE `tags` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `tag_name` VARCHAR(100) NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `idx_tag_name` (`tag_name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );

        $pdo->exec(
            "CREATE TABLE `assets` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `filename_disk` VARCHAR(255) NOT NULL,
                `filename_original` VARCHAR(255) NOT NULL,
                `display_name` VARCHAR(255) NULL,
                `mime_type` VARCHAR(100) NOT NULL,
                `uploaded_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `md5_hash` VARCHAR(32) NOT NULL,
                `uploaded_by` INT NULL,
                `size_bytes` BIGINT NULL,
                PRIMARY KEY (`id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );

        $pdo->exec(
            "CREATE TABLE `asset_tags` (
                `asset_id` INT NOT NULL,
                `tag_id` INT NOT NULL,
                PRIMARY KEY (`asset_id`, `tag_id`),
                CONSTRAINT `fk_test_asset_tags_asset`
                    FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`)
                    ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT `fk_test_asset_tags_tag`
                    FOREIGN KEY (`tag_id`) REFERENCES `tags` (`id`)
                    ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );

        $pdo->exec(
            "CREATE TABLE `events` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `event_name` VARCHAR(255) NOT NULL,
                `description` TEXT NULL DEFAULT NULL,
                `start_time` DATETIME NOT NULL,
                `end_time` DATETIME NOT NULL,
                `asset_id` INT NOT NULL,
                `tag_id` INT NOT NULL,
                `priority` INT NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                KEY `idx_asset_id` (`asset_id`),
                KEY `idx_tag_id` (`tag_id`),
                KEY `idx_event_times` (`start_time`, `end_time`),
                CONSTRAINT `fk_test_event_asset`
                    FOREIGN KEY (`asset_id`) REFERENCES `assets` (`id`)
                    ON DELETE RESTRICT ON UPDATE CASCADE,
                CONSTRAINT `fk_test_event_tag`
                    FOREIGN KEY (`tag_id`) REFERENCES `tags` (`id`)
                    ON DELETE RESTRICT ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );

        $pdo->exec(
            "CREATE TABLE `event_tags` (
                `event_id` INT NOT NULL,
                `tag_id` INT NOT NULL,
                PRIMARY KEY (`event_id`, `tag_id`),
                CONSTRAINT `fk_test_event_tags_event`
                    FOREIGN KEY (`event_id`) REFERENCES `events` (`id`)
                    ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT `fk_test_event_tags_tag`
                    FOREIGN KEY (`tag_id`) REFERENCES `tags` (`id`)
                    ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );

        if ($seedDefaultTags) {
            $pdo->exec("INSERT INTO `tags` (`tag_name`) VALUES ('WRHU'), ('HAWC'), ('SPEV')");
        }
    }

    /**
     * Exact PDO options used by root/db_connect.php in production.
     */
    private static function pdoOptions(): array
    {
        return [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];
    }

    /**
     * @return array{host: string, port: string, socket: string, user: ?string, pass: ?string, db_name: string}
     */
    private static function resolveOptions(): array
    {
        $cli = self::parseCliArgs();
        $env = static function (string $key): ?string {
            $val = getenv($key);
            return ($val === false || $val === '') ? null : (string) $val;
        };

        return [
            'host' => $cli['db-host'] ?? $env('TEST_DB_HOST') ?? 'localhost',
            'port' => $cli['db-port'] ?? $env('TEST_DB_PORT') ?? '',
            'socket' => $cli['db-socket'] ?? $env('TEST_DB_SOCKET') ?? '',
            'user' => $cli['db-user'] ?? $env('TEST_DB_USER'),
            'pass' => $cli['db-pass'] ?? $env('TEST_DB_PASS'),
            'db_name' => $cli['db-name'] ?? $env('TEST_DB_NAME') ?? '',
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function parseCliArgs(): array
    {
        global $argv;
        if (!is_array($argv)) {
            return [];
        }

        $parsed = [];
        $count = count($argv);
        for ($i = 1; $i < $count; $i++) {
            $arg = (string) $argv[$i];
            if (preg_match('/^--(db-(?:host|port|socket|user|pass|name))=(.*)$/', $arg, $m) === 1) {
                $parsed[$m[1]] = $m[2];
            } elseif (preg_match('/^--(db-(?:host|port|socket|user|pass|name))$/', $arg, $m) === 1 && ($i + 1) < $count) {
                $parsed[$m[1]] = (string) $argv[++$i];
            }
        }
        return $parsed;
    }

    /**
     * @param array{host: string, port: string, socket: string, user: ?string, pass: ?string, db_name: string} $opts
     * @return array{pdo: PDO, dsn: string, host: string, port: string, socket: string, user: string, pass: string}
     */
    private static function connectAdminForDatabaseCreation(array $opts, string $dbName): array
    {
        $candidates = [];

        if ($opts['user'] !== null) {
            $candidates[] = [
                'host' => $opts['host'],
                'port' => $opts['port'],
                'socket' => $opts['socket'],
                'user' => $opts['user'],
                'pass' => $opts['pass'] ?? '',
                'label' => 'explicit --db-user / TEST_DB_USER',
            ];
        } else {
            $confPath = '/etc/scheduler/db_info.conf';
            if (is_file($confPath) && is_readable($confPath)) {
                $creds = json_decode((string) file_get_contents($confPath), true);
                if (is_array($creds) && !empty($creds['username'])) {
                    $candidates[] = [
                        'host' => $opts['host'],
                        'port' => $opts['port'],
                        'socket' => $opts['socket'],
                        'user' => (string) $creds['username'],
                        'pass' => (string) ($creds['password'] ?? ''),
                        'label' => $confPath,
                    ];
                }
            }

            if ($opts['socket'] !== '') {
                $candidates[] = [
                    'host' => $opts['host'],
                    'port' => $opts['port'],
                    'socket' => $opts['socket'],
                    'user' => 'root',
                    'pass' => '',
                    'label' => 'root via explicit socket',
                ];
            } else {
                foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock'] as $sock) {
                    if (file_exists($sock)) {
                        $candidates[] = [
                            'host' => 'localhost',
                            'port' => '',
                            'socket' => $sock,
                            'user' => 'root',
                            'pass' => '',
                            'label' => "root via $sock",
                        ];
                    }
                }
                $candidates[] = [
                    'host' => $opts['host'],
                    'port' => $opts['port'],
                    'socket' => '',
                    'user' => 'root',
                    'pass' => '',
                    'label' => "root via {$opts['host']}",
                ];
            }
        }

        $errors = [];
        foreach ($candidates as $cand) {
            $dsn = self::buildDsn($cand['host'], $cand['port'], $cand['socket'], null);
            try {
                $pdo = new PDO($dsn, $cand['user'], $cand['pass'], self::pdoOptions());
                // Probe CREATE/DROP permission cleanly before returning
                $probeName = $dbName . '_probe';
                $pdo->exec("CREATE DATABASE `{$probeName}`");
                $pdo->exec("DROP DATABASE IF EXISTS `{$probeName}`");

                return [
                    'pdo' => $pdo,
                    'dsn' => $dsn,
                    'host' => $cand['host'],
                    'port' => $cand['port'],
                    'socket' => $cand['socket'],
                    'user' => $cand['user'],
                    'pass' => $cand['pass'],
                ];
            } catch (Throwable $e) {
                $errors[] = "{$cand['label']}: {$e->getMessage()}";
            }
        }

        throw new RuntimeException(
            "Unable to create isolated MariaDB test database (`{$dbName}`) via pdo_mysql.\n" .
            "Attempts:\n  - " . implode("\n  - ", $errors) . "\n" .
            "Pass --db-user=... --db-pass=... (or --db-socket=...) or run as root with local MariaDB socket access."
        );
    }

    private static function buildDsn(string $host, string $port, string $socket, ?string $dbName): string
    {
        $parts = [];
        if ($socket !== '') {
            $parts[] = 'unix_socket=' . $socket;
        } else {
            $parts[] = 'host=' . ($host !== '' ? $host : 'localhost');
            if ($port !== '') {
                $parts[] = 'port=' . $port;
            }
        }
        if ($dbName !== null && $dbName !== '') {
            $parts[] = 'dbname=' . $dbName;
        }
        $parts[] = 'charset=utf8mb4';
        return 'mysql:' . implode(';', $parts);
    }

    private static function generateTempDbName(): string
    {
        $pid = function_exists('getmypid') ? (int) getmypid() : 0;
        $rand = bin2hex(random_bytes(4));
        return "scheduler_test_{$pid}_{$rand}";
    }

    private static function assertSafeTestDbName(string $dbName): void
    {
        if (preg_match('/^[A-Za-z0-9_]+$/', $dbName) !== 1) {
            throw new InvalidArgumentException("Invalid test database name: $dbName");
        }
        $lower = strtolower($dbName);
        if ($lower === 'scheduler_db' || $lower === 'mysql' || $lower === 'information_schema' || $lower === 'performance_schema' || $lower === 'sys') {
            throw new InvalidArgumentException("Refusing to use protected database name for tests: $dbName");
        }
        if (strpos($lower, 'test') === false) {
            throw new InvalidArgumentException("Test database name must contain 'test' for safety: $dbName");
        }
    }

    private static function registerShutdownCleanup(): void
    {
        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function([self::class, 'cleanupAll']);
        }
    }
}
