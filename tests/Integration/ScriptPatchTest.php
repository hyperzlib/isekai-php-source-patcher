<?php

use Isekai\Patcher\PatchManager;
use PHPUnit\Framework\TestCase;

class ScriptPatchTest extends TestCase {
    private string $root;
    private string $file;
    private string $patch;
    private PatchManager $manager;

    protected function setUp(): void {
        $this->root = str_replace('\\', '/', sys_get_temp_dir()) . '/script-patch-' . bin2hex(random_bytes(6));
        foreach (['targets', 'patches'] as $dir)
            mkdir("$this->root/$dir", 0700, true);
        $this->file = "$this->root/targets/script.php";
        $this->patch = "$this->root/patches/ScriptPatch.php";
        $this->manager = new PatchManager(['root' => $this->root, 'sourceDirs' => ['targets'],
            'packages' => ['test' => ['directory' => 'patches']]]);
    }

    protected function tearDown(): void {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item)
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        rmdir($this->root);
    }

    private function patch(bool $beforeMeta): string {
        $meta = $beforeMeta ? 'insertBeforeMeta: true,' : '';
        return <<<PHP
<?php
namespace Patches;
use Isekai\Patcher\Attributes\{Patch,InsertBeforeScript};
#[Patch(file:'targets/script.php', kind:'file')]
class ScriptPatch {
    #[InsertBeforeScript($meta)]
    private function globals(): void {
        global \$wgA, \$wgB;
    }
}
PHP;
    }

    private function assertSyntaxValid(): void {
        $out = [];
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($this->file), $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
    }

    public function testInsertBeforeScriptPlacementAndRestore(): void {
        $source = <<<'PHP'
<?php
declare(strict_types=1);
namespace Demo;
use Foo\Bar;
use function strlen as len;

return 1;
PHP;
        file_put_contents($this->file, $source);
        file_put_contents($this->patch, $this->patch(false));
        $this->manager->compile();
        $patched = file_get_contents($this->file);
        $global = strpos($patched, 'global $wgA, $wgB;');
        self::assertIsInt($global);
        self::assertGreaterThan(strpos($patched, 'use function strlen as len;'), $global);
        self::assertLessThan(strpos($patched, 'return 1;'), $global);
        self::assertSyntaxValid();
        $this->manager->revertAll();
        self::assertSame($source, file_get_contents($this->file));
    }

    public function testInsertBeforeMetaPlacementAndRestore(): void {
        // insertBeforeMeta inserts right after <?php, so this mode cannot be used with namespace/declare files.
        $source = "<?php\nuse Foo\\Bar;\nuse function strlen as len;\n\nreturn 1;\n";
        file_put_contents($this->file, $source);
        file_put_contents($this->patch, $this->patch(true));
        $this->manager->compile();
        $patched = file_get_contents($this->file);
        self::assertStringStartsWith('<?php', $patched);
        $global = strpos($patched, 'global $wgA, $wgB;');
        self::assertIsInt($global);
        self::assertGreaterThan(strpos($patched, '<?php'), $global);
        self::assertLessThan(strpos($patched, 'use Foo\\Bar;'), $global);
        self::assertLessThan(strpos($patched, 'return 1;'), $global);
        self::assertSyntaxValid();
        $this->manager->revertAll();
        self::assertSame($source, file_get_contents($this->file));
    }
}
