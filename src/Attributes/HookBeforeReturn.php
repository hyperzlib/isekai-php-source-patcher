<?php
namespace Isekai\Patcher\Attributes;

#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_PROPERTY | \Attribute::TARGET_CLASS_CONSTANT)]
final class HookBeforeReturn {
    /**
     * Inserts the patch method body before every explicit return in the target method.
     *
     * Nested functions and closures are excluded from the insertion.
     *
     * @param string|null $method Target method name. Defaults to the patch method name.
     * @param string|null $id Optional explicit patch identifier.
     */
    public function __construct(
        public ?string $method = null,
        public ?string $id = null
    ) {}
}
