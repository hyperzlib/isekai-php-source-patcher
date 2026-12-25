<?php
namespace Isekai\Patcher\Attributes;

#[\Attribute(\Attribute::TARGET_METHOD)]
final class InsertBeforeScript {
    /**
     * Inserts the patch method body into a target file selected by a file-level Patch.
     *
     * By default the code is inserted after top-level declare, namespace, and use declarations and before the first
     * executable statement. Set insertBeforeMeta to true to insert immediately after the PHP open tag.
     * 
     * @param bool $insertBeforeMeta Insert immediately after the PHP open tag, before declare/namespace/use.
     * @param string|null $id Optional explicit patch identifier.
     */
    public function __construct(
        public bool $insertBeforeMeta = false,
        public ?string $id = null
    ) {}
}
