<?php
namespace Isekai\Patcher\Compiler;

use RuntimeException;

class InlineMarkers {
    public static function edits(string $text, string $path, array $rules, array $rows, array $members, array &$backups, array &$report): array {
        $edits = $indices = [];
        foreach ($rows as $row) {
            $a = $row['at'];
            $b = $row['end'];
            $block = null;

            foreach ($members as $member) {
                [$start, $end] = $member;
                // Code Block Patch First:
                // Expression replacements that overlap with the code block scope are directly skipped and a warning is logged.
                if ($start < $b && $end > $a) {
                    $block = $member[4] ?? null;
                    break;
                }
            }

            if ($block !== null) {
                $report['warnings'][] = [
                    'type' => 'expression_block_overlap',
                    'path' => $path,
                    'line' => $row['line'],
                    'symbol' => $row['symbol'],
                    'name' => $row['name'],
                    'id' => $row['id'],
                    'block' => $block,
                    'message' => 'Expression replacement skipped because it overlaps a code block patch',
                ];
                continue;
            }

            $id = $row['id'];
            $p = $rules[$id];
            $index = $indices[$id] ?? 0;
            $indices[$id] = $index + 1;
            $token = substr(hash('xxh128', "$path\0$id\0$index"), 0, 16);
            $key = "ip:$token";
            $original = substr($text, $a, $b - $a);
            $code = $row['replacement'];
            $info = array_intersect_key($p, array_flip(['package', 'definition', 'target', 'op', 'version', 'source']));
            // A slash followed immediately by the marker would start a line comment.
            $space = $a > 0 && $text[$a - 1] === '/' ? ' ' : '';
            $group = $row['call'] ? 'functions' : 'constants';
            $info += compact('id', 'index', 'space', 'group') + ['member' => $row['name'], 'symbol' => $row['symbol'],
                'line' => $row['line'], 'offset' => $a, 'length' => strlen($code),
                'original' => hash('xxh128', $original), 'code' => hash('xxh128', $code)];
            $backups[$key] = $info + ['bytes' => base64_encode($original), 'generated' => base64_encode($code)];
            $edits[] = [$a, $b, $space . "/*@$key*/" . $code, $p['priority'], $id];
            $name = $row['name'];
            $report[$group][$name] = ($report[$group][$name] ?? 0) + 1;
            $report['locations'][] = compact('path', 'id', 'name') + ['line' => $row['line'], 'symbol' => $row['symbol']];
        }
        
        if ($edits) {
            ++$report['matched'];
        }

        return $edits;
    }

    public static function countCached(string $path, array $entries, array &$report): void {
        $matched = false;
        foreach ($entries as $key => $entry) {
            if (!str_starts_with($key, 'ip:'))
                continue;
            $matched = true;
            $group = $entry['group'];
            $name = $entry['member'];
            $report[$group][$name] = ($report[$group][$name] ?? 0) + 1;
            $report['locations'][] = compact('path', 'name') + array_intersect_key($entry, array_flip(['id', 'line', 'symbol']));
        }
        
        if ($matched) {
            ++$report['matched'];
        }
    }

    public static function restore(string $text, array &$backups, ?string $only): array {
        $edits = $seen = $left = [];
        if (str_contains($text, '/*@ip:')) {
            foreach (\PhpToken::tokenize($text) as $t) {
                if ($t->id !== T_COMMENT || !preg_match('~^/\*@(ip:[a-f0-9]{16})\*/$~D', $t->text, $m))
                    continue;
                $key = $m[1];
                $info = $backups[$key] ?? throw new RuntimeException("Missing or duplicate inline backup $key");
                unset($backups[$key]);
                $old = base64_decode($info['bytes'] ?? '', true);
                $code = base64_decode($info['generated'] ?? '', true);
                $len = strlen($t->text);
                $pad = strlen($info['space'] ?? '');
                if ($pad && ($pad !== 1 || $text[$t->pos - 1] !== ' '))
                    throw new RuntimeException("Damaged spacing $key");
                if (!$old || !$code || hash('xxh128', $old) !== $info['original'] || hash('xxh128', $code) !== $info['code']
                    || strlen($code) !== $info['length'] || substr($text, $t->pos + $len, strlen($code)) !== $code) {
                    throw new RuntimeException("Modified inline patch $key");
                }
                if ($only !== null && $only !== $info['package'] && $only !== $info['id']) {
                    $left[$key] = $info;
                } else {
                    $edits[] = [$t->pos - $pad, $len + $pad + strlen($code), $old];
                }
                unset($info['bytes'], $info['generated']);
                $seen[$key] = $info;
            }
        }
        
        foreach (array_reverse($edits) as [$pos, $len, $old]) {
            $text = substr_replace($text, $old, $pos, $len);
        }

        return [$text, $seen, $left];
    }
}
