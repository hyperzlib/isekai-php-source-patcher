<?php
namespace Isekai\Patcher\Selector;

use RuntimeException;

class FileSelector {
    private const NAME = '~^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*(?:\\\\[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)*$~D';

    private static function name(string $name): string {
        $name = ltrim($name, '\\');
        if (!preg_match(self::NAME, $name))
            throw new RuntimeException("Invalid PHP name $name");
        return $name;
    }

    private static function callback(string|array $value): string {
        $parts = is_array($value) ? $value : explode('::', $value);
        if (!array_is_list($parts) || !in_array(count($parts), [1, 2], true)
            || (is_array($value) && count($parts) !== 2) || str_contains($parts[1] ?? '', '\\')) {
            throw new RuntimeException('Invalid replacement callback');
        }
        return '\\' . implode('::', array_map(self::name(...), $parts));
    }

    public static function normalize(array $rule): array {
        if (isset($rule['functions'])) {
            $functions = [];
            foreach ($rule['functions'] as $key => $value) {
                $name = strtolower(self::name($key));
                if (isset($functions[$name]))
                    throw new RuntimeException("Duplicate function $key");
                $functions[$name] = self::callback($value);
            }
            if (!$functions)
                throw new RuntimeException('Empty function map');
            return compact('functions');
        }
        if (!$rule['names'] || !in_array($rule['unsupported'], ['error', 'skip'], true)) {
            throw new RuntimeException('Invalid constant rule');
        }
        $rule['names'] = array_map(self::name(...), $rule['names']);
        $enabled = false;
        foreach (['read', 'defined', 'constant', 'define'] as $op) {
            if (isset($rule[$op])) {
                $rule[$op] = self::callback($rule[$op]);
                $enabled = true;
            }
        }
        if (!$enabled)
            throw new RuntimeException('No constant operation');
        return $rule;
    }

    private static function glob(string $pattern): string {
        return '~^' . strtr(preg_quote(str_replace('\\', '/', $pattern), '~'), [
            '\*\*/' => '(?:.*/)?', '\*\*' => '.*', '\*' => '[^/]*', '\?' => '[^/]'
        ]) . '$~D';
    }

    private static function matches(string $pattern, string $text): bool {
        $result = @preg_match($pattern, $text);
        if ($result === false)
            throw new RuntimeException("Invalid filter $pattern: " . preg_last_error_msg());
        return (bool) $result;
    }

    private static function any(array $patterns, string $name): bool {
        foreach ($patterns as $regex)
            if (self::matches($regex, $name))
                return true;
        return false;
    }

    public static function files(array $s, string $root, array $dirs, array $excluded): iterable {
        if ((!$s['files'] && !$s['directories']) || !in_array($s['filterMode'], ['any', 'all'], true)) {
            throw new RuntimeException('Invalid file selector');
        }
        
        foreach ($s['regex'] as $pattern) {
            self::matches($pattern, '');
        }
        
        $include = array_map(self::glob(...), $s['include']);
        $exclude = array_map(self::glob(...), $s['exclude']);
        $queue = [];
        
        foreach ([true => $s['directories'], false => $s['files']] as $directory => $paths) {
            foreach ($paths as $path) {
                $path = str_replace('\\', '/', $path);
                if ($path === '' || preg_match('~^(?:/|[a-z]:)|(?:^|/)\.\.(?:/|$)~i', $path)) {
                    throw new RuntimeException("Invalid source path $path");
                }
                $full = "$root/$path";
                if (is_link($full))
                    throw new RuntimeException("Linked target $path");
                if (!file_exists($full) && !$s['required'] && is_readable(dirname($full))
                    && !in_array(basename($full), scandir(dirname($full)), true))
                    continue;
                $resolved = str_replace('\\', '/', realpath($full) ?: '');
                if (!$resolved || !is_readable($resolved) || (bool) $directory !== is_dir($resolved)
                    || !str_starts_with($resolved . '/', $root . '/')
                    || ($directory && !array_filter($dirs, fn($d) => str_starts_with($resolved . '/', $d . '/')))) {
                    throw new RuntimeException("Invalid or unreadable target $path");
                }
                $queue[] = $resolved;
            }
        }

        $seen = [];

        while ($queue) {
            $file = array_pop($queue);

            if (isset($seen[$file]) || is_link($file)) {
                continue;
            }

            foreach ($excluded as $base) {
                if (str_starts_with($file . '/', $base . '/')) {
                    continue 2;
                }
            }

            $seen[$file] = true;
            $relative = substr($file, strlen($root) + 1);
            
            if (self::any($exclude, $relative)) {
                continue;
            }

            if (is_dir($file)) {
                if (self::any($exclude, $relative . '/')) {
                    continue;
                }
                
                $entries = scandir($file);
                if ($entries === false) {
                    throw new RuntimeException("Cannot scan $file");
                }

                foreach ($entries as $name) {
                    if ($name === '.' || $name === '..') {
                        continue;
                    }

                    $child = "$file/$name";

                    if ($s['recursive'] || !is_dir($child)) {
                        $queue[] = $child;
                    }
                }
            } elseif (str_ends_with($file, '.php') && self::any($include, $relative)) {
                yield $relative;
            }
        }
    }

    public static function accepts(array $p, string $text): bool {
        $s = $p['selector'];
        $tests = [];
        foreach ($s['contains'] as $literal) {
            $tests[] = str_contains($text, $literal);
        }
        foreach ($s['regex'] as $pattern) {
            $tests[] = self::matches($pattern, $text);
        }
        if ($tests) {
            return $s['filterMode'] === 'all' ? !in_array(false, $tests, true) : in_array(true, $tests, true);
        }
        $rule = $p['rule'];
        foreach (array_keys($rule['functions'] ?? []) as $name) {
            if (stripos($text, basename(str_replace('\\', '/', $name))) !== false) {
                return true;
            }
        }
        foreach ($rule['names'] ?? [] as $name) {
            if (str_contains($text, basename(str_replace('\\', '/', $name)))) {
                return true;
            }
        }
        foreach (['define', 'defined', 'constant'] as $fn) {
            if (isset($rule[$fn]) && stripos($text, $fn) !== false) {
                return true;
            }
        }
        return false;
    }
}
