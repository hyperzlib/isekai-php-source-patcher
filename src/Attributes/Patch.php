<?php
namespace Isekai\Patcher\Attributes;

#[\Attribute(\Attribute::TARGET_CLASS)]
final class Patch {
    /**
     * Declares the target class, function, or file for a patch definition.
     *
     * For member patches the target defaults to the parent class of the patch class. File patches use kind "file" and
     * require InsertBeforeScript as their operation.
     * 
     * @param string|null $target Target class or function name. Defaults to the extended class or the file name.
     * @param string|null $file Source file path relative to the project root.
     * @param string $version Patch version used in markers and manifests.
     * @param int|null $priority Optional priority override for ordering inserted blocks.
     * @param string|null $kind Target kind: null for classes, "function" for functions, or "file" for file patches.
     */
    public function __construct(
        public ?string $target = null,
        public ?string $file = null,
        public string $version = "1.0.0",
        public ?int $priority = null,
        public ?string $kind = null
    ) {}
}
