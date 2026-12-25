<?php
namespace Isekai\Patcher\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final class ReplaceConstant {
    /**
     * Rewrites selected constant reads and declarations across files matched by PatchFiles.
     *
     * Each callback option may be a function name, a "Class::method" string, or an array callable. The rewrite is
     * applied inline with expression markers so the original source can be restored.
     *
     * @param array<int, string> $names Constant names to rewrite.
     * @param string|array|null $read Replacement for constant reads. Defaults to defined/constant handling.
     * @param string|array|null $defined Replacement for defined() calls.
     * @param string|array|null $constant Replacement for constant() calls.
     * @param string|array|null $define Replacement for define() calls.
     * @param bool $dynamic Whether dynamic definition and lookup calls are also rewritten.
     * @param string $unsupported How to handle compile-time constant positions: "error" or "skip".
     * @param string|null $id Optional explicit rule identifier.
     */
    public function __construct(
        public readonly array $names,
        public readonly string|array|null $read = null,
        public readonly string|array|null $defined = null,
        public readonly string|array|null $constant = null,
        public readonly string|array|null $define = null,
        public readonly bool $dynamic = false,
        public readonly string $unsupported = 'error',
        public readonly ?string $id = null
    ) {}
}
