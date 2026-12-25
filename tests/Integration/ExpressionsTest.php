<?php

use Isekai\Patcher\{CompileMode, PatchManager};
use PHPUnit\Framework\TestCase;

class ExpressionsTest extends TestCase {
    private string $root, $patch, $file;
    private PatchManager $manager;

    private const RULES = <<<'PHP'
<?php
use Example\Runtime as R;
use Isekai\Patcher\Attributes\{PatchFiles, ReplaceConstant, ReplaceFunction};
#[PatchFiles(directories:['targets'],files:['targets/a.php'],exclude:['**/vendor/**'])]
#[ReplaceConstant(names:['MW_API'], read:[R::class,'get'], defined:'has', constant:'value', define:'put',id:'ctx')]
#[ReplaceFunction(functions:['header'=>'send_header','defined'=>'other_has'],id:'func')]
class Rules {}
PHP;

    protected function setUp(): void {
        $this->root = str_replace('\\', '/', sys_get_temp_dir()) . '/expr-' . bin2hex(random_bytes(8));
        foreach (['targets/sub', 'targets/vendor', 'patches'] as $dir)
            mkdir("$this->root/$dir", 0700, true);
        $this->patch = "$this->root/patches/p.php";
        $this->file = "$this->root/targets/a.php";
        file_put_contents($this->patch, self::RULES);
        file_put_contents($this->file, '<?php return MW_API;');
        $this->manager = new PatchManager(['root' => $this->root, 'sourceDirs' => ['targets'],
            'packages' => ['test' => ['directory' => 'patches']]]);
    }

    protected function tearDown(): void {
        $files = new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file) : unlink($file);
        }
        rmdir($this->root);
    }

    public function testLifecycle(): void {
        $source = <<<'PHP'
<?php
namespace Demo;
use const MW_API as API;
use function defined as exists_here;
define('MW_API', true);
header( /* keep */ 'hi');
$obj->header('hi');
if (exists_here('MW_API') && \MW_API) return API;
echo constant('MW_API'), defined('OTHER'), 'MW_API';
PHP;
        $source = str_replace("\n", "\r\n", $source);
        file_put_contents($this->file, $source);
        file_put_contents("$this->root/targets/vendor/a.php", '<?php MW_API invalid syntax');
        $b = "$this->root/targets/sub/b.php";
        file_put_contents($b, '<?php return 1;');
        $m = $this->manager;
        $scan = $m->scan('test');
        self::assertFileDoesNotExist($this->file . '.patch.json');
        self::assertSame($source, file_get_contents($this->file));
        $locations = array_column($scan['expressions']['locations'], 'path');
        self::assertContains('targets/a.php', $locations);
        self::assertNotContains('targets/vendor/a.php', $locations);

        $m->compile(mode: CompileMode::FULL);
        $patched = file_get_contents($this->file);
        self::assertSame(2, substr_count($patched, "\\Example\\Runtime::get('MW_API')"));
        foreach (["\\has('MW_API')", "\\other_has('OTHER')", "\\value('MW_API')", "\\put('MW_API', true)",
            "\\send_header( /* keep */ 'hi')", "->header('hi')"] as $match)
            self::assertStringContainsString($match, $patched);

        $fast = $m->compile(mode: CompileMode::FAST);
        self::assertSame(0, $fast['targets']['compiled']);
        self::assertSame($patched, file_get_contents($this->file));
        file_put_contents($b, '<?php return MW_API;');
        $updated = $m->compile(mode: CompileMode::FAST);
        self::assertGreaterThan(0, $updated['targets']['compiled']);
        self::assertStringContainsString("\\Example\\Runtime::get('MW_API')", file_get_contents($b));
        self::assertSame($patched, file_get_contents($this->file));
        self::assertCount(2, $m->getInstalledPatches()['ctx']['targets']);

        unlink("$this->root/.isekai-patcher/manifest.json");
        $m->rebuildIndex();
        $m->verify();
        file_put_contents($this->file, str_replace("'hi'", "'changed'", $patched));
        $m->revert('ctx');
        $afterCtxRevert = file_get_contents($this->file);
        self::assertStringNotContainsString("\\Example\\Runtime::get('MW_API')", $afterCtxRevert);
        self::assertStringContainsString('MW_API', $afterCtxRevert);
        self::assertStringContainsString('\\send_header', $afterCtxRevert);
        self::assertSame('<?php return MW_API;', file_get_contents($b));
        unlink($this->patch);
        $m->compile(mode: CompileMode::FAST);
        self::assertSame(str_replace("'hi'", "'changed'", $source), file_get_contents($this->file));
        self::assertSame('<?php return MW_API;', file_get_contents($b));
        self::assertFileDoesNotExist($this->file . '.patch.json');
    }

    public function testContextsAndFallback(): void {
        file_put_contents($this->file, '<?php namespace X; class C { const A=MW_API; } return constant($x);');
        $m = $this->manager;
        self::assertEqualsCanonicalizing(
            ['unsupported', 'dynamic'],
            array_column($m->scan()['expressions']['issues'], 'issue')
        );
        try {
            $m->compile();
            self::fail('Expected unsupported context to fail');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('ClassConst', $e->getMessage());
            self::assertStringContainsString('targets/a.php', $e->getMessage());
        }
        file_put_contents($this->patch, str_replace("id:'ctx'", "dynamic:true,unsupported:'skip',id:'ctx'", self::RULES));
        $m->compile();
        self::assertStringContainsString('\value($x)', file_get_contents($this->file));
        file_put_contents("$this->root/targets/sub/decl.php", '<?php namespace X; const MW_API = false; function header() {}');
        $m->revertAll();
        file_put_contents($this->file, '<?php namespace X; header(); return MW_API;');
        $issues = $m->scan()['expressions']['issues'];
        self::assertCount(2, $issues);
        self::assertSame(['namespace', 'namespace'], array_column($issues, 'issue'));
        self::assertEqualsCanonicalizing(['header', 'MW_API'], array_column($issues, 'symbol'));
        $m->compile();
        self::assertFileDoesNotExist($this->file . '.patch.json');
        self::assertSame('<?php namespace X; header(); return MW_API;', file_get_contents($this->file));
    }

    public function testFiltersAndRemoval(): void {
        $m = $this->manager;
        $b = "$this->root/targets/sub/b.php";
        $source = '<?php /* enabled */ return MW_API;';
        file_put_contents($b, $source);
        $rules = str_replace("exclude:", "contains:['enabled'],regex:['~MW_API~'],filterMode:'all',exclude:", self::RULES);
        file_put_contents($this->patch, $rules);
        $m->compile(mode: CompileMode::FULL);
        self::assertSame('<?php return MW_API;', file_get_contents($this->file));
        $before = file_get_contents($b);
        self::assertStringContainsString('/*@ip:', $before);
        file_put_contents($this->patch, str_replace('~MW_API~', '~(~', $rules));
        try {
            $m->compile();
            self::fail('Expected invalid filter to fail');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Invalid filter', $e->getMessage());
        }
        self::assertSame($before, file_get_contents($b));
        file_put_contents($this->patch, str_replace('**/vendor/**', 'targets/sub/**', $rules));
        $m->compile(mode: CompileMode::FAST);
        self::assertSame($source, file_get_contents($b));
        self::assertFileDoesNotExist($b . '.patch.json');
    }

    public function testBlockPatchOverlapSkipsExpressionsWithWarning(): void {
        $source = <<<'PHP'
<?php
class DemoBlock {
    public function replace(): string {
        header('inside-block');
        return MW_API;
    }

    public function keep(): string {
        header('outside-block');
        return MW_API;
    }
}
PHP;
        file_put_contents($this->file, $source);
        file_put_contents("$this->root/patches/block.php", <<<'PHP'
<?php
use Isekai\Patcher\Attributes\{Patch, ReplaceCode};

#[Patch(target: \DemoBlock::class, file: 'targets/a.php')]
class BlockPatch {
    #[ReplaceCode('replace', match: "header('inside-block'); return MW_API;")]
    private function replaceBlock() {
        \send_header('inside-block');
        return \Example\Runtime::get('MW_API');
    }
}
PHP);
        $result = $this->manager->compile(mode: CompileMode::FULL);
        $patched = file_get_contents($this->file);
        self::assertSame(2, substr_count($patched, '\\send_header('));
        self::assertSame(2, substr_count($patched, "\\Example\\Runtime::get('MW_API')"));
        $warnings = $result['expressions']['warnings'];
        self::assertCount(2, $warnings);
        self::assertEqualsCanonicalizing(['header', 'MW_API'], array_column($warnings, 'name'));
        foreach ($warnings as $warning) {
            self::assertSame('expression_block_overlap', $warning['type']);
            self::assertSame('targets/a.php', $warning['path']);
            self::assertStringContainsString('BlockPatch.replaceBlock', $warning['block']);
        }
    }

    public function testRuntimeAndMarkerIntegrity(): void {
        file_put_contents($this->patch, str_replace("[R::class,'get']", "'strtolower'", self::RULES));
        $m = $this->manager;
        $m->compile();
        self::assertSame('mw_api', require $this->file);
        $code = file_get_contents($this->file);
        preg_match('~/\*@ip:[a-f0-9]+\*/~', $code, $marker);
        self::assertNotEmpty($marker);
        foreach ([str_replace($marker[0], '', $code), $code . $marker[0]] as $broken) {
            file_put_contents($this->file, $broken);
            try {
                $m->verify();
                self::fail('Expected broken inline marker to fail verification');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('targets/a.php', $e->getMessage());
                self::assertMatchesRegularExpression('/backup|marker/i', $e->getMessage());
            }
        }
        file_put_contents($this->file, $code);
        $side = $this->file . '.patch.json';
        unlink($side);
        $this->expectExceptionMessage('Missing or duplicate inline backup');
        $m->compile();
    }

    public function testMappingUpgradeAndRollback(): void {
        $m = $this->manager;
        $source = '<?php return 10/MW_API;';
        file_put_contents($this->file, $source);
        $m->compile(mode: CompileMode::FULL);
        file_put_contents($this->patch, str_replace("'get'", "'newGet'", self::RULES));
        $m->compile(mode: CompileMode::FAST);
        $before = file_get_contents($this->file);
        self::assertStringContainsString('::newGet(', $before);
        file_put_contents($this->patch, str_replace('class Rules', "#[ReplaceConstant(names:['MW_API'],read:'other')]\nclass Rules", self::RULES));
        try {
            $m->compile();
            self::fail('Expected conflicting mappings to fail');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('conflicting mappings', $e->getMessage());
        }
        self::assertSame($before, file_get_contents($this->file));
        file_put_contents($this->patch, str_replace('MW_API', 'MW_REST_API', self::RULES));
        $m->compile(mode: CompileMode::FAST);
        self::assertSame($source, file_get_contents($this->file));
    }

    public function testConflictAndForce(): void {
        $b = "$this->root/targets/sub/b.php";
        file_put_contents($b, '<?php return MW_API;');
        $m = $this->manager;
        $m->compile();
        $broken = str_replace('::get', '::bad', file_get_contents($this->file));
        file_put_contents($this->file, $broken);
        $m->setForceRevert(true);
        self::assertSame('skip', $m->revertAll()['files']['targets/a.php']['action']);
        self::assertSame($broken, file_get_contents($this->file));
        self::assertSame('<?php return MW_API;', file_get_contents($b));
        self::assertSame(['targets/a.php'], array_keys($m->getInstalledPatches()['ctx']['targets']));
    }
}
