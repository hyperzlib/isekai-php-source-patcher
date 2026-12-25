<?php
namespace Isekai\Patcher\Attributes;

#[\Attribute(\Attribute::TARGET_CLASS)]
final class InjectFile {
    /**
     * Injects a complete template file into the target project.
     *
     * The template is copied directly to the destination path. The template path is resolved relative to the
     * directory containing the patch definition file. Existing unmanaged files are rejected unless overwrite is enabled.
     * 
     * @param string $path Destination path relative to the project root.
     * @param string $template Template path relative to the patch definition file directory.
     * @param string|null $id Optional explicit patch identifier.
     * @param string $version Patch version recorded in the manifest.
     * @param bool $overwrite Whether an existing target may be backed up and replaced.
     */
    public function __construct(
        public readonly string $path,
        public readonly string $template,
        public readonly ?string $id = null,
        public readonly string $version = '1.0.0',
        public readonly bool $overwrite = false,
    ) {}
}
