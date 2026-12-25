<?php
namespace Isekai\Patcher;

class MissingTarget {
    /** @param list<string> $packages */
    public function __construct(
        public readonly string $relativePath,
        public readonly array $packages,
        public readonly bool $installed,
        public readonly bool $declared,
        public readonly string $command
    ) {}
}
