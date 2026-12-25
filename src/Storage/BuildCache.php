<?php
namespace Isekai\Patcher\Storage;

use Isekai\Patcher\CompileMode;
use RuntimeException;

/** Disposable metadata. Only accessed under PatchManager's project lock. */
class BuildCache {
    private array $old = [];
    private array $selectors = [];
    private array $previousSelectors = [];
    private array $definitions = [];
    private array $targets = [];
    private array $hits = [];
    public array $previousDiscovery = [];
    public array $discovery = ['selection' => []];
    public array $stats = ['parsed' => 0, 'cached' => 0];
    public bool $fast = false;
    private string $key;

    public function __construct(private string $state, array $config, ?string $manifest, ?CompileMode $mode) {
        $this->key = hash('sha256', serialize(['patcher-5-expressions', PHP_VERSION_ID, $config]));
        $index = hash('sha256', $manifest ?? '');
        $meta = $this->load('discovery', $index);
        $this->previousDiscovery = $meta['selection'] ?? [];
        if ($mode !== CompileMode::FAST || !$meta || $manifest === null)
            return;
        $old = $this->load('fast', $index);
        if (!$old || $old['discovery'] !== hash('sha256', serialize($meta)))
            return;
        $this->previousSelectors = $this->load('selector', $index);
        $this->old = $old;
        $this->fast = true;
    }

    private function load(string $name, string $index): array {
        $raw = Transaction::read("$this->state/$name-cache.json");
        $data = json_decode($raw ?? '', true);
        if (!is_array($data))
            return [];
        $checksum = $data['checksum'] ?? null;
        unset($data['checksum']);
        if ($checksum !== hash('sha256', serialize($data)) ||
            ($data['key'] ?? null) !== $this->key || ($data['manifest'] ?? null) !== $index)
            return [];
        return $data['payload'];
    }

    public static function stamp(string $path): ?array {
        if (is_link($path))
            throw new RuntimeException("Unexpected link $path");
        if (!file_exists($path))
            return null;
        if (!is_file($path) || !is_readable($path))
            throw new RuntimeException("Cannot read $path");
        $hash = hash_file('xxh128', $path);
        if ($hash === false)
            throw new RuntimeException("Cannot hash $path");
        return ['xxh128' => $hash];
    }

    public function definitions(string $file, string $package, int $priority, callable $read): iterable {
        $key = "$package#$file";
        $stamp = [self::stamp($file), $priority];
        $entry = $this->old['definitions'][$key] ?? null;
        if (($entry['stamp'] ?? null) === $stamp) {
            ++$this->stats['cached'];
            $this->definitions[$key] = $entry;
            foreach ($entry['rows'] as [$id, $row]) {
                foreach (['code', 'match'] as $field) {
                    if (isset($row[$field]))
                        $row[$field] = base64_decode($row[$field], true);
                }
                yield $id => $row;
            }
            return;
        }
        ++$this->stats['parsed'];
        $rows = [];
        foreach ($read() as $id => $row) {
            yield $id => $row;
            foreach (['code', 'match'] as $field) {
                if (isset($row[$field]))
                    $row[$field] = base64_encode($row[$field]);
            }
            $rows[] = [$id, $row];
        }
        $this->definitions[$key] = compact('stamp', 'rows');
    }

    public function hit(string $path, string $side, array $sources): bool {
        $this->targets[$path] = [$side, $sources];
        if (!$this->fast)
            return false;
        $current = isset($this->selectors[$path])
            ? [$side, $sources, $this->selectors[$path][1], $this->selectors[$path][2]]
            : [$side, $sources, self::stamp($path), self::stamp($side)];
        if (($this->old['targets'][$path] ?? null) !== $current)
            return false;
        // Never bless an edit made after this hit while another file is being compiled.
        $this->hits[$path] = $current;
        return true;
    }

    public function selector(string $path, string $side, string $key): ?array {
        $old = $this->previousSelectors[$path] ?? null;
        if (!$old || $old[0] !== $key || $old[1] !== self::stamp($path) || $old[2] !== self::stamp($side))
            return null;
        $this->selectors[$path] = $old;
        return $old[3];
    }

    public function rememberSelector(string $path, string $key, array $plan, string $bytes, ?string $backup): void {
        $this->selectors[$path] = [$key, ['xxh128' => hash('xxh128', $bytes)],
            $backup === null ? null : ['xxh128' => hash('xxh128', $backup)], $plan];
    }

    public function save(string $manifest, array $changes = []): void {
        clearstatcache();
        $targets = [];
        foreach ($this->targets as $path => [$side, $sources]) {
            $stamp = static function (string $file) use (&$changes): ?array {
                if (!isset($changes[$file]))
                    return self::stamp($file);
                $bytes = $changes[$file][1];
                return $bytes === null ? null : ['xxh128' => hash('xxh128', $bytes)];
            };
            $targets[$path] = $this->hits[$path] ?? [$side, $sources, $stamp($path), $stamp($side)];
        }
        foreach ($this->selectors as $path => $entry) {
            if (isset($targets[$path]) && !isset($this->hits[$path])) {
                $this->selectors[$path][1] = $targets[$path][2];
                $this->selectors[$path][2] = $targets[$path][3];
            }
        }
        $fast = ['definitions' => $this->definitions, 'targets' => $targets,
            'discovery' => hash('sha256', serialize($this->discovery))];
        foreach (['selector' => $this->selectors, 'discovery' => $this->discovery, 'fast' => $fast] as $name => $payload) {
            $data = ['key' => $this->key, 'manifest' => hash('sha256', $manifest), 'payload' => $payload];
            $data['checksum'] = hash('sha256', serialize($data));
            $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $path = "$this->state/$name-cache.json";
            if (Transaction::read($path) === $json)
                continue;
            $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
            try {
                if (file_put_contents($tmp, $json) !== strlen($json) || !chmod($tmp, 0600) || !rename($tmp, $path)) {
                    throw new RuntimeException("Cannot save $path");
                }
            } finally {
                if (is_file($tmp))
                    unlink($tmp);
            }
        }
    }
}
