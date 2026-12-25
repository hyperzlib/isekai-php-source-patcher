<?php
namespace Isekai\Patcher\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final class ReplaceFunction {
    /**
     * Renames selected function calls across files matched by PatchFiles.
     *
     * Only the function name is replaced; arguments, whitespace, comments, and named arguments are preserved.
     *
     * @param array<string, string|array> $functions Map of original function names to replacement names or callables.
     * @param string|null $id Optional explicit rule identifier.
     */
    public function __construct(
        public readonly array $functions,
        public readonly ?string $id = null
    ) {}
}
