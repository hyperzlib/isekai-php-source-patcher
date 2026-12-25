<?php
namespace Demo;
use Example\Page;
use Isekai\Patcher\Attributes\{Patch, Replace, Add, InsertBefore};
use function strtoupper as upper;

/**
 * @mixin Page
 */
#[Patch(version: '1.0.0')]
class PagePatch extends Page
{
    #[InsertBefore('parseTitle', match: 'return $ret;')]
    private function title(string $request, string &$ret): void
    {
        $ret = upper($ret);
    }

    #[Replace('version')]
    public function version(): int
    {
        return 1;
    }

    #[Add]
    public const ENABLED = true;
}
