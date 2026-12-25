<?php
namespace Isekai\Patcher\Selector;

use Isekai\Patcher\Compiler\{ExpressionCompiler, Markers};
use Isekai\Patcher\Storage\{BuildCache, Transaction};
use RuntimeException;

class Selection {
    public array $rules = [];
    public array $rows = [];
    public array $report = ['scanned' => 0, 'prefiltered' => 0, 'parsed' => 0, 'cached' => 0, 'matched' => 0,
        'constants' => [], 'functions' => [], 'issues' => [], 'warnings' => [], 'locations' => []];
    private array $plans = [];
    public array $originals = [];
    private array $symbols = [];

    public function collect(array $paths, callable $target, callable $backup, ?BuildCache $cache, bool $scan): void {
        uksort($this->rules, fn($a, $b) => [$this->rules[$a]['priority'], $a] <=> [$this->rules[$b]['priority'], $b]);
        foreach ($paths as $rel => $ids) {
            ++$this->report['scanned'];
            $path = $target($rel);
            $side = $backup($rel);
            $rules = array_intersect_key($this->rules, $ids);
            $key = hash('xxh128', serialize($rules));
            try {
                $plan = $cache?->selector($path, $side, $key);
                if ($plan !== null) {
                    ++$this->report['cached'];
                } else {
                    $bytes = $text = Transaction::read($path) ?? throw new RuntimeException("Missing source $path");
                    $saved = Transaction::read($side);
                    if ($saved !== null || str_contains($text, '// @patch version=') || str_contains($text, '/*@ip:')) {
                        [$text] = Markers::restore($text, json_decode($saved ?? '[]', true, 512, JSON_THROW_ON_ERROR));
                    }
                    $accepted = array_filter($rules, fn($rule) => FileSelector::accepts($rule, $text));
                    $plan = [[], [], false];
                    if ($accepted) {
                        ++$this->report['parsed'];
                        $plan = ExpressionCompiler::analyze($text, $accepted);
                        $plan[] = true;
                        if ($this->report['parsed'] % 16 === 0)
                            gc_collect_cycles();
                    }
                    if ($plan[1])
                        $plan[3] = hash('xxh128', $text);
                    if (!$scan)
                        $cache?->rememberSelector($path, $key, $plan, $bytes, $saved);
                }
                
                if ($plan[2]) {
                    ++$this->report['prefiltered'];
                }

                $this->symbols += $plan[0];
                if ($plan[1]) {
                    $this->plans[$rel] = $plan[1];
                    $this->originals[$rel] = $plan[3];
                }
            } catch (\Throwable $e) {
                throw new RuntimeException("$rel: " . $e->getMessage(), 0, $e);
            }
        }
        foreach ($this->plans as $rel => $matches) {
            $rows = ExpressionCompiler::resolve($rel, $matches, $this->rules, $this->symbols, $this->report, $scan);
            if ($rows) {
                $this->rows[$rel] = $rows;
            }
        }
    }
}
