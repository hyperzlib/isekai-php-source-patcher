<?php
namespace Isekai\Patcher\Attributes;

#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_PROPERTY | \Attribute::TARGET_CLASS_CONSTANT)]
final class HookBefore {
    /**
     * Inject at the beginning of the target method body.
     * 
     * The patch body is inlined into the target scope, so you can access method parameters by their names in target method.
     * 
     * @param string|null $method Target method name. Defaults to the patch method name.
     * @param string|null $id Optional explicit patch identifier.
     */
    public function __construct(
        public ?string $method = null,
        public ?string $id = null
    ) {}
}
