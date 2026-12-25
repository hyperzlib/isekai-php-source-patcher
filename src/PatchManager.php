<?php
namespace Isekai\Patcher;

use Isekai\Patcher\Compiler\{Compiler, Markers, InlineMarkers};
use Isekai\Patcher\Parser\Definitions;
use Isekai\Patcher\Storage\Transaction;
use SebastianBergmann\Diff\{Differ, Output\UnifiedDiffOutputBuilder};
use RuntimeException;
use Isekai\Patcher\Selector\{Selection, FileSelector};
use Isekai\Patcher\Storage\BuildCache;

class PatchManager {
    private string $root;
    private string $state;
    private array $dirs;
    private ?\Closure $missingTargetHandler = null;
    private bool $forceRevert = false;
    public function setForceRevert(bool $force): void {
        $this->forceRevert = $force;
    }

    /** @param (callable(MissingTarget): MissingTargetAction)|null $handler */
    public function setMissingTargetHandler(?callable $handler): void {
        $this->missingTargetHandler = $handler === null ? null : \Closure::fromCallable($handler);
    }

    /** Return the last committed manifest grouped by patch ID, without resolving targets. */
    public function getInstalledPatches(): array {
        return $this->run('installed', null, true);
    }

    private function describeInstalled(array $files): array {
        $result = [];
        foreach ($files as $path => $entries) {
            foreach ($entries as $entry) {
                $id = $entry['id'];
                $result[$id] ??= [
                    'package' => $entry['package'],
                    'definition' => $entry['definition'],
                    'target' => $path,
                    'class' => $entry['target'],
                    'member' => $entry['member'],
                    'operation' => $entry['op'],
                    'version' => $entry['version'],
                    'sourceHash' => $entry['source'],
                    'locations' => [],
                ];
                if ($entry['op'] === 'ReplaceConstant' || $entry['op'] === 'ReplaceFunction') {
                    $result[$id]['targets'][$path][] = $entry['index'];
                }
                $result[$id]['locations'][] = $entry['index'];
            }
        }
        return $result;
    }

    public static function fromConfigFile(string $file): self {
        if (!is_file($file))
            throw new RuntimeException("Missing config $file");
        $cfg = require $file;
        return new self($cfg, dirname(realpath($file)));
    }

    private static function absolute(string $dir, string $path): string {
        return str_replace('\\', '/', preg_match('~^(?:[A-Za-z]:)?[/\\\\]~', $path) ? $path : "$dir/$path");
    }

    public function __construct(private array $config, string $base = '.') {
        if (!is_array($config['packages'] ?? null))
            throw new RuntimeException('Missing packages configuration');
        $root = realpath(self::absolute($base, $config['root'] ?? '.'));
        if (!$root || !is_dir($root))
            throw new RuntimeException('Invalid root');
        $this->root = str_replace('\\', '/', $root);
        $this->state = self::absolute($this->root, $config['stateDir'] ?? '.isekai-patcher');
        $this->dirs = [];
        foreach ($config['sourceDirs'] ?? ['.'] as $dir) {
            $resolved = realpath(self::absolute($this->root, $dir));
            if (!$resolved || !is_dir($resolved))
                throw new RuntimeException("Invalid directory $dir");
            $path = str_replace('\\', '/', $resolved);
            if (!str_starts_with($path . '/', $this->root . '/'))
                throw new RuntimeException("Outside root $path");
            $this->dirs[] = $path;
        }
    }

    private function target(string $relative, bool $allowMissing = false): string {
        $path = self::absolute($this->root, $relative);
        $file = str_replace('\\', '/', realpath($path) ?: '');
        foreach ($this->dirs as $dir) {
            if (str_starts_with($file, $dir . '/') && (str_ends_with($file, '.php') || str_ends_with($file, '.json')) && is_file($file) && is_readable($file) && !is_link($path))
                return $file;
        }
        if ($file && in_array($relative, $this->config['sourceFiles'] ?? [], true)
            && $file === $this->root . '/' . $relative && is_file($file) && is_readable($file) && !is_link($path))
            return $file;
        // Only a demonstrably absent directory entry is optional. Resolve the
        // existing prefix first so a symlink cannot escape the source roots.
        if ($allowMissing && !$file && (str_ends_with($path, '.php') || str_ends_with($path, '.json')) && !str_contains($path, '/../')) {
            $parts = [];
            while (!file_exists($path) && !is_link($path) && dirname($path) !== $path) {
                array_unshift($parts, basename($path));
                $path = dirname($path);
            }
            $parent = realpath($path);
            if ($parts && $parent && is_dir($parent) && is_readable($parent)
                && (PHP_OS_FAMILY === 'Windows' || is_executable($parent))
                && !in_array('.', $parts, true) && !in_array($parts[0], scandir($parent), true)) {
                $candidate = str_replace('\\', '/', $parent) . '/' . implode('/', $parts);
                foreach ($this->dirs as $dir) {
                    if (str_starts_with($candidate, $dir . '/'))
                        return $candidate;
                }
            }
        }
        throw new RuntimeException("Missing or disallowed target $relative");
    }

    private function resolve(array $p): string {
        if (($p['targetKind'] ?? null) === 'file') {
            if (!isset($p['file']))
                throw new RuntimeException("Missing file for {$p['target']}");
            return $this->target($p['file'], true);
        }
        $name = $p['target'];
        $file = $p['file'] ?? $this->config['classmap'][$name] ?? null;
        if ($file !== null)
            return $this->target($file, true);
        $map = $this->config['psr4'] ?? [];
        uksort($map, fn($a, $b) => strlen($b) <=> strlen($a));
        foreach ($map as $prefix => $dir) {
            if (str_starts_with($name, $prefix))
                return $this->target($dir . '/' . str_replace('\\', '/', substr($name, strlen($prefix))) . '.php', true);
        }
        throw new RuntimeException("Cannot locate $name");
    }

    private function files(string $dir): iterable {
        if (!is_dir($dir) || !is_readable($dir))
            throw new RuntimeException("Cannot scan $dir");
        $it = new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($it) as $item) {
            if ($item->isFile() && ($item->getExtension() === 'php' || str_ends_with($item->getFilename(), '.patch.json'))) {
                yield str_replace('\\', '/', $item->getPathname());
            }
        }
    }

    private ?\Closure $resolver = null;
    private ?\Closure $additionalChanges = null;

    /** Plan companion files under the project lock, using the same [before, after] transaction. */
    public function setAdditionalChangesProvider(callable $provider): void {
        $this->additionalChanges = \Closure::fromCallable($provider);
    }

    /** Resolve packages once inside the lock, after transaction recovery. */
    public function setPackageResolver(callable $resolver): void {
        $this->resolver = \Closure::fromCallable($resolver);
    }

    private function definitions(array $packages, ?BuildCache $cache, Selection $selection, bool $scan): array {
        $defs = new Definitions(isset($this->config['methodGenerator'])
            ? \Closure::fromCallable($this->config['methodGenerator']) : null);
        $seen = $out = $paths = [];
        $excluded = [$this->state];
        if (isset($this->config['backupDir']))
            $excluded[] = self::absolute($this->root, $this->config['backupDir']);
        foreach ($packages as $settings)
            $excluded[] = self::absolute($this->root, $settings['directory'] ?? '.');
        $excluded = array_map(fn($p) => str_replace('\\', '/', realpath($p) ?: $p), $excluded);
        foreach ($packages as $package => $settings) {
            if (empty($settings['directory']))
                throw new RuntimeException("Missing directory for $package");
            foreach ($this->files(self::absolute($this->root, $settings['directory'])) as $file) {
                try {
                    $priority = $settings['priority'] ?? 100;
                    $read = fn() => str_ends_with($file, '.json')
                        ? \Isekai\Patcher\Compiler\JsonPatches::definitions($file, $package, $priority)
                        : $defs->read($file, $package, $priority);
                    foreach (($cache?->definitions($file, $package, $priority, $read) ?? $read()) as $id => $p) {
                        if (isset($seen[$id]) || !preg_match('/^[^\s#]+$/D', $id) || preg_match('/\s/', $p['version'])) {
                            throw new RuntimeException("Duplicate or invalid ID/version $id");
                        }
                        $seen[$id] = true;
                        if (($p['op'] ?? null) === 'InjectFile') {
                            $p = $this->prepareInjection($p, $file, $package);
                            $rel = $this->relative($this->target($p['file'], true));
                            if (!empty($out[$rel])) {
                                throw new RuntimeException("Conflicting injected file target $rel");
                            }
                            $p['file'] = $rel;
                            $p['definition'] = $this->relative($file);
                            $out[$rel][$id] = $p;
                            continue;
                        }
                        $p['definition'] = $this->relative($file);
                        if (isset($p['selector'])) {
                            $selection->rules[$id] = $p;
                            foreach (FileSelector::files($p['selector'], $this->root, $this->dirs, $excluded) as $rel) {
                                $paths[$rel][$id] = true;
                            }
                            continue;
                        }
                        $out[$this->relative($this->resolve($p))][$id] = $p;
                    }
                } catch (\Throwable $e) {
                    throw new RuntimeException("$file " . $e->getMessage(), 0, $e);
                }
            }
        }
        $selection->collect($paths, $this->target(...), $this->backup(...), $cache, $scan);
        return $out;
    }

    private function relative(string $path): string {
        return str_starts_with($path, $this->root . '/') ? substr($path, strlen($this->root) + 1) : $path;
    }

    private function prepareInjection(array $p, string $file, string $package): array {
        $template = str_replace('\\', '/', (string) ($p['template'] ?? ''));
        if ($template === '' || str_starts_with($template, '/') || preg_match('~^[A-Za-z]:~', $template)
            || preg_match('~(^|/)\.{1,2}(/|$)~', $template) || str_ends_with($template, '/')) {
            throw new RuntimeException("Invalid inject template $template");
        }
        $base = realpath(dirname($file));
        if (!$base || !is_dir($base))
            throw new RuntimeException("Invalid patch directory $file");
        $candidate = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $template);
        if (is_link($candidate))
            throw new RuntimeException("Unexpected link $candidate");
        $resolved = realpath($candidate);
        $baseNorm = str_replace('\\', '/', $base);
        $resolvedNorm = str_replace('\\', '/', $resolved ?: '');
        if (!$resolved || !is_file($resolved) || !is_readable($resolved)
            || !str_starts_with($resolvedNorm, $baseNorm . '/')) {
            throw new RuntimeException("Missing or disallowed template $template");
        }
        $content = Transaction::read($resolved);
        if ($content === null)
            throw new RuntimeException("Missing template $resolved");
        $p['template'] = $template;
        $p['templateHash'] = hash('xxh128', $content);
        $p['source'] = hash('xxh128', serialize([
            'inject', $p['package'] ?? $package, $p['target'] ?? 'InjectFile',
            $p['version'] ?? '1.0.0', $p['file'] ?? '', $template, $p['templateHash'],
            (bool) ($p['overwrite'] ?? false),
        ]));
        $p['_content'] = $content;
        return $p;
    }

    private function injectionEntry(array $p, string $id, string $rel, ?string $original, string $content): array {
        return [
            'id' => $id, 'package' => $p['package'], 'target' => 'InjectFile', 'member' => '*',
            'op' => 'InjectFile', 'version' => $p['version'], 'definition' => $p['definition'],
            'source' => $p['source'], 'file' => $rel, 'template' => $p['template'],
            'templateHash' => $p['templateHash'], 'overwrite' => (bool) ($p['overwrite'] ?? false),
            'index' => 0, 'original' => $original, 'code' => md5($content),
        ];
    }

    private function injectionBackup(?string $saved, string $originalHash): string {
        $data = json_decode($saved ?? '[]', true);
        if (!is_array($data) || !isset($data['inject']['bytes']) || !is_string($data['inject']['bytes'])) {
            throw new RuntimeException('Missing injection backup');
        }
        $bytes = base64_decode($data['inject']['bytes'], true);
        if ($bytes === false || md5($bytes) !== $originalHash) {
            throw new RuntimeException('Invalid injection backup');
        }
        return $bytes;
    }

    private function applyInjection(
        string $rel, string $path, string $side, string $mode, ?string $only,
        ?array $desired, ?array $installed, ?string $current, ?string $saved, ?array $fingerprint,
        array &$manifest, array &$changes, array &$hashes, array &$report, array &$counts
    ): void {
        if ($mode === 'verify' || $mode === 'rebuild') {
            if ($installed === null)
                throw new RuntimeException("Missing injection record $rel");
            if ($current === null)
                throw new RuntimeException("Missing injected file $rel");
            if (md5($current) !== ($installed['code'] ?? '')) {
                throw new RuntimeException("Modified injected file $rel");
            }
            if (($installed['original'] ?? null) !== null) {
                $this->injectionBackup($saved, $installed['original']);
            }
            $manifest[$rel] = [$installed['id'] . '#0' => $installed];
            if ($fingerprint !== null)
                $hashes[$rel] = $fingerprint;
            $report[$rel] = ['action' => 'unchanged', 'installed' => [$installed['id']], 'removed' => []];
            return;
        }

        if ($mode === 'revert') {
            if ($installed === null)
                throw new RuntimeException("Missing injection record $rel");
            if ($only !== null && $only !== $installed['id'] && $only !== $installed['package']) {
                $manifest[$rel] = [$installed['id'] . '#0' => $installed];
                if ($fingerprint !== null)
                    $hashes[$rel] = $fingerprint;
                $report[$rel] = ['action' => 'unchanged', 'installed' => [$installed['id']], 'removed' => []];
                return;
            }
            if ($current !== null && md5($current) !== ($installed['code'] ?? '')) {
                throw new RuntimeException("Modified injected file $rel");
            }
            $new = ($installed['original'] ?? null) === null
                ? null : $this->injectionBackup($saved, $installed['original']);
            $changed = $current !== $new;
            if ($changed)
                $changes[$path] = [$current, $new];
            if ($saved !== null)
                $changes[$side] = [$saved, null];
            $report[$rel] = [
                'action' => $changed ? 'update' : 'unchanged',
                'installed' => [], 'removed' => [$installed['id']],
            ];
            if ($changed)
                ++$counts['updated'];
            ++$counts['restored'];
            return;
        }

        if ($mode !== 'compile' && $mode !== 'status') {
            throw new RuntimeException("Unsupported injection mode $mode");
        }

        if ($desired === null) {
            if ($installed === null)
                throw new RuntimeException("Missing injection record $rel");
            if ($current !== null && md5($current) !== ($installed['code'] ?? '')) {
                throw new RuntimeException("Modified injected file $rel");
            }
            $new = null;
            if (($installed['original'] ?? null) !== null) {
                $new = $this->injectionBackup($saved, $installed['original']);
            }
            $changed = $current !== $new;
            if ($mode === 'compile') {
                if ($changed)
                    $changes[$path] = [$current, $new];
                if ($saved !== null)
                    $changes[$side] = [$saved, null];
                if ($changed)
                    ++$counts['updated'];
            }
            $report[$rel] = [
                'action' => $changed ? 'update' : 'unchanged',
                'installed' => [], 'removed' => [$installed['id']],
            ];
            if ($changed)
                ++$counts['compiled'];
            ++$counts['restored'];
            return;
        }

        if (!isset($desired['_content'], $desired['id'])) {
            throw new RuntimeException("Invalid injection definition $rel");
        }
        $content = $desired['_content'];
        $original = $installed['original'] ?? null;
        $writeBackup = false;
        if ($installed === null) {
            if ($current !== null) {
                if (empty($desired['overwrite']))
                    throw new RuntimeException("Target exists $rel");
                $original = md5($current);
                $writeBackup = true;
            }
        } elseif ($current !== null) {
            if (md5($current) !== ($installed['code'] ?? '')) {
                throw new RuntimeException("Modified injected file $rel");
            }
            if ($original !== null)
                $this->injectionBackup($saved, $original);
        } elseif ($original !== null) {
            throw new RuntimeException("Missing injected file $rel");
        }
        $entry = $this->injectionEntry($desired, $desired['id'], $rel, $original, $content);
        if ($writeBackup) {
            $encoded = self::json(['inject' => $entry + ['bytes' => base64_encode($current)]]);
            if ($mode === 'compile' && $saved !== $encoded)
                $changes[$side] = [$saved, $encoded];
        }
        $bytesChanged = $current !== $content;
        $metaChanged = $installed === null || $installed !== $entry;
        $action = ($bytesChanged || $metaChanged) ? 'update' : 'unchanged';
        if ($mode === 'compile' && $bytesChanged) {
            $changes[$path] = [$current, $content];
            ++$counts['updated'];
        }
        if ($action === 'update')
            ++$counts['compiled'];
        $sources = [$desired['id'] => [$desired['source'], $desired['definition']]];
        $hashes[$rel] = [md5($content), md5(serialize($sources))];
        $manifest[$rel] = [$desired['id'] . '#0' => $entry];
        $report[$rel] = [
            'action' => $action, 'installed' => [$desired['id']], 'removed' => [],
        ];
    }

    public function compile(bool $dryRun = false, bool $diff = false, ?CompileMode $mode = null): array {
        return $this->run('compile', null, $dryRun, $diff, $mode);
    }
    public function scan(?string $package = null): array {
        return $this->run('scan', $package, true);
    }
    public function status(): array {
        return $this->run('status', null, true);
    }
    public function verify(): array {
        return $this->run('verify', null, true);
    }
    public function revertAll(): array {
        return $this->run('revert');
    }
    public function revert(string $id): array {
        return $this->run('revert', $id);
    }
    public function rebuildIndex(): array {
        return $this->run('rebuild');
    }

    private static function json(array $value): string {
        return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    private function run(string $mode, ?string $only = null, bool $dry = false, bool $diff = false, ?CompileMode $build = null): array {
        if (!is_dir($this->state) && !@mkdir($this->state, 0700, true) && !is_dir($this->state))
            throw new RuntimeException('Cannot create state');
        $lock = fopen($this->state . '/lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX))
            throw new RuntimeException('Cannot lock');
        try {
            clearstatcache(true);
            $tx = new Transaction($this->state . '/transaction.json');
            if ($dry && file_exists($this->state . '/transaction.json'))
                throw new RuntimeException('Pending recovery, run compile');
            $pending = is_file($this->state . '/transaction.json');
            $tx->recover();
            clearstatcache(true);
            $index = $this->state . '/manifest.json';
            $raw = Transaction::read($index);
            $rebuild = $mode === 'rebuild';
            $installed = $fingerprints = [];
            if (!$rebuild && $raw !== null) {
                $previous = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                $installed = $previous['files'] ?? null;
                $fingerprints = $previous['fingerprints'] ?? [];
                if (!is_array($installed))
                    throw new RuntimeException('Invalid manifest');
            }
            if ($mode === 'installed')
                return $this->describeInstalled($installed);
            $cache = ($build || $this->resolver)
                ? new BuildCache($this->state, $this->config, $raw, $pending ? null : $build) : null;
            $packages = $this->resolver
                ? ($this->resolver)($cache, $mode, $this->describeInstalled($installed))
                : $this->config['packages'];
            $scan = $mode === 'scan';
            if ($scan && $only !== null) {
                if (!isset($packages[$only]))
                    throw new RuntimeException("Unknown package $only");
                $packages = [$only => $packages[$only]];
                $only = null;
            }
            $selection = new Selection;
            $desired = in_array($mode, ['compile', 'status', 'scan']) ? $this->definitions($packages, $cache, $selection, $scan) : [];
            $counts = ['compiled' => 0, 'skipped' => 0, 'updated' => 0, 'restored' => 0];
            $targets = $scan ? $selection->rows : $desired + $selection->rows + $installed;
            if (!$scan && ($raw === null || $rebuild)) {
                foreach ($this->config['sourceFiles'] ?? [] as $file) {
                    if (is_file("$this->root/$file"))
                        $targets[$file] ??= [];
                }
                foreach ($this->dirs as $dir)
                    foreach ($this->files($dir) as $path) {
                        $rel = $this->relative($path);
                        if (!str_ends_with($path, '.php'))
                            continue;
                        if (preg_match('~\/\*@ip:[a-f0-9]{16}\*\/|^[ \t]*// @patch version=~m', Transaction::read($path)) || is_file($this->backup($rel))) {
                            $targets[$rel] ??= [];
                        }
                    }
            }
            $manifest = $changes = $report = $hashes = [];
            ksort($targets);
            foreach ($targets as $rel => $_) {
                try {
                    $path = $this->target($rel, true);
                    if ($this->relative($path) !== $rel)
                        throw new RuntimeException("Invalid index path $rel");
                    $side = $this->backup($rel);
                    $desiredEntries = $desired[$rel] ?? [];
                    $installedEntries = $installed[$rel] ?? [];
                    $desiredInject = $installedInject = null;
                    foreach ($desiredEntries as $id => $entry) {
                        if (($entry['op'] ?? null) === 'InjectFile') {
                            if ($desiredInject !== null)
                                throw new RuntimeException("Conflicting injected file $rel");
                            $entry['id'] = $id;
                            $desiredInject = $entry;
                        }
                    }
                    foreach ($installedEntries as $entry) {
                        if (($entry['op'] ?? null) === 'InjectFile') {
                            if ($installedInject !== null)
                                throw new RuntimeException("Conflicting injected file $rel");
                            $installedInject = $entry;
                        }
                    }
                    if ($desiredInject !== null || $installedInject !== null) {
                        if (($desiredEntries && ($desiredInject === null || count($desiredEntries) !== 1))
                            || ($installedEntries && ($installedInject === null || count($installedEntries) !== 1))) {
                            throw new RuntimeException("Conflicting patches for injected file $rel");
                        }
                        $this->applyInjection(
                            $rel, $path, $side, $mode, $only,
                            $desiredInject, $installedInject,
                            Transaction::read($path), Transaction::read($side),
                            $fingerprints[$rel] ?? null,
                            $manifest, $changes, $hashes, $report, $counts
                        );
                        continue;
                    }
                    if (!file_exists($path)) {
                        $entries = $installed[$rel] ?? [];
                        $packages = array_column(array_merge($entries, $desired[$rel] ?? []), 'package');
                        $missing = new MissingTarget($rel, array_values(array_unique($packages)),
                            isset($installed[$rel]), isset($desired[$rel]), $mode);
                        if ($mode === 'revert' && $this->forceRevert)
                            throw new RuntimeException("Missing target $rel");
                        $action = ($this->missingTargetHandler ? ($this->missingTargetHandler)($missing) : MissingTargetAction::ERROR);
                        if ($action !== MissingTargetAction::SKIP && $action !== MissingTargetAction::FORGET) {
                            throw new RuntimeException("Missing target $rel");
                        }
                        $forget = $action === MissingTargetAction::FORGET;
                        if (!$forget && $entries) {
                            $manifest[$rel] = $entries;
                            if (isset($fingerprints[$rel]))
                                $hashes[$rel] = $fingerprints[$rel];
                        }
                        $report[$rel] = [
                            'action' => $forget ? 'forget' : 'skip',
                            'installed' => $forget ? [] : array_keys($entries),
                            'removed' => $forget ? array_keys($entries) : [],
                            'backupRetained' => is_file($side),
                        ];
                        continue;
                    }
                    $sources = [];
                    foreach ($desired[$rel] ?? [] as $id => $p)
                        $sources[$id] = [$p['source'], $p['definition']];
                    $rows = $selection->rows[$rel] ?? [];
                    $planHash = $rows ? hash('xxh128', serialize($rows)) : '';
                    foreach ($rows as $row) {
                        $id = $row['id'];
                        $rule = $selection->rules[$id];
                        $sources[$id] = [$rule['source'], $rule['definition'], $planHash];
                    }
                    ksort($sources);
                    if ($build && $cache->hit($path, $side, $sources) && isset($installed[$rel], $fingerprints[$rel])
                        && $sources && $fingerprints[$rel][1] === md5(serialize($sources))) {
                        $manifest[$rel] = $installed[$rel];
                        $hashes[$rel] = $fingerprints[$rel];
                        $report[$rel] = ['action' => 'cached', 'installed' => array_keys($installed[$rel]), 'removed' => []];
                        if ($rows)
                            InlineMarkers::countCached($rel, $installed[$rel], $selection->report);
                        ++$counts['skipped'];
                        continue;
                    }
                    $bytes = Transaction::read($path);
                    if ($bytes === null)
                        throw new RuntimeException("Target disappeared $rel");
                    $saved = Transaction::read($side);
                    if (str_ends_with($rel, '.json')) {
                        $backup = json_decode($saved ?? '[]', true, 512, JSON_THROW_ON_ERROR);
                        if ($mode === 'revert') {
                            $new = $backup ? base64_decode($backup['bytes'] ?? '', true) : $bytes;
                            if ($new === false)
                                throw new RuntimeException("Invalid JSON backup $rel");
                            $next = [];
                        } elseif (in_array($mode, ['rebuild', 'verify'], true)) {
                            $new = $bytes;
                            $next = $backup;
                        } else {
                            $active = $backup['entries'] ?? [];
                            if ($active && md5($bytes) !== ($backup['code'] ?? ''))
                                throw new RuntimeException("$rel: JSON target was modified");
                            [$new, $next] = \Isekai\Patcher\Compiler\JsonPatches::compile($bytes, $desired[$rel] ?? []);
                        }
                        if ($bytes !== $new)
                            $changes[$path] = [$bytes, $new];
                        $encoded = $next ? self::json($next) : null;
                        if ($saved !== $encoded && !in_array($mode, ['rebuild', 'verify'], true))
                            $changes[$side] = [$saved, $encoded];
                        if ($next)
                            $manifest[$rel] = $next['entries'];
                        $report[$rel] = ['action' => $bytes === $new ? 'unchanged' : 'update', 'installed' => array_keys($desired[$rel] ?? []), 'removed' => []];
                        if ($bytes !== $new)
                            ++$counts['updated'];
                        continue;
                    }
                    $backups = json_decode($saved ?? '[]', true, 512, JSON_THROW_ON_ERROR);
                    try {
                        [$plain, $found, $left] = Markers::restore($bytes, $backups, $only);
                    } catch (RuntimeException $e) {
                        throw new RuntimeException("$rel: " . $e->getMessage(), 0, $e);
                    }
                    if ($raw !== null && !$rebuild && ($installed[$rel] ?? []) !== $found) {
                        throw new RuntimeException("Index mismatch $rel");
                    }
                    if ($rows && hash('xxh128', $plain) !== $selection->originals[$rel]) {
                        throw new RuntimeException("Source changed during selection $rel");
                    }
                    $unchanged = !$scan && !$selection->rules && !$build && !($mode === 'status' && $this->resolver) && ($fingerprints[$rel] ?? null) === [md5($bytes), md5(serialize($sources))];
                    if (in_array($mode, ['compile', 'status']) && !$unchanged)
                        ++$counts['compiled'];
                    [$new, $next] = match ($mode) {
                        'rebuild', 'verify' => [$bytes, $backups],
                        'revert' => [$plain, $left],
                        default => $unchanged ? [$bytes, $backups] : (isset($desired[$rel])
                            ? (new Compiler($plain))->compile($desired[$rel], $rel, $selection->rules, $rows, $selection->report)
                            : Compiler::combine($plain, $rel, $selection->rules, $rows, $selection->report))
                    };
                    [, $active] = Markers::restore($new, $next);
                    if ($mode === 'revert' && $this->forceRevert && $bytes !== $new)
                        $tx->lint($path, $new);
                    if ($active)
                        $manifest[$rel] = $active;
                    if ($active && in_array($mode, ['compile', 'status'])) {
                        $hashes[$rel] = [md5($new), md5(serialize($sources))];
                    }
                    $encoded = $next ? self::json($next) : null;
                    if ($bytes !== $new)
                        $changes[$path] = [$bytes, $new];
                    if ($saved !== $encoded && !in_array($mode, ['rebuild', 'verify']))
                        $changes[$side] = [$saved, $encoded];
                    $report[$rel] = ['action' => $bytes === $new ? 'unchanged' : 'update',
                        'installed' => array_keys($active), 'removed' => array_keys(array_diff_key($found, $active))];
                    if ($bytes !== $new)
                        ++$counts['updated'];
                    if ($report[$rel]['removed'])
                        ++$counts['restored'];
                    if ($diff && $new !== $bytes) {
                        $report[$rel]['diff'] = (new Differ(new UnifiedDiffOutputBuilder))->diff($bytes, $new);
                    }
                } catch (\Throwable $error) {
                    if ($mode !== 'revert' || !$this->forceRevert)
                        throw $error;
                    unset($changes[$this->backup($rel)]);
                    if (isset($installed[$rel]))
                        $manifest[$rel] = $installed[$rel];
                    if (isset($fingerprints[$rel]))
                        $hashes[$rel] = $fingerprints[$rel];
                    $report[$rel] = ['action' => 'skip', 'error' => $error->getMessage(),
                        'installed' => array_keys($manifest[$rel] ?? []), 'removed' => []];
                }
            }
            $json = self::json(['files' => $manifest, 'fingerprints' => $hashes]);
            if ($raw !== $json && ($manifest || $raw !== null || $rebuild || $build))
                $changes[$index] = [$raw, $json];
            $extra = [];
            if ($cache) {
                $extra = ['definitions' => $cache->stats, 'targets' => $counts,
                    'fallbackToFull' => $build === CompileMode::FAST && !$cache->fast];
            }
            if ($selection->rules || $scan)
                $extra['expressions'] = $selection->report;
            if ($this->additionalChanges && !$scan) {
                foreach (($this->additionalChanges)() as $path => $change) {
                    if (isset($changes[$path]))
                        throw new RuntimeException("Conflicting changes to $path");
                    $changes[$path] = $change;
                }
            }
            if (!$dry) {
                if (!$build) {
                    foreach (['fast', 'discovery', 'selector'] as $name) {
                        $file = "$this->state/$name-cache.json";
                        if (is_file($file))
                            $changes[$file] = [Transaction::read($file), null];
                    }
                }
                $tx->commit($changes);
                if ($build) {
                    try {
                        $cache->save($json, $changes);
                    } catch (\Throwable $error) {
                        $extra['cacheWarning'] = $error->getMessage();
                        @unlink($this->state . '/fast-cache.json');
                    }
                }
            }
            return ['command' => $mode, 'files' => $report, 'dryRun' => $dry] + $extra;
        } finally {
            fclose($lock);
        }
    }

    private function backup(string $relative): string {
        $base = self::absolute($this->root, $this->config['backupDir'] ?? '.');
        return "$base/$relative.patch.json";
    }
}
