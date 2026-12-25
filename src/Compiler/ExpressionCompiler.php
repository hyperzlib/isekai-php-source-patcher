<?php
namespace Isekai\Patcher\Compiler;

use PhpParser\{Node, NodeTraverser, NodeVisitorAbstract, ParserFactory};
use PhpParser\Node\{Expr, Stmt, Scalar};
use PhpParser\NodeVisitor\NameResolver;
use RuntimeException;

/** Collect source spans first. Resolve namespace fallback after all files have been visited. */
class ExpressionCompiler extends NodeVisitorAbstract {
    private array $contexts = [];
    private array $symbols = [];
    private array $matches = [];

    private function __construct(private array $rules) { }

    public static function analyze(string $source, array $rules): array {
        static $parser;
        $parser ??= (new ParserFactory)->createForNewestSupportedVersion();
        $tree = $parser->parse($source);
        $visitor = new self($rules);
        (new NodeTraverser(new NameResolver(null, ['replaceNodes' => false]), $visitor))->traverse($tree);
        return [$visitor->symbols, $visitor->matches];
    }

    public function enterNode(Node $node) {
        $context = end($this->contexts) ?: '';
        if ($node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
            $context = '';
        }
        if ($node instanceof Stmt\ClassConst || $node instanceof Stmt\Const_ ||
            $node instanceof Stmt\Property || $node instanceof Node\Param ||
            $node instanceof Node\Attribute || $node instanceof Stmt\EnumCase ||
            $node instanceof Stmt\Static_ || $node instanceof Stmt\Declare_) {
            $context = $node->getType();
        }
        $this->contexts[] = $context;
        if ($node instanceof Stmt\Const_) {
            foreach ($node->consts as $decl)
                $this->symbols['c:' . $decl->namespacedName] = true;
        }
        if ($node instanceof Stmt\Function_)
            $this->symbols['f:' . strtolower((string) $node->namespacedName)] = true;
        $call = $node instanceof Expr\FuncCall;
        if ((!$call && !$node instanceof Expr\ConstFetch) || !$node->name instanceof Node\Name)
            return;
        $n = $node->name;
        $name = (string) ($n->getAttribute('resolvedName') ?? $n);
        $local = (string) $n->getAttribute('namespacedName');
        if ($call) {
            $name = strtolower($name);
            $local = strtolower($local);
        }
        $local = $local && $local !== $name ? ($call ? 'f:' : 'c:') . $local : '';
        $at = $n->getStartFilePos();
        $end = $n->getEndFilePos() + 1;
        $line = $n->getStartLine();
        if ($call && $name === 'define' && ($node->args[0]->value ?? null) instanceof Scalar\String_
            && str_contains($node->args[0]->value->value, '\\')) {
            $this->symbols['c:' . $node->args[0]->value->value] = true;
        }
        foreach ($this->rules as $id => $patch) {
            $rule = $patch['rule'];
            $warning = '';
            $specific = false;
            $symbol = $name;
            if (!$call) {
                if (!isset($rule['read']) || !in_array($name, $rule['names'], true))
                    continue;
                $replacement = $rule['read'] . '(' . var_export($name, true) . ')';
            } elseif (isset($rule['functions'][$name])) {
                $replacement = $rule['functions'][$name];
            } elseif (in_array($name, ['define', 'constant', 'defined'], true) && isset($rule[$name])) {
                $specific = true;
                $value = null;
                foreach (($node->isFirstClassCallable() ? [] : $node->getArgs()) as $index => $arg) {
                    if ($arg->name ? (string) $arg->name === ($name === 'constant' ? 'name' : 'constant_name') : $index === 0) {
                        $value = $arg->value;
                        break;
                    }
                }
                if ($value instanceof Scalar\String_) {
                    $symbol = ltrim($value->value, '\\');
                    if (!in_array($symbol, $rule['names'], true))
                        continue;
                } elseif (!$rule['dynamic']) {
                    $warning = 'dynamic';
                }
                $replacement = $rule[$name];
            } else
                continue;
            $this->matches[$at][] = compact('id', 'at', 'end', 'line', 'symbol', 'name', 'local', 'context',
                'replacement', 'warning', 'specific', 'call');
        }
    }

    public function leaveNode(Node $node) {
        array_pop($this->contexts);
    }

    public static function resolve(string $path, array $matches, array $rules, array $symbols, array &$report, bool $scan): array {
        $edits = [];
        foreach ($matches as $choices) {
            $selected = [];
            $specific = array_filter($choices, fn($r) => $r['specific'] && !$r['warning']);
            if ($specific) {
                $choices = $specific;
            }
            foreach ($choices as $row) {
                $p = $rules[$row['id']];
                $issue = $row['warning'];
                if ($row['local'] && (!$p['selector']['namespaceFallback'] || isset($symbols[$row['local']]))) {
                    $issue = 'namespace';
                } elseif ($row['context'] && !$issue) {
                    $issue = 'unsupported';
                    if (!$scan && ($p['rule']['unsupported'] ?? 'error') === 'error') {
                        throw new RuntimeException("$path:{$row['line']} unsupported {$row['context']} {$row['symbol']}");
                    }
                }
                if ($issue) {
                    $report['issues'][] = compact('path', 'issue') + array_intersect_key($row,
                        array_flip(['line', 'symbol', 'name', 'id', 'context', 'local']));
                    continue;
                }
                $rank = (int) $row['specific'];
                if (isset($selected[$rank]) && $selected[$rank]['replacement'] !== $row['replacement']) {
                    throw new RuntimeException("$path:{$row['line']} conflicting mappings {$selected[$rank]['id']} and {$row['id']}");
                }
                $selected[$rank] ??= $row;
            }
            if ($selected)
                $edits[] = $selected[1] ?? $selected[0];
        }
        return $edits;
    }
}
