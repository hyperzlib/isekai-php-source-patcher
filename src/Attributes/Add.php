<?php
namespace Isekai\Patcher\Attributes;

#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_PROPERTY | \Attribute::TARGET_CLASS_CONSTANT)]
final class Add {
    /**
     * Add declaration into the target class
     * 
     * The annotated method, property, or class constant is copied as a whole.
     * 
     * @param string|null $id Optional explicit patch identifier. Defaults to the package, patch class, and member name.
     */
    public function __construct(
        public ?string $id = null
    ) {}
}
