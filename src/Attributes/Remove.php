<?php
namespace Isekai\Patcher\Attributes;

#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_PROPERTY | \Attribute::TARGET_CLASS_CONSTANT)]
final class Remove {
    /**
     * Removes a method, property, or class constant from the target class.
     *
     * The patch member declaration acts as a placeholder that identifies the member type and name to remove.
     * 
     * @param string|null $method Target member name. Defaults to the patch member name.
     * @param string|null $id Optional explicit patch identifier.
     */
    public function __construct(
        public ?string $method = null,
        public ?string $id = null
    ) {}
}
