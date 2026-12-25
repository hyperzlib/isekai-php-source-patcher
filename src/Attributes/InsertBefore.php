<?php
namespace Isekai\Patcher\Attributes;

#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_PROPERTY | \Attribute::TARGET_CLASS_CONSTANT)]
final class InsertBefore {
    /**
     * Inserts the patch method body before a statement matching the given code or anchor method.
     *
     * Matching ignores ordinary whitespace and comments while preserving literal values.
     *
     * @param string|null $method Target method name. Defaults to the patch method name.
     * @param string|null $match Exact statement code to match.
     * @param string|null $matchMethod Name of a MatchCode method on the patch class to use as the match source.
     * @param int|string|null $occurrence One-based match index, "all", or null to require a unique match.
     * @param string|null $id Optional explicit patch identifier.
     */
    public function __construct(
        public ?string $method = null,
        public ?string $match = null,
        public ?string $matchMethod = null,
        public int|string|null $occurrence = null,
        public ?string $id = null
    ) {}
}
