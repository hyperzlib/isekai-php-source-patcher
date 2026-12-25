<?php
namespace Isekai\Patcher\Attributes;

#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_PROPERTY | \Attribute::TARGET_CLASS_CONSTANT)]
final class Replace {
    /**
     * Replaces the target method body with the patch method body.
     *
     * By default the patch method name must match the target method name. Set signature to true to replace the complete
     * method declaration instead of only its body.
     * 
     * @param string|null $method Target method name. Defaults to the patch method name.
     * @param bool $signature Whether to copy the complete method signature and body.
     * @param string|null $id Optional explicit patch identifier.
     */
    public function __construct(
        public ?string $method = null,
        public bool $signature = false,
        public ?string $id = null
    ) {}
}
