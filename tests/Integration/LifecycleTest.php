<?php
use Isekai\Patcher\PatchManager;
use Isekai\Patcher\MissingTarget;
use Isekai\Patcher\MissingTargetAction;
use PHPUnit\Framework\TestCase;

class LifecycleTest extends TestCase {
    private string $dir, $target, $patch, $original, $definition;
    private PatchManager $manager;

    protected function setUp(): void {
        $this->dir = str_replace('\\', '/', sys_get_temp_dir()) . '/isekai-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        foreach (['targets', 'patches'] as $d)
            mkdir("$this->dir/$d");
        $example = dirname(__DIR__, 2) . '/examples';
        copy("$example/isekai-patcher.php", "$this->dir/config.php");
        $this->target = "$this->dir/targets/Page.php";
        $this->patch = "$this->dir/patches/PagePatch.php";
        $this->original = file_get_contents("$example/targets/Page.php");
        $this->definition = file_get_contents("$example/patches/PagePatch.php");
        file_put_contents($this->target, $this->original);
        file_put_contents($this->patch, $this->definition);
        $this->manager = PatchManager::fromConfigFile("$this->dir/config.php");
    }

    protected function tearDown(): void {
        $it = new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($it, RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->dir);
    }

    public function testLifecycle(): void {
        $m = $this->manager;
        $this->assertStringContainsString('strtoupper', $m->compile(true, true)['files']['targets/Page.php']['diff']);
        $this->assertStringEqualsFile($this->target, $this->original);
        $m->compile();
        $generated = file_get_contents($this->target);
        $this->assertStringContainsString('$ret = \strtoupper($ret);', $generated);
        file_put_contents($this->patch, str_replace('return 1;', 'return 2;', $this->definition));
        $m->compile();
        require $this->target;
        $page = new Example\Page;
        $this->assertSame(2, $page->version());
        $this->assertSame('ABC', $page->parseTitle(' abc '));
        $this->assertTrue(Example\Page::ENABLED);
        $replaceBlock = "    #[Replace('version')]\n    public function version(): int\n    {\n        return 1;\n    }\n";
        $definitionLf = str_replace(["\r\n", "\r"], "\n", $this->definition);
        $withoutReplace = str_replace($replaceBlock, '', $definitionLf);
        $this->assertNotSame($definitionLf, $withoutReplace);
        file_put_contents($this->patch, $withoutReplace);
        $m->compile();
        $this->assertFileDoesNotExist($this->target . '.patch.json');
        $this->assertStringContainsString('return 0;', file_get_contents($this->target));
        $this->assertStringContainsString('strtoupper', file_get_contents($this->target));
        unlink($this->patch);
        $m->compile();
        $this->assertStringEqualsFile($this->target, $this->original);
        file_put_contents($this->patch, $this->definition);
        $m->compile();
        $this->assertStringEqualsFile($this->target, $generated);
        $m->revertAll();
        $this->assertStringEqualsFile($this->target, $this->original);
    }

    public function testUnchangedCompileDoesNotRewriteTarget(): void {
        $m = $this->manager;
        $m->compile();
        touch($this->target, 1000000000);
        $m->compile();
        clearstatcache();
        $this->assertSame(1000000000, filemtime($this->target));
    }

    public function testIndexAndPackageRemoval(): void {
        $m = $this->manager;
        $raw = preg_replace('/\r?\n/', "\r\n", $this->original);
        file_put_contents($this->target, $raw);
        $m->compile();
        $m->revert('Demo.Demo\PagePatch.title');
        $this->assertStringNotContainsString('strtoupper', file_get_contents($this->target));
        $this->assertFileExists($this->target . '.patch.json');
        file_put_contents($this->target, "// manual\r\n", FILE_APPEND);
        unlink("$this->dir/.isekai-patcher/manifest.json");
        $m->rebuildIndex();
        $m->verify();
        (new PatchManager(['root' => $this->dir, 'packages' => []]))->compile();
        $this->assertStringEqualsFile($this->target, $raw . "// manual\r\n");
    }

    public function testBomAndCentralBackup(): void {
        $raw = "\xef\xbb\xbf" . str_replace('namespace Example;', '', $this->original);
        file_put_contents($this->target, $raw);
        file_put_contents($this->patch, str_replace(['use Example\Page;', 'extends Page'], ['', 'extends \Page'], $this->definition));
        $m = new PatchManager(['root' => $this->dir, 'backupDir' => 'storage', 'classmap' => ['Page' => 'targets/Page.php'],
            'packages' => ['Demo' => ['directory' => 'patches']]]);
        $m->compile();
        $this->assertFileExists("$this->dir/storage/targets/Page.php.patch.json");
        $this->assertStringStartsWith("\xef\xbb\xbf", file_get_contents($this->target));
        $m->revertAll();
        $this->assertStringEqualsFile($this->target, $raw);
    }

    public function testFailureProtection(): void {
        $this->manager->compile();
        $generated = file_get_contents($this->target);
        $backup = $this->target . '.patch.json';
        $saved = file_get_contents($backup);
        $expectedErrors = [
            'syntax' => 'Syntax error',
            'missing' => 'Cannot scan',
            'backup' => 'Missing backup',
            'modified' => 'Modified patch',
        ];
        foreach (['syntax', 'missing', 'backup', 'modified'] as $failure) {
            file_put_contents($this->patch, $failure === 'syntax' ? '<?php class {' : $this->definition);
            if ($failure === 'missing')
                rename("$this->dir/patches", "$this->dir/off");
            if ($failure === 'backup')
                unlink($backup);
            if ($failure === 'modified')
                file_put_contents($this->target, str_replace('return 1;', 'return 7;', $generated));
            $before = file_get_contents($this->target);
            try {
                $this->manager->compile();
                $this->fail($failure);
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($expectedErrors[$failure], $e->getMessage());
                $this->assertStringEqualsFile($this->target, $before);
            }
            if ($failure === 'missing')
                rename("$this->dir/off", "$this->dir/patches");
            if ($failure === 'backup')
                file_put_contents($backup, $saved);
        }
    }

    public function testLiteralsPriorityAndConflicts(): void {
        $extra = "$this->dir/patches/more.php";
        $definition = <<<'PHP'
<?php
namespace More;
use Isekai\Patcher\Attributes as A;
use DateTimeImmutable as Clock;
#[A\Patch(\Example\Page::class,priority:1)]
class More {
    #[A\InsertBefore('parseTitle',match:'return $ret;',id:'early')]
    function change() {
        $clock = new Clock;
        $ret .= "first
  second";
    }
}
PHP;
        file_put_contents($extra, $definition);
        $this->manager->compile();
        $text = file_get_contents($this->target);
        $this->assertStringContainsString('new \DateTimeImmutable', $text);
        $this->assertStringContainsString("first\n  second", $text);
        $this->assertLessThan(strpos($text, 'strtoupper'), strpos($text, 'first'));
        file_put_contents($extra, str_replace("A\\InsertBefore('parseTitle',match:'return \$ret;'", "A\\Replace('version'", $definition));
        try {
            $this->manager->compile();
            $this->fail('Expected overlap');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Overlapping', $e->getMessage());
            $this->assertStringEqualsFile($this->target, $text);
        }
        $this->manager->revertAll();
    }

    public function testMissingHistoryAndTransactionalForget(): void {
        $m = $this->manager;
        $m->compile();
        unlink($this->target);
        unlink($this->patch);
        $installed = $m->getInstalledPatches();
        $this->assertArrayHasKey('Demo.Demo\PagePatch.version', $installed);
        $entry = $installed['Demo.Demo\PagePatch.version'];
        $this->assertSame('targets/Page.php', $entry['target']);
        $this->assertSame('Example\Page', $entry['class']);
        $this->assertSame('Replace', $entry['operation']);
        $m->setMissingTargetHandler(function (MissingTarget $target) {
            $this->assertTrue($target->installed);
            $this->assertFalse($target->declared);
            $this->assertSame(['Demo'], $target->packages);
            return MissingTargetAction::SKIP;
        });
        $m->compile();
        $this->assertSame($installed, $m->getInstalledPatches());
        $m->setMissingTargetHandler(fn() => MissingTargetAction::FORGET);
        $report = $m->compile(true);
        $this->assertSame('forget', $report['files']['targets/Page.php']['action']);
        $this->assertSame($installed, $m->getInstalledPatches());
        $other = "$this->dir/targets/Z.php";
        file_put_contents($other, str_replace('class Page', 'class Z', $this->original));
        file_put_contents($this->patch, str_replace(['Example\Page', 'extends Page', 'parseTitle'], ['Example\Z', 'extends Z', 'noMethod'], $this->definition));
        try {
            $m->compile();
            $this->fail('Missing method must abort the batch');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('noMethod', $e->getMessage());
            $this->assertSame($installed, $m->getInstalledPatches());
        }
        unlink($this->patch);
        $m->compile();
        $this->assertSame([], $m->getInstalledPatches());
        $this->assertFileExists($this->target . '.patch.json');
    }

    public function testOptionalTargetAndSourceBoundary(): void {
        $m = $this->manager;
        $optional = "$this->dir/patches/Optional.php";
        $patch = <<<'PHP'
<?php
use Isekai\Patcher\Attributes\{Patch,Add};
#[Patch(target: 'Optional', file: 'targets/plugin/Optional.php')]
class OptionalPatch {
    #[Add] public const FLAG = true;
}
PHP;
        file_put_contents($optional, $patch);
        try {
            $m->compile();
            $this->fail('Strict mode should fail');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Missing target', $e->getMessage());
            $this->assertStringEqualsFile($this->target, $this->original);
        }
        $m->setMissingTargetHandler(function (MissingTarget $target) {
            $this->assertTrue($target->declared);
            $this->assertFalse($target->installed);
            $this->assertSame('targets/plugin/Optional.php', $target->relativePath);
            return MissingTargetAction::SKIP;
        });
        $this->assertSame('skip', $m->compile()['files']['targets/plugin/Optional.php']['action']);
        $baseline = $m->getInstalledPatches();
        $this->assertNotEmpty($baseline);
        mkdir("$this->dir/targets/plugin");
        file_put_contents("$this->dir/targets/plugin/Optional.php", '<?php class Optional {}');
        $m->compile();
        $installed = $m->getInstalledPatches();
        $this->assertCount(count($baseline) + 1, $installed);
        $this->assertContains('targets/plugin/Optional.php', array_column($installed, 'target'));
        file_put_contents($optional, str_replace('targets/plugin/', 'outside/', $patch));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('disallowed target');
        $m->compile();
    }

    public function testRecovery(): void {
        $this->manager->compile();
        $log = "$this->dir/.isekai-patcher/transaction.json";
        file_put_contents($log, json_encode([$this->target => [base64_encode(file_get_contents($this->target)), 0644, md5('partial')]]));
        file_put_contents($this->target, 'partial');
        $this->manager->revertAll();
        $this->assertFileDoesNotExist($log);
        $this->assertStringEqualsFile($this->target, $this->original);
    }

    public function testHooksAndAnchors(): void {
        $raw = <<<'PHP'
<?php
namespace Example;
final class Page {
    public int $old = 5;
    function f($x) {
        $nested = function () { return 1; };
        if (!$x) return 0;
        $x += /* note */ 2;
        return $x;
    }
}
PHP;
        file_put_contents($this->target, $raw);
        file_put_contents($this->patch, <<<'PHP'
<?php
namespace P;
use Isekai\Patcher\Attributes as A;
use Example\Page as Target;
#[A\Patch(Target::class)]
class Edit {
    #[A\Remove] public $old;
    #[A\HookBefore('f')] function start() { $x++; }
    #[A\HookBeforeReturn('f')] function before() { $x *= 3; }
    #[A\MatchCode] function original() { $x+=2; }
    #[A\ReplaceCode('f', matchMethod:'original')] function change() { $x += 4; }
    #[A\InsertAfter('f',match:'$x += 2;')] function after() { $x--; }
}
PHP);
        $this->manager->compile();
        $text = file_get_contents($this->target);
        $this->assertSame(2, substr_count($text, '$x *= 3;'));
        $this->assertStringContainsString('$x++;', $text);
        $this->assertStringContainsString('$x += 4;', $text);
        $this->assertStringContainsString('$x--;', $text);
        $this->assertStringNotContainsString('$old', $text);
        $this->manager->revertAll();
        $this->assertStringEqualsFile($this->target, $raw);
    }
}
