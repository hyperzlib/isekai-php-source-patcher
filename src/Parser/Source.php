<?php
namespace Isekai\Patcher\Parser;

use Isekai\Patcher\Attributes\AttributeRegistry;
use PhpParser\{Node, NodeFinder, NodeTraverser, ParserFactory};
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitor\NameResolver;
use RuntimeException;

class Source {
    public array $classes;
    public array $functions;
    private array $tokens;
    private array $statements;
    private NodeFinder $finder;

    public function __construct(public string $text) {
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $tree = $parser->parse($text);
        $this->tokens = $parser->getTokens();
        $tree = (new NodeTraverser(new NameResolver))->traverse($tree);
        $this->statements = $tree;
        $this->finder = new NodeFinder;
        $this->classes = $this->finder->findInstanceOf($tree, Stmt\Class_::class);
        $this->functions = $this->finder->findInstanceOf($tree, Stmt\Function_::class);
    }

    private static function isScriptMeta(Node $node): bool {
        return $node instanceof Stmt\Declare_
            || $node instanceof Stmt\Use_
            || $node instanceof Stmt\GroupUse;
    }

    private static function scriptPositionIn(array $statements): ?int {
        $end = null;
        foreach ($statements as $stmt) {
            if ($stmt instanceof Stmt\Nop) {
                continue;
            }
            if (self::isScriptMeta($stmt)) {
                $end = $stmt->getEndFilePos() + 1;
                continue;
            }
            if ($stmt instanceof Stmt\Namespace_) {
                $inner = self::scriptPositionIn($stmt->stmts ?? []);
                return $inner ?? $stmt->getEndFilePos();
            }
            return $stmt->getStartFilePos();
        }
        return $end;
    }

    public function scriptPosition(bool $beforeMeta): int {
        if ($beforeMeta) {
            foreach (\PhpToken::tokenize($this->text) as $token) {
                if ($token->id === T_OPEN_TAG) {
                    return $token->pos + strlen($token->text);
                }
            }
            throw new RuntimeException('Missing PHP open tag');
        }
        $position = self::scriptPositionIn($this->statements);
        return $position ?? strlen($this->text);
    }

    public function body(Stmt\ClassMethod|Stmt\Function_ $method): array {
        if ($method->stmts === null) {
            throw new RuntimeException("Abstract method $method->name");
        }
        for ($i = $method->name->getEndTokenPos(); $i < $method->getEndTokenPos(); $i++) {
            if ($this->tokens[$i]->is('{')) {
                return [$this->tokens[$i]->pos + 1, $method->getEndFilePos()];
            }
        }
        throw new RuntimeException("Missing method body");
    }

    public function slice(int $start, int $end): string {
        return substr($this->text, $start, $end - $start);
    }

    public function snippet(Node $node, bool $whole, bool $resolve = true): string {
        [$start, $end] = $whole
            ? [$node->getStartFilePos(), $node->getEndFilePos() + 1]
            : $this->body($node);
        $code = $this->slice($start, $end);
        if (!$resolve)
            return $code;
        $changes = [];
        foreach ($node->attrGroups as $group) {
            if (!$whole)
                break;
            $count = 0;
            foreach ($group->attrs as $attr) {
                $count += (int) AttributeRegistry::isPatcherAttribute((string) $attr->name);
            }
            if ($count && $count !== count($group->attrs)) {
                throw new RuntimeException('Separate patch and application attributes');
            }
            if ($count)
                $changes[$group->getStartFilePos()] = [$group->getEndFilePos() + 1, ''];
        }
        foreach ($this->finder->findInstanceOf($node, Node\Name::class) as $name) {
            $pos = $name->getStartFilePos();
            if ($pos < $start || $pos >= $end)
                continue;
            foreach ($changes as $at => [$to]) {
                if ($pos >= $at && $pos < $to)
                    continue 2;
            }
            if (strtolower((string) $name) === 'parent')
                throw new RuntimeException('Ambiguous parent reference');
            if ($name->isFullyQualified() && !$name->isSpecialClassName()) {
                $changes[$pos] = [$name->getEndFilePos() + 1, '\\' . $name];
            }
        }
        krsort($changes);
        foreach ($changes as $at => [$to, $value]) {
            $code = substr_replace($code, $value, $at - $start, $to - $at);
        }
        return $code;
    }
}
