<?php
/**
 * Auto-discovery and lookup registry for ExternalSourceInterface plugins.
 */

require_once __DIR__ . '/ExternalSourceInterface.php';

class ExternalSourceRegistry
{
    private string $sourcesDir;
    /** @var array<string, ExternalSourceInterface> */
    private array $sources = [];
    private bool $discovered = false;

    public function __construct(?string $sourcesDir = null)
    {
        $this->sourcesDir = $sourcesDir ?? (__DIR__ . '/../sources');
    }

    /**
     * Scan the configured sources directory for *Source.php files and register them.
     */
    public function discover(): void
    {
        if ($this->discovered) {
            return;
        }
        $this->discovered = true;

        if (!is_dir($this->sourcesDir)) {
            return;
        }

        $files = glob(rtrim($this->sourcesDir, '/\\') . DIRECTORY_SEPARATOR . '*Source.php');
        if (!is_array($files)) {
            return;
        }
        sort($files);

        foreach ($files as $file) {
            $realPath = realpath($file) ?: $file;
            require_once $file;

            foreach (get_declared_classes() as $className) {
                if (!is_subclass_of($className, ExternalSourceInterface::class)) {
                    continue;
                }
                $ref = new ReflectionClass($className);
                if ($ref->isAbstract() || $ref->isInterface()) {
                    continue;
                }
                $classFile = $ref->getFileName();
                $classReal = $classFile ? (realpath($classFile) ?: $classFile) : '';
                if ($classReal !== $realPath) {
                    continue;
                }

                /** @var ExternalSourceInterface $instance */
                $instance = $ref->newInstance();
                $this->register($instance);
            }
        }
    }

    /**
     * Register a source instance manually (useful for custom integrations or unit tests).
     */
    public function register(ExternalSourceInterface $source): void
    {
        $meta = $source->getMetadata();
        $id = (string) ($meta['id'] ?? '');
        if ($id === '' || preg_match('/^[a-z0-9_-]{1,64}$/', $id) !== 1) {
            throw new InvalidArgumentException(
                'External source metadata id must match /^[a-z0-9_-]{1,64}$/; got: ' . var_export($id, true)
            );
        }
        $this->sources[$id] = $source;
    }

    /**
     * Return all registered sources sorted alphabetically by display name.
     *
     * @return array<string, ExternalSourceInterface>
     */
    public function getAll(): array
    {
        $this->discover();
        $copy = $this->sources;
        uasort($copy, static function (ExternalSourceInterface $a, ExternalSourceInterface $b): int {
            $nameA = (string) ($a->getMetadata()['name'] ?? '');
            $nameB = (string) ($b->getMetadata()['name'] ?? '');
            return strcasecmp($nameA, $nameB);
        });
        return $copy;
    }

    public function get(string $sourceKey): ?ExternalSourceInterface
    {
        $this->discover();
        return $this->sources[$sourceKey] ?? null;
    }

    public function has(string $sourceKey): bool
    {
        $this->discover();
        return isset($this->sources[$sourceKey]);
    }
}
