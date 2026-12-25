<?php
namespace Isekai\Patcher\Parser;

use Isekai\Patcher\Attributes\{AttributeRegistry, InjectFile, PatchFiles};
use PhpParser\{ConstExprEvaluator, Node};
use PhpParser\Node\Stmt;
use RuntimeException;

class Definitions {
    public function __construct(private ?\Closure $methodGenerator = null) {
    }

    private function attributes(Node $node): array {
        $found = [];
        foreach ($node->attrGroups ?? [] as $group) {
            foreach ($group->attrs as $attr) {
                $type = AttributeRegistry::resolve((string) $attr->name);
                if ($type === null) {
                    continue;
                }

                $args = [];
                foreach ($attr->args as $arg) {
                    $v = $arg->value;
                    $value = $v instanceof Node\Expr\ClassConstFetch && (string) $v->name === 'class'
                        ? (string) $v->class : (new ConstExprEvaluator(static function ($expr) {
                            if ($expr instanceof Node\Expr\ClassConstFetch && (string) $expr->name === 'class'
                                && $expr->class instanceof Node\Name)
                                return (string) $expr->class;
                            throw new RuntimeException('Expected a literal attribute argument');
                        }))->evaluateDirectly($v);
                    if ($arg->name)
                        $args[(string) $arg->name] = $value;
                    else
                        $args[] = $value;
                }
                $found[] = new $type(...$args);
            }
        }
        return $found;
    }

    private function attribute(Node $node): ?object {
        $attrs = $this->attributes($node);
        if (count($attrs) > 1)
            throw new RuntimeException('Use one patch attribute per member');
        return $attrs[0] ?? null;
    }

    public static function member(Node $node): string {
        return match (true) {
            $node instanceof Stmt\ClassMethod => (string) $node->name,
            $node instanceof Stmt\Property && count($node->props) === 1 => (string) $node->props[0]->name,
            $node instanceof Stmt\ClassConst && count($node->consts) === 1 => (string) $node->consts[0]->name,
            default => throw new RuntimeException('Expected a single class member')
        };
    }

    public function read(string $path, string $package, int $priority): iterable {
        $text = file_get_contents($path);
        if ($text === false || !str_contains($text, '<?php'))
            throw new RuntimeException("Invalid PHP $path");
        $source = new Source($text);
        foreach ($source->classes as $class) {
            $attrs = $this->attributes($class);
            $injections = array_filter($attrs, fn($a) => $a instanceof InjectFile);
            if ($injections) {
                if (count($attrs) !== 1 || count($injections) !== 1) {
                    throw new RuntimeException('InjectFile must be the only class attribute');
                }
                $attr = reset($injections);
                $target = (string) $class->namespacedName;
                $path = str_replace('\\', '/', (string) $attr->path);
                $template = str_replace('\\', '/', (string) $attr->template);
                foreach (['path' => $path, 'template' => $template] as $field => $value) {
                    if ($value === '' || str_starts_with($value, '/') || preg_match('~^[A-Za-z]:~', $value)
                        || preg_match('~(^|/)\.{1,2}(/|$)~', $value) || str_ends_with($value, '/')) {
                        throw new RuntimeException("Invalid inject $field $value");
                    }
                }
                if (!str_ends_with($path, '.php') && !str_ends_with($path, '.json')) {
                    throw new RuntimeException("Missing generated PHP or JSON file for injection in $path");
                }
                $id = $attr->id ?? "$package.$target";
                $data = [
                    'package' => $package, 'target' => 'InjectFile', 'op' => 'InjectFile', 'member' => '*',
                    'match' => null, 'whole' => false, 'code' => null,
                    'priority' => $priority, 'version' => $attr->version, 'occurrence' => null,
                    'kind' => null, 'file' => $path, 'targetKind' => 'inject',
                    'template' => $template, 'overwrite' => (bool) $attr->overwrite,
                ];
                $data['source'] = hash('xxh128', serialize([
                    'inject', $package, $target, $path, $template, $attr->version, (bool) $attr->overwrite,
                ]));
                yield $id => $data;
                continue;
            }
            $selectors = array_filter($attrs, fn($a) => $a instanceof PatchFiles);
            if ($selectors) {
                if (count($selectors) !== 1 || count($attrs) < 2)
                    throw new RuntimeException('Expected one selector and operations');
                $selector = (array) reset($selectors);
                $target = (string) $class->namespacedName;
                $numbers = [];
                foreach (array_diff_key($attrs, $selectors) as $attr) {
                    $op = (new \ReflectionClass($attr))->getShortName();
                    if (!in_array($op, ['ReplaceFunction', 'ReplaceConstant'], true))
                        throw new RuntimeException("Invalid file operation $op");
                    $numbers[$op] = ($numbers[$op] ?? 0) + 1;
                    $id = $attr->id ?? "$package.$target.$op." . $numbers[$op];
                    $rule = \Isekai\Patcher\Selector\FileSelector::normalize((array) $attr);
                    $data = compact('package', 'target', 'op', 'selector', 'rule') + [
                        'priority' => $selector['priority'] ?? $priority, 'version' => $selector['version'], 'member' => '*'
                    ];
                    yield $id => $data + ['source' => hash('xxh128', serialize($data))];
                }
                continue;
            }
            if (count($attrs) > 1 || ($attrs && !$attrs[0] instanceof \Isekai\Patcher\Attributes\Patch)) {
                throw new RuntimeException('Missing PatchFiles or invalid class attributes');
            }
            $patch = $attrs[0] ?? null;
            if (!$patch instanceof \Isekai\Patcher\Attributes\Patch)
                continue;
            if ($patch->kind !== null && !in_array($patch->kind, ['function', 'file'], true)) {
                throw new RuntimeException("Unknown patch kind {$patch->kind} in $path");
            }
            $isFile = $patch->kind === 'file';
            if ($isFile) {
                if (!$patch->file || !str_ends_with($patch->file, '.php')) {
                    throw new RuntimeException("Missing PHP file for file patch in $path");
                }
                $target = ltrim($patch->target ?? $patch->file, '\\');
            } else {
                $target = ltrim($patch->target ?? (string) $class->extends, '\\');
                if (!$target)
                    throw new RuntimeException("Missing target in $path");
            }
            if (!$isFile && $this->methodGenerator) {
                foreach (($this->methodGenerator)($class) as $member => $method) {
                    $id = "$package.$class->namespacedName.$member";
                    $data = [
                        'package' => $package, 'target' => $target, 'op' => 'Add', 'member' => $member,
                        'match' => null, 'whole' => true, 'code' => $method['code'],
                        'writableProperties' => $method['writableProperties'] ?? [],
                        'priority' => $patch->priority ?? $priority, 'version' => $patch->version,
                        'occurrence' => null, 'kind' => Stmt\ClassMethod::class, 'file' => $patch->file,
                    ];
                    if ($patch->kind !== null)
                        $data['targetKind'] = $patch->kind;
                    $data['source'] = md5(serialize($data));
                    yield $id => $data + ['definition' => $path];
                }
            }
            $anchors = [];
            foreach ($class->getMethods() as $method) {
                if ($this->attribute($method) instanceof \Isekai\Patcher\Attributes\MatchCode) {
                    $anchors[(string) $method->name] = $source->snippet($method, false, false);
                }
            }
            foreach ($class->stmts as $node) {
                $attr = $this->attribute($node);
                if (!$attr)
                    continue;
                $op = (new \ReflectionClass($attr))->getShortName();
                if ($op === 'MatchCode')
                    continue;
                if ($isFile && $op !== 'InsertBeforeScript') {
                    throw new RuntimeException("Invalid file operation $op");
                }
                if (!$isFile && $op === 'InsertBeforeScript') {
                    throw new RuntimeException("InsertBeforeScript requires a file patch");
                }
                $name = self::member($node);
                $id = $attr->id ?? "$package.$class->namespacedName.$name";
                $member = $attr->method ?? $name;
                $match = isset($attr->matchMethod)
                    ? ($anchors[$attr->matchMethod] ?? throw new RuntimeException("Unknown anchor $id"))
                    : ($attr->match ?? null);
                $whole = $op === 'Add' || ($attr->signature ?? false);
                if ($whole && $member !== $name)
                    throw new RuntimeException("Signature name mismatch $id");
                $code = $op === 'Remove' ? '' : $source->snippet($node, $whole);
                $data = compact('package', 'target', 'op', 'member', 'match', 'whole', 'code') + [
                    'priority' => $patch->priority ?? $priority, 'version' => $patch->version,
                    'occurrence' => $attr->occurrence ?? null, 'kind' => $node::class,
                    'file' => $patch->file, 'definition' => $path
                ];
                if ($op === 'InsertBeforeScript') {
                    $data['insertBeforeMeta'] = (bool) $attr->insertBeforeMeta;
                }
                if ($patch->kind !== null)
                    $data['targetKind'] = $patch->kind;
                $data['source'] = md5(serialize(['1', array_diff_key($data, ['definition' => true]), $attr, $source->slice($node->getStartFilePos(), $node->getEndFilePos() + 1)]));
                yield $id => $data;
            }
        }
    }
}
