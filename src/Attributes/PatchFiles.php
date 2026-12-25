<?php
namespace Isekai\Patcher\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final class PatchFiles {
    /**
     * Selects multiple files for expression-level ReplaceConstant and ReplaceFunction rules.
     *
     * Selectors are evaluated relative to the project root. Include and exclude patterns use shell-like globs, where
     * a single asterisk matches one path segment and a double-star prefix matches zero or more directory segments.
     * 
     * @param array<int, string> $files Explicit files to include.
     * @param array<int, string> $directories Directories to scan.
     * @param array<int, string> $include Include glob patterns applied to relative paths.
     * @param array<int, string> $exclude Exclude glob patterns applied to relative paths.
     * @param array<int, string> $contains Literal substrings used for prefiltering file contents.
     * @param array<int, string> $regex Regular expressions used for prefiltering file contents.
     * @param string $filterMode Whether any or all prefilters must match: "any" or "all".
     * @param bool $recursive Whether directory selection descends into subdirectories.
     * @param bool $required Whether a missing selector path is an error.
     * @param string $version Patch version recorded for matching rules.
     * @param int|null $priority Optional priority override for generated edits.
     * @param bool $namespaceFallback Whether unqualified names in a namespace may fall back to global names.
     */
    public function __construct(
        public readonly array $files = [],
        public readonly array $directories = [],
        public readonly array $include = ['**/*.php'],
        public readonly array $exclude = [],
        public readonly array $contains = [],
        public readonly array $regex = [],
        public readonly string $filterMode = 'any',
        public readonly bool $recursive = true,
        public readonly bool $required = true,
        public readonly string $version = '1.0.0',
        public readonly ?int $priority = null,
        public readonly bool $namespaceFallback = true
    ) {}
}
