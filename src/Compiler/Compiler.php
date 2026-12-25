<?php
namespace Isekai\Patcher\Compiler;

use Isekai\Patcher\Parser\Source;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use RuntimeException;

class Compiler {
    private Source $src;
    private array $added = [];

    public function __construct(string $text) {
        $this->src = new Source($text);
    }

    private function tokens(string $text): array {
        $out = [];
        foreach (\PhpToken::tokenize('<?php ' . $text) as $token) {
            if (!$token->is([T_OPEN_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])) {
                $out[] = [$token->id, $token->text];
            }
        }
        return $out;
    }

    // Walk statement lists, excluding nested executable scopes.
    private function groups(Node $node): iterable {
        foreach ($node->getSubNodeNames() as $key) {
            $children = $node->$key;
            if (!is_array($children))
                $children = [$children];
            if ($key === 'stmts')
                yield [$node, $children];
            foreach ($children as $child) {
                if ($child instanceof Stmt && !$child instanceof Node\FunctionLike && !$child instanceof Stmt\ClassLike) {
                    yield from $this->groups($child);
                }
            }
        }
    }

    private function ranges(array $p): array {
        ['target' => $target, 'member' => $name, 'op' => $op, 'kind' => $kind] = $p;

        if (($p['targetKind'] ?? null) === 'file') {
            if ($op !== 'InsertBeforeScript') {
                throw new RuntimeException("Unsupported file patch operation $op on $target");
            }

            $position = $this->src->scriptPosition((bool) ($p['insertBeforeMeta'] ?? false));
            
            return [[$position, $position]];
        }
        if (($p['targetKind'] ?? null) === 'function') {
            $functions = array_filter(
                $this->src->functions,
                fn($f) => ltrim((string) ($f->namespacedName ?? $f->name), '\\') === $target
            );
            if (count($functions) !== 1) {
                throw new RuntimeException("Expected one function $target");
            }

            $member = reset($functions);

            if (in_array($op, ['Add', 'Remove'], true)) {
                throw new RuntimeException("Unsupported function patch operation $op on $target");
            }
        } else {
            $classes = array_filter($this->src->classes, fn($c) => (string) ($c->namespacedName ?? '') === $target);
            if (count($classes) !== 1) {
                throw new RuntimeException("Expected one class $target");
            }
            
            $class = reset($classes);

            foreach ($p['writableProperties'] ?? [] as $property) {
                $field = $class->getProperty($property);
                if ($class->isReadonly() || $field?->isStatic() || $field?->isReadonly()) {
                    throw new RuntimeException("Expected writable instance property $target::$property");
                }
                if (!$field) {
                    $promoted = false;
                    foreach ($class->getMethod('__construct')?->params ?? [] as $param) {
                        if ($param->isPromoted() && $param->var->name === $property) {
                            $promoted = !($param->flags & \PhpParser\Modifiers::READONLY);
                        }
                    }
                    if (!$promoted)
                        throw new RuntimeException("Missing writable property $target::$property");
                }
            }

            $member = match ($kind) {
                Stmt\ClassMethod::class => $class->getMethod($name),
                Stmt\Property::class => $class->getProperty($name),
                Stmt\ClassConst::class => $this->constant($class, $name)
            };

            if ($op === 'Add') {
                $key = "$target/$kind/" . ($kind === Stmt\ClassMethod::class ? strtolower($name) : $name);
                if ($member || isset($this->added[$key]))
                    throw new RuntimeException("Duplicate member $key");
                $this->added[$key] = true;
                $pos = $class->getEndFilePos();
                return [[$pos, $pos]];
            }
        }

        if (!$member) {
            throw new RuntimeException("Missing $target::$name");
        }

        if ($op === 'Remove' || $p['whole']) {
            if (count($member->props ?? $member->consts ?? [1]) !== 1) {
                throw new RuntimeException('Grouped declaration');
            }

            return [[$member->getStartFilePos(), $member->getEndFilePos() + 1]];
        }

        [$start, $end] = $this->src->body($member);

        if ($op === 'Replace') {
            return [[$start, $end]];
        }
        if ($op === 'HookBefore') {
            return [[$start, $start]];
        }

        $returns = $op === 'HookBeforeReturn';
        $needle = $this->tokens($p['match'] ?? '');
        if (!$returns && !$needle) {
            throw new RuntimeException("Missing match for $name");
        }

        $hits = [];
        foreach ($this->groups($member) as [$owner, $group]) {
            foreach ($group as $i => $stmt) {
                if ($returns && !$stmt instanceof Stmt\Return_) {
                    continue;
                }

                $a = $stmt->getStartFilePos();
                
                for ($j = $i; isset($group[$j]); $j++) {
                    $b = $group[$j]->getEndFilePos() + 1;
                    $tokens = $this->tokens($this->src->slice($a, $b));
                    
                    if (!$returns && count($tokens) < count($needle)) {
                        continue;
                    }
                    
                    if (!$returns && $tokens !== $needle) {
                        break;
                    }

                    // Preserve control flow for single-statement if/loop bodies.
                    $wrap = false;
                    if (count($group) === 1 && ($owner instanceof Stmt\If_ || $owner instanceof Stmt\ElseIf_
                        || $owner instanceof Stmt\Else_ || $owner instanceof Stmt\For_ || $owner instanceof Stmt\Foreach_
                        || $owner instanceof Stmt\While_ || $owner instanceof Stmt\Do_)) {
                        $head = $this->tokens($this->src->slice($owner->getStartFilePos(), $a));
                        $wrap = !in_array(end($head)[1], ['{', ':'], true);
                    }

                    $hits[] = $wrap ? [$a, $b, true] : match ($op) {
                        'InsertAfter' => [$b, $b],
                        'ReplaceCode' => [$a, $b],
                        default => [$a, $a]
                    };

                    break;
                }
            }
        }

        sort($hits);

        $index = $p['occurrence'] ?? ($returns ? 'all' : null);
        if (is_int($index) && isset($hits[$index - 1])) {
            return [$hits[$index - 1]];
        }
        if (!$hits || ($index !== 'all' && ($index !== null || count($hits) !== 1))) {
            throw new RuntimeException("$target::$name matched " . count($hits) . " locations");
        }

        return $hits;
    }

    private function constant(Stmt\Class_ $class, string $name): ?Stmt\ClassConst {
        foreach ($class->getConstants() as $decl) {
            foreach ($decl->consts as $item) {
                if ((string) $item->name === $name) {
                    return $decl;
                }
            }
        }
        return null;
    }

    public function compile(array $patches, string $path = "", array $rules = [], array $rows = [], array &$report = []): array {
        $text = $this->src->text;
        $eol = str_contains($text, "\r\n") ? "\r\n" : "\n";
        $edits = $backups = [];

        foreach ($patches as $id => $p) {
            foreach ($this->ranges($p) as $i => $range) {
                [$a, $b] = $range;
                $old = $this->src->slice($a, $b);
                $lineStart = strrpos("\n" . substr($text, 0, $a), "\n");
                $line = substr($text, $lineStart, $a - $lineStart);
                preg_match('/^[ \t]*/', $line, $m);
                $base = $m[0];
                $indent = $base;
                $unit = str_contains($base, "\t") || preg_match('/^\t/m', $text) ? "\t" : '    ';

                if (in_array($p['op'], ['Add', 'HookBefore', 'Replace'], true) && !($p['op'] === 'Replace' && $p['whole'])) {
                    $indent .= $unit;
                    if ($p['op'] !== 'Add' && preg_match('/^\R([ \t]+)\S/', substr($text, $a), $m)
                        && strlen($m[1]) > strlen($base))
                        $indent = $m[1];
                }

                $code = $p['code'];

                if ($range[2] ?? false) {
                    $body = match ($p['op']) {
                        'InsertAfter' => $old . "\n" . trim($code),
                        'ReplaceCode' => trim($code),
                        default => trim($code) . "\n" . $old
                    };
                    $code = "{\n" . $unit . str_replace("\n", "\n" . $unit, $body) . "\n}";
                }

                // Do not change whitespace or line endings inside literal strings.
                $literals = [];
                $protected = '';
                foreach (\PhpToken::tokenize('<?php ' . $code) as $token) {
                    if ($token->id === T_OPEN_TAG)
                        continue;
                    if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_START_HEREDOC, T_END_HEREDOC])) {
                        $key = "\0literal" . $token->pos . "\0";
                        $literals[$key] = $token->text;
                        $protected .= $key;
                    } else {
                        $protected .= $token->text;
                    }
                }

                $lines = preg_split('/\r\n|\r|\n/', trim($protected, "\r\n"));
                while ($lines && trim(end($lines)) === '') {
                    array_pop($lines);
                }
                while ($lines && trim($lines[0]) === '') {
                    array_shift($lines);
                }

                $width = PHP_INT_MAX;
                foreach ($lines as $l) {
                    if (trim($l) !== '') {
                        $width = min($width, strspn($l, " \t"));
                    }
                }

                $body = '';
                foreach ($lines as $l) {
                    $body .= (trim($l) === '' ? '' : $indent . substr($l, $width)) . $eol;
                }

                $body = strtr($body, $literals);
                $prefix = $line === $indent ? '' : $eol . $indent;
                $suffix = $eol . $base;
                
                if ($p['op'] === 'HookBefore' && preg_match('/^\R/', substr($text, $a))) {
                    $suffix = '';
                }

                $key = "$id#$i";
                $info = array_diff_key($p, array_flip(['code', 'match', 'kind', 'whole', 'occurrence']));
                $info += ['id' => $id, 'index' => $i, 'code' => md5($body), 'original' => md5($old),
                    'prefix' => base64_encode($prefix), 'suffix' => base64_encode($suffix)];
                $block = Markers::render($key, $info, $body, $indent, $eol);
                
                if ($a !== $b) {
                    $backups[$key] = $info + ['bytes' => base64_encode($old)];
                }

                $edits[] = [$a, $b, $block, $p['priority'], $id];
            }
        }

        return self::combine($text, $path, $rules, $rows, $report, $edits, $backups);
    }

    public static function combine(string $text, string $path, array $rules, array $rows, array &$report,
        array $edits = [], array $backups = []): array {
        $edits = array_merge($edits, InlineMarkers::edits($text, $path, $rules, $rows, $edits, $backups, $report));
        
        usort($edits, fn($x, $y) => [$x[0], $x[1], $x[3], $x[4]] <=> [$y[0], $y[1], $y[3], $y[4]]);
        
        $cursor = 0;
        $result = '';
        
        foreach ($edits as [$a, $b, $block, , $id]) {
            if ($a < $cursor) {
                throw new RuntimeException("Overlapping patch $id");
            }

            $result .= substr($text, $cursor, $a - $cursor) . $block;
            $cursor = $b;
        }

        return [$result . substr($text, $cursor), $backups];
    }
}
