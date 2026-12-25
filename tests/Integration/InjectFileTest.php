<?php

use Isekai\Patcher\PatchManager;
use PHPUnit\Framework\TestCase;

class InjectFileTest extends TestCase {
    private string $root;
    private PatchManager $manager;

    protected function setUp(): void {
        $this->root = str_replace('\\', '/', sys_get_temp_dir()) . '/inject-file-' . bin2hex(random_bytes(6));
        foreach (['includes', 'patches/resources'] as $dir)
            mkdir("$this->root/$dir", 0700, true);
        $this->writeTemplate("<?php\nfunction compat_value(): int { return 1; }\n");
        file_put_contents("$this->root/patches/CompatPatch.php", $this->patch());
        $this->manager = new PatchManager([
            'root' => $this->root,
            'sourceDirs' => ['includes'],
            'packages' => ['test' => ['directory' => 'patches']],
        ]);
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

    private function writeTemplate(string $content): void {
        file_put_contents("$this->root/patches/resources/compat.php.tpl", $content);
    }

    private function patch(bool $overwrite = false): string {
        $flag = $overwrite ? 'true' : 'false';
        return <<<PHP
<?php
namespace Patches;
use Isekai\Patcher\Attributes\InjectFile;
#[InjectFile(path:'includes/Compat.php', template:'resources/compat.php.tpl', overwrite:$flag)]
final class CompatPatch {}
PHP;
    }

    public function testCreateUpdateVerifyAndRevert(): void {
        $target = "$this->root/includes/Compat.php";
        $m = $this->manager;
        $this->assertFileDoesNotExist($target);
        $result = $m->compile();
        $this->assertSame('update', $result['files']['includes/Compat.php']['action']);
        $this->assertSame("<?php\nfunction compat_value(): int { return 1; }\n", file_get_contents($target));
        $this->assertSame('unchanged', $m->compile()['files']['includes/Compat.php']['action']);
        $this->assertSame('unchanged', $m->status()['files']['includes/Compat.php']['action']);
        $m->verify();
        $this->writeTemplate("<?php\nfunction compat_value(): int { return 2; }\n");
        $this->assertSame('update', $m->status()['files']['includes/Compat.php']['action']);
        $this->assertSame('update', $m->compile()['files']['includes/Compat.php']['action']);
        $this->assertStringContainsString('return 2;', file_get_contents($target));
        $installed = $m->getInstalledPatches();
        $this->assertCount(1, $installed);
        $this->assertSame('InjectFile', reset($installed)['operation']);
        $m->verify();
        $m->revertAll();
        $this->assertFileDoesNotExist($target);
        $this->assertSame([], $m->getInstalledPatches());
    }

    public function testExistingTargetRequiresOverwriteAndRestoresOriginal(): void {
        $target = "$this->root/includes/Compat.php";
        $original = "<?php\nfunction original(): int { return 9; }\n";
        file_put_contents($target, $original);
        try {
            $this->manager->compile();
            $this->fail('Existing target must be rejected');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Target exists', $e->getMessage());
        }
        $this->assertSame($original, file_get_contents($target));
        file_put_contents("$this->root/patches/CompatPatch.php", $this->patch(true));
        $this->manager->compile();
        $this->assertSame("<?php\nfunction compat_value(): int { return 1; }\n", file_get_contents($target));
        $this->manager->verify();
        $this->manager->revertAll();
        $this->assertSame($original, file_get_contents($target));
    }

    public function testJsonTargetWithCustomIdAndVersion(): void {
        $target = "$this->root/includes/Compat.json";
        $template = "{\n  \"enabled\": true\n}\n";
        file_put_contents("$this->root/patches/resources/compat.json.tpl", $template);
        file_put_contents("$this->root/patches/CompatPatch.php", <<<'PHP'
<?php
use Isekai\Patcher\Attributes\InjectFile;
#[InjectFile(
    path:'includes/Compat.json',
    template:'resources/compat.json.tpl',
    id:'test.custom.json',
    version:'2.0.0'
)]
final class CompatPatch {}
PHP);
        $m = $this->manager;
        $m->compile();
        $this->assertSame($template, file_get_contents($target));
        $installed = $m->getInstalledPatches();
        $this->assertArrayHasKey('test.custom.json', $installed);
        $this->assertSame('InjectFile', $installed['test.custom.json']['operation']);
        $this->assertSame('includes/Compat.json', $installed['test.custom.json']['target']);
        $this->assertSame('2.0.0', $installed['test.custom.json']['version']);
        $m->verify();
        $m->revertAll();
        $this->assertFileDoesNotExist($target);
        $this->assertSame([], $m->getInstalledPatches());
    }

    public function testModifiedInjectedFileIsRejected(): void {
        $target = "$this->root/includes/Compat.php";
        $this->manager->compile();
        $modified = "<?php\n// edited\n";
        file_put_contents($target, $modified);
        $commands = [
            'compile' => fn() => $this->manager->compile(),
            'verify' => fn() => $this->manager->verify(),
            'revert' => fn() => $this->manager->revertAll(),
        ];
        foreach ($commands as $name => $command) {
            try {
                $command();
                $this->fail("Modified injected file must be rejected by $name");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Modified injected file', $e->getMessage());
                $this->assertSame($modified, file_get_contents($target));
            }
        }
    }

    public function testTemplateAndTargetBoundaries(): void {
        foreach (['../compat.php.tpl', '/etc/compat.php.tpl', 'C:/compat.php.tpl'] as $template) {
            file_put_contents("$this->root/patches/CompatPatch.php", <<<PHP
<?php
use Isekai\\Patcher\\Attributes\\InjectFile;
#[InjectFile(path:'includes/Compat.php', template:'$template')]
final class CompatPatch {}
PHP);
            try {
                $this->manager->compile();
                $this->fail("Template path must be rejected: $template");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Invalid inject template', $e->getMessage());
            }
            $this->assertFileDoesNotExist("$this->root/includes/Compat.php");
        }
        file_put_contents("$this->root/patches/CompatPatch.php", <<<'PHP'
<?php
use Isekai\Patcher\Attributes\InjectFile;
#[InjectFile(path:'outside.php', template:'resources/compat.php.tpl')]
final class CompatPatch {}
PHP);
        try {
            $this->manager->compile();
            $this->fail('Target outside source directories must be rejected');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Missing or disallowed target', $e->getMessage());
        }
        $this->assertFileDoesNotExist("$this->root/outside.php");
    }
}
