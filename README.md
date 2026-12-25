# IsekaiPatcher

IsekaiPatcher 是一个修改 PHP 源码的补丁工具，适用于 PHP 8.1+。它使用 nikic/php-parser 把 PHP 文件解析成 AST，定位方法和语句时不需要依赖正则表达式，字符串或注释中的内容也不会影响补丁识别。

补丁内容会直接写入目标文件，并在修改位置留下标记。被替换或删除的原始代码保存在备份文件中，因此补丁可以撤回

当补丁文件修改后，下一次编译会自动更新或移除已经写入的内容。如果提交过程中出错，整批修改会回滚。

## 样例与命令行

在本工程目录执行以下命令。

*示例项目的目标文件为 [Page.php](examples/targets/Page.php)，补丁定义为 [PagePatch.php](examples/patches/PagePatch.php)。*

```sh
composer install
composer test
php bin/isekai-patcher compile --config examples/isekai-patcher.php --dry-run --diff
php bin/isekai-patcher compile --config examples/isekai-patcher.php
php bin/isekai-patcher scan --config examples/isekai-patcher.php --json
php bin/isekai-patcher verify --config examples/isekai-patcher.php --json
php bin/isekai-patcher revert --all --config examples/isekai-patcher.php
```

使用 Composer 安装后，命令路径为 `vendor/bin/isekai-patcher`。

未指定 `--config` 时，默认读取当前工作目录下的 `isekai-patcher.php`。

| 命令 | 说明 |
|---|---|
| `scan [--package <包名>]` | 分析多文件规则和表达式的匹配情况。只读执行，不会写入目标文件、备份或索引；省略包名时检查全部已注册的包。 |
| `compile [--dry-run] [--diff] [--fast\|--full]` | 安装或更新补丁。`--dry-run` 只计算结果，不写入文件；`--diff` 同时返回每个被修改文件的统一差异。 |
| `status` | 计算当前会发生的安装、更新或移除，并返回每个文件的状态，不写入文件。 |
| `verify` | 检查已安装补丁的标记、备份和注入文件，不写入文件。 |
| `revert <补丁 ID 或包名> \| --all [--force]` | 撤回指定的补丁或包，或者撤回全部补丁。 |
| `rebuild-index` | 根据目标文件中的标记和备份重新生成 `manifest.json`，不修改目标文件。 |

所有命令都可以添加 `--json` 以输出 JSON 格式的结果。出错时也会使用 JSON 格式输出 `{"error": "..."}`

命令出错时会返回非零退出码。

`--dry-run` 和 `--diff` 只能与 `compile` 一起使用，`--fast` 和 `--full` 不能同时指定。

`--force` 用于 `revert`，具体行为在后面的恢复部分说明。

## 配置

```php
<?php
return [
    'root' => __DIR__,
    'sourceDirs' => ['includes', 'extensions', 'skins'],
    'sourceFiles' => ['index.php', 'api.php'],
    'stateDir' => '../private/patch-state',
    'backupDir' => '../private/patch-originals',
    'packages' => [
        'Demo' => ['directory' => 'patches', 'priority' => 100],
    ],
    'classmap' => ['Example\\Page' => 'includes/Page.php'],
    'psr4' => ['Example\\' => 'includes'],
];
```

`root` 是项目根目录，相对路径以配置文件所在目录为基准，其他路径默认以 `root` 为基准。`sourceDirs` 默认为整个项目，它列出允许读取和修改的源码目录；建议指定实际的源码目录，以减少首次扫描和建立索引时需要访问的文件。`sourceFiles` 列出额外的入口文件，这些文件用相对 `root` 的精确路径书写，可以位于 `sourceDirs` 之外。只要一个文件不在 `sourceDirs` 中，也不在 `sourceFiles` 中，它就不能作为补丁目标。

`classmap` 把类名或函数名映射到文件，`psr4` 把命名空间前缀映射到一个目录。解析目标时，依次查找 `Patch` 中指定的 `file`、`classmap` 映射和匹配长度最长的 PSR-4 前缀。目标必须是 `root` 内存在的、可读的 `.php` 文件，或者是 `InjectFile` 使用的 `.json` 文件；符号链接、不可读文件和指向源码范围之外的路径都会被拒绝。

`packages` 中的每个包都需要提供 `directory`，它指向存放补丁定义的目录，默认也会递归扫描其中的 `.php` 文件。一个补丁定义文件里可以声明多个补丁类。可选字段 `priority` 默认是 100，数值较小的包在相同位置插入时排在前面；补丁类上的 `priority` 会覆盖包优先级。

`stateDir` 默认为项目根目录下的 `.isekai-patcher`，用来保存索引 `manifest.json`、事务日志 `transaction.json`、进程锁 `lock` 以及编译缓存文件。`backupDir` 没有填写时，原始片段保存在目标文件旁边的 `<目标文件名>.patch.json` 中；填写之后，备份会按照目标相对于 `root` 的路径保存到 `backupDir` 下的同名 `.patch.json` 文件里。

每个项目应使用独立并且持久的状态目录和备份目录。更换存储位置之前，需要先撤回全部补丁或者迁移原有数据。Web 服务器必须禁止访问 `.patch.json`、事务日志、状态目录、备份目录和临时文件，因为这些文件中可能包含原始源码；推荐把状态目录和备份目录放在 Web 根目录之外。

如果需要在解析补丁类时动态生成额外的方法，可以在配置中提供 `methodGenerator` 回调。回调接收补丁类对应的 `PhpParser\Node\Stmt\Class_` 节点，返回“方法名 => 方法定义”的可迭代结果。每个方法定义包含一段完整的声明文本 `code`，以及可选的 `writableProperties` 属性名列表。每一项都会作为 `Add` 操作加入目标类，默认 ID 由包名、补丁类全名和方法名组成。`writableProperties` 用于声明生成的方法会赋值的实例属性，编译时会检查这些属性是否存在并且可写；只读类、静态属性和只读属性都会导致报错，构造函数中非只读的构造器属性提升同样视为可写。`methodGenerator` 会对所有非文件级的 `#[Patch]` 类调用，包括 `kind: 'function'` 的类；如果生成的操作无法应用到函数目标，编译会报错。

## 补丁定义

### 类与成员补丁

```php
<?php
namespace Demo;

use Example\Page;
use Isekai\Patcher\Attributes\{Patch, Add, HookBefore, MatchCode, ReplaceCode};

#[Patch(target: Page::class, version: '1.0.0')]
class TitlePatch {
    #[Add]
    private static int $count = 0;

    #[HookBefore('parseTitle', id: 'demo.count')]
    private function countTitles(): void {
        self::$count++;
    }

    #[MatchCode]
    private function original() {
        $ret = trim($request);
    }

    #[ReplaceCode('parseTitle', matchMethod: 'original')]
    private function change(string $request): void {
        $ret = strtoupper(trim($request));
    }
}
```

`#[Patch]` 用在补丁类上。`target` 是目标类、目标函数或文件补丁的名称；普通类补丁可以省略 `target`，此时从补丁类的 `extends` 父类推导目标，使用 `final` 类时要显式写出 `target`。`file` 可以直接指定目标文件，不填写时通过 `classmap` 或 `psr4` 查找。`version` 默认是 `1.0.0`，不能包含空白字符，它会写入标记和索引。`priority` 覆盖包优先级。`kind` 省略时表示普通的类补丁，`function` 表示函数补丁，`file` 表示文件级补丁。

默认 ID 由包名、补丁类全名和成员名用点连接而成。显式传入的 `id` 必须在整个项目中唯一，并且不能包含空白字符或 `#`。

*标记中的 `#0`、`#1` 等后缀用于表示同一个操作产生的多个修改位置，例如同一锚点匹配到多条语句时就会得到多个位置。*

相同位置插入的代码块按优先级升序排列，优先级相同时按 ID 升序排列。

| Attribute | 说明 |
|---|---|
| `Add` | 把整个补丁成员声明复制到目标类末尾。补丁成员可以是方法、单个属性或单个常量；目标类中已经存在同名成员时编译失败。 |
| `Replace` | 用补丁方法体替换目标方法体。目标方法默认与补丁方法同名，可以用 `method` 指定其他名称。`signature: true` 时改为复制完整的同名声明，也可以用来替换单个属性或常量声明。 |
| `HookBefore` | 在目标方法入口插入补丁方法体。目标方法默认与补丁方法同名，可以用 `method` 指定其他名称。 |
| `HookBeforeReturn` | 在目标方法的每个显式 `return` 之前插入补丁方法体，嵌套函数和闭包中的 `return` 不会被处理。 |
| `InsertBefore`、`InsertAfter`、`ReplaceCode` | 在目标方法中按锚点语句定位，然后在锚点前插入、后插入或者替换锚点语句。锚点可以来自完整的 `match` 字符串，也可以来自 `matchMethod` 指向的 `MatchCode` 方法。`occurrence` 用从 1 开始的整数或 `'all'` 选择匹配位置，默认要求唯一匹配。 |
| `MatchCode` | 标记一个方法只用来提供锚点文本，不会应用到目标。`InsertBefore`、`InsertAfter` 和 `ReplaceCode` 通过 `matchMethod` 引用它。 |
| `Remove` | 用同种成员的占位声明指定要删除的方法、属性或常量，也可以用 `method` 覆盖目标成员名。只能删除单个属性或单个常量的声明，分组声明会报错。 |

锚点匹配以 PHP token 为单位，普通空白和注释会被忽略，字面量本身保持不变。锚点可以由一条语句组成，也可以由连续的多条语句组成。如果插入或替换的位置位于没有花括号的单语句 `if` 或循环体中，编译器会用花括号包住结果，避免改变原来的控制流。

每个成员只能使用一个补丁 Attribute。复制完整声明时，编译器会移除补丁 Attribute，但会保留其他应用定义的 Attribute；如果一个 Attribute 组里同时混有补丁 Attribute 和应用 Attribute，编译会报错，所以应用 Attribute 应当单独写在另一组中。

补丁方法体会被内联到目标作用域。参数按照目标方法中的变量名直接引用，`return` 会直接退出目标方法。`self`、`static` 和 `$this` 指向目标类，`parent` 引用会被拒绝。补丁中通过 `use` 导入的名称会在解析时转换为全限定名，建议在补丁文件里写出明确的 `use` 导入或者直接使用全限定名。

所有锚点都在恢复后的同一份源码中匹配，所以一个补丁不能依赖另一个补丁生成的内容。两个补丁的替换范围重叠时，编译会失败。

### 函数级补丁

对于普通函数，可以在 `Patch` 中设置 `kind: 'function'`，并把 `target` 写成函数的完整名称：

```php
<?php
use Isekai\Patcher\Attributes\{Patch, ReplaceCode};

#[Patch(
    target: 'wfIsCLI',
    file: 'includes/BootstrapHelperFunctions.php',
    kind: 'function'
)]
class RuntimeCliHelperPatch {
    #[ReplaceCode('wfIsCLI', match: "return PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg';")]
    private function runtimeWebSapi() {
        if (defined('ISEKAI_RUNTIME')) {
            return false;
        }
        return PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg';
    }
}
```

目标函数必须在目标文件中只出现一次。目标文件同样按 `Patch` 中的 `file`、`classmap` 和 `psr4` 的顺序解析，函数补丁一般直接在 `Patch` 中写出 `file`。`Replace`、`HookBefore`、`HookBeforeReturn`、`InsertBefore`、`InsertAfter` 和 `ReplaceCode` 都可以用在函数体上，锚点只在目标函数内部查找。`Add` 和 `Remove` 只适用于类成员，用在函数补丁上会报错。

### 文件级补丁

文件级补丁使用 `#[Patch(file: 'includes/Foo.php', kind: 'file')]`，目前只支持 `#[InsertBeforeScript]`：

```php
<?php
use Isekai\Patcher\Attributes\{Patch, InsertBeforeScript};

#[Patch(file: 'includes/Foo.php', kind: 'file')]
class FooFilePatch {
    #[InsertBeforeScript]
    private function globals(): void {
        global $wgFoo;
    }
}
```

`InsertBeforeScript` 默认把代码插入在文件顶层的 `declare`、`namespace` 和 `use` 声明之后、首个可执行语句之前。传入 `insertBeforeMeta: true` 时，代码会插入在 `<?php` 之后、`declare`、`namespace` 和 `use` 之前；此时代码必须位于 PHP 允许的位置，所以包含 `namespace` 或 `declare(strict_types=1)` 的文件不能使用这个模式。

### 整文件注入

整文件注入使用类级别的 `#[InjectFile]`。模板路径相对于补丁定义文件所在目录解析：

```php
<?php
use Isekai\Patcher\Attributes\InjectFile;

#[InjectFile(
    path: 'includes/Compat.php',
    template: 'resources/compat.php.tpl',
    version: '1.0.0',
)]
final class CompatFilePatch {}
```

`path` 是相对于项目 `root` 的目标路径，必须位于 `sourceDirs` 或 `sourceFiles` 允许的范围内，并以 `.php` 或 `.json` 结尾。`template` 不能是绝对路径，不能包含 `.` 或 `..` 路径段，模板本身不能是符号链接，解析后的文件必须位于补丁定义文件所在目录内。`InjectFile` 必须是补丁类上唯一的补丁 Attribute，不能和 `Patch` 等其他补丁 Attribute 同时使用。

模板内容会原样写入目标文件，不进行代码重排。目标文件已经存在时默认报错；传入 `overwrite: true` 会先保存原文件的内容，撤回时恢复原文件。新创建的注入文件在撤回时会被删除。`id` 可以显式指定补丁 ID，不填写时使用包名和补丁类全名；`version` 默认是 `1.0.0`。

注入记录会保存模板哈希、目标内容哈希和原文件备份。手工修改已经注入的文件后，`compile`、`status`、`verify`、`revert`、`rebuild-index` 以及 `compile --fast` 都会报告文件已被修改，并保持原文件不变。修改模板内容后重新编译，会更新注入文件；如果目标文件原本就存在，原来的备份会继续保留。

## PHP 接口

```php
use Isekai\Patcher\{CompileMode, PatchManager};

$manager = PatchManager::fromConfigFile('isekai-patcher.php');
$analysis = $manager->scan('Demo');
$preview = $manager->compile(dryRun: true, diff: true);
$result = $manager->compile(mode: CompileMode::FAST);
$status = $manager->status();
$check = $manager->verify();
$installed = $manager->getInstalledPatches();
$manager->revert('demo.count');
$manager->revertAll();
$manager->rebuildIndex();
```

`PatchManager::fromConfigFile()` 加载配置文件，并把配置中的相对路径基准设置成配置文件所在目录；也可以直接使用 `new PatchManager($config, $base)`，其中 `$base` 默认为当前目录。`compile()` 的前两个参数分别是 `$dryRun` 和 `$diff`，第三个参数可以传入 `CompileMode::FAST` 或 `CompileMode::FULL`。

命令返回的数组包含 `command`、`files` 和 `dryRun`。`files` 以目标文件相对于 `root` 的路径为键，每项通常包含 `action`、`installed` 和 `removed`。`action` 可能是 `update`、`unchanged`、`cached`、`skip` 或 `forget`；使用 `--diff` 时修改文件的结果中会附带 `diff`，被 `--force` 跳过的文件会附带 `error`，缺少目标文件的结果中还会包含 `backupRetained`。带缓存的编译结果会额外返回 `definitions` 和 `targets` 统计，以及表示是否回退到全量编译的 `fallbackToFull`；保存缓存失败时还会返回 `cacheWarning`。存在多文件规则或者执行 `scan` 时，结果中会包含 `expressions` 报告。

编译或验证失败时会抛出 `RuntimeException`，异常消息说明冲突原因、文件位置或者缺失的资源。所有接口都在同一个排他锁下执行。

### 查询已安装补丁

`$manager->getInstalledPatches()` 返回上一次提交的 `manifest.json` 中记录的补丁，按补丁 ID 分组，不会检查目标文件当前是否存在或内容是否改变。每个补丁包含 `package`、`definition`、`target`、`class`、`member`、`operation`、`version`、`sourceHash` 和 `locations`。对于 `ReplaceConstant` 和 `ReplaceFunction` 规则，还会提供按目标文件分组的 `targets` 字段，其中的值是该规则在各文件中出现的序号。`InjectFile` 记录的 `class` 为 `InjectFile`，`member` 为 `*`，`target` 是注入文件的路径。

### 处理缺失的目标文件

当补丁或索引指向的目标文件不存在时，`PatchManager` 会调用通过 `setMissingTargetHandler()` 注册的回调。回调接收一个 `MissingTarget` 对象，并返回 `MissingTargetAction` 枚举值：

```php
use Isekai\Patcher\{MissingTarget, MissingTargetAction, PatchManager};

$manager = PatchManager::fromConfigFile('isekai-patcher.php');

$manager->setMissingTargetHandler(
    static function (MissingTarget $target): MissingTargetAction {
        if (str_starts_with($target->relativePath, 'extensions/Echo/')
            && !is_dir(__DIR__ . '/extensions/Echo')) {
            return $target->installed
                ? MissingTargetAction::FORGET
                : MissingTargetAction::SKIP;
        }
        return MissingTargetAction::ERROR;
    }
);
$result = $manager->compile();
```

`MissingTarget` 包含以下字段：`relativePath` 是目标文件相对于 `root` 的路径，`packages` 是声明或安装过该目标的包名列表，`installed` 表示索引中是否有该目标的记录，`declared` 表示当前补丁定义是否仍然声明了这个目标，`command` 是正在执行的命令名。

- `MissingTargetAction::ERROR` 是默认行为，会抛出异常并中止本次命令。
- `MissingTargetAction::SKIP` 报告 `action: skip`，保留该目标已有的索引和备份，等目标文件重新出现后继续使用。
- `MissingTargetAction::FORGET` 移除该目标在索引中的记录，报告 `action: forget`，但不会删除已经存在的备份文件，结果中的 `backupRetained` 表示备份是否仍然保留。

这个回调只在目标文件整体缺失时调用；目标文件存在但缺少某个方法或类时仍然会报错。`revert --force` 遇到缺失的目标文件时不会调用回调，而是直接把该文件标记为 `skip` 并保留它的索引记录。

### 其他设置接口

`setForceRevert(bool $force)` 与命令行参数 `--force` 作用相同，用于在撤回时跳过无法规划恢复的文件。

`setAdditionalChangesProvider(callable $provider)` 允许把其他文件和补丁改动放进同一个事务。除了 `scan` 以外的命令在规划完补丁修改后，会在持锁状态下调用这个回调。回调不接收参数，返回“文件路径 => [原内容, 新内容]”的数组，其中 `null` 表示创建或删除文件。新增的修改会和补丁自身的修改一起写入事务日志并提交；如果回调修改的文件与补丁已经规划的修改冲突，会抛出异常。这个回调也会在 `status`、`verify`、`revert` 等命令中调用，所以它应当只负责计算修改，把真正的写入交给 `PatchManager`。

`setPackageResolver(callable $resolver)` 允许在会处理补丁的命令运行前动态决定本次使用的包。回调在加锁并完成事务恢复之后调用，接收 `BuildCache` 对象、当前命令名和已安装补丁列表，返回与配置中 `packages` 结构相同的数组。这个接口适合根据运行环境选择不同的补丁目录；`scan` 的包名过滤会在解析结果之后进行。

## 多文件常量与函数补丁

```php
<?php
use Isekai\Patcher\Attributes\{PatchFiles, ReplaceConstant, ReplaceFunction};
use Example\Runtime as R;

#[PatchFiles(
    directories: ['src', 'plugins'],
    files: ['index.php'],
    include: ['**/*.php'],
    exclude: ['**/vendor/**', '**/tests/**'],
    version: '1.0.0'
)]
#[ReplaceConstant(
    names: ['MW_API', 'MW_ENTRY_POINT'],
    read: [R::class, 'get'],
    defined: 'my_defined',
    constant: 'my_constant',
    define: 'my_define',
    id: 'entry.flags'
)]
#[ReplaceFunction(functions: [
    'header' => 'my_header',
    'get_defined_constants' => 'Example\Runtime::all'
], id: 'entry.functions')]
final class EntryPatch {}
```

这类补丁类上使用一个 `#[PatchFiles]` 属性，以及一个或多个 `#[ReplaceConstant]`、`#[ReplaceFunction]` 属性。`ReplaceConstant` 和 `ReplaceFunction` 都可以重复使用。`PatchFiles` 支持以下参数：

- `files` 和 `directories` 至少要提供一个，路径都相对于项目 `root`。目录必须位于 `sourceDirs` 内；文件也必须位于 `sourceDirs` 或 `sourceFiles` 允许的范围内。
- `include` 默认是 `['**/*.php']`。`exclude` 中的规则优先于包含规则。通配符中 `*` 和 `?` 只匹配单个路径段，`**/` 可以匹配零个或多个目录段，`**` 可以匹配任意内容。显式列出的文件同样要通过包含和排除过滤。
- `recursive` 默认为 `true`，设为 `false` 时只查看 `directories` 直接包含的文件。
- `contains` 是文件内容必须包含的字面量列表，`regex` 是 PCRE 正则表达式列表，`filterMode` 可以是 `any` 或 `all`。没有填写 `contains` 和 `regex` 时，预筛选条件会根据规则中的函数名、常量名以及 `define`、`defined`、`constant` 自动生成；手动填写后会覆盖自动生成的预筛选条件。正则表达式在编译开始前统一检查，写错会中止编译。
- `required` 默认为 `true`。设为 `false` 后，如果某个路径不存在，并且父目录可读、目录项确实不存在，这个路径会被跳过。文件存在但不可读、是符号链接，或者路径试图离开项目根目录时仍然会报错。
- `namespaceFallback` 默认为 `true`。它控制命名空间内的非限定名称是否允许回退到全局函数或常量。扫描会在选中的文件中收集同命名空间的函数、常量声明以及 `define()` 写出的名称；如果发现本地存在同名声明，就跳过这个引用并在报告里记录 `namespace` 问题。扫描范围之外的声明、动态注册和条件加载无法完全推断，把该项设为 `false` 可以跳过所有在命名空间内有回退歧义的写法。
- `version` 默认是 `1.0.0`，`priority` 默认取所属包的优先级；`version` 会写入生成修改的标记，`priority` 用于确定相同位置插入的顺序。

`PatchFiles` 选择文件时会跳过符号链接，也会跳过状态目录、备份目录和补丁定义目录。

`ReplaceFunction` 的 `functions` 是一个映射，把原函数名映射到替换函数名、`"类名::方法名"` 字符串或者数组形式的可调用对象。函数名匹配不区分大小写，并会自动去掉开头的反斜杠；同一个名称在映射中出现多次会报错。替换时只会改写函数调用的名称，参数、空白、注释和命名参数都会保留。方法调用、静态方法调用、字符串和普通注释不会参与替换。通过 `use function` 导入的别名会先解析到原函数名再匹配。替换后的函数需要自行保持参数名称和签名兼容。

`ReplaceConstant` 的 `names` 列出需要处理的常量名。`read`、`defined`、`constant` 和 `define` 至少需要填写一个，值可以是函数名、`"类名::方法名"` 字符串或者数组形式的可调用对象。`read` 用于替换常量的直接读取，生成的形式类似：

```php
/*@ip:0123456789abcdef*/\Example\Runtime::get('MW_API')
```

`defined`、`constant` 和 `define` 会保留原来的参数，只把调用名称换成配置的回调，例如 `defined('MW_API')` 会变成 `\my_defined('MW_API')`。类常量访问、方法调用、字符串和普通注释不参与替换，通过 `use const` 导入的别名会先解析到原常量名。同一节点上，明确配置了对应 `define`、`defined` 或 `constant` 操作的常量规则优先于通用的函数映射；同一层级的多个规则给出不同替换结果时，编译会抛出冲突错误。

默认情况下，`defined`、`constant` 和 `define` 的参数如果不是字符串字面量，会被当作动态名称跳过，`scan` 会在 `issues` 中记录 `dynamic` 问题。把 `dynamic` 设为 `true` 后，这些动态调用也会转发给回调，回调需要自行处理没有列在 `names` 中的常量；常量名是字面量但没有出现在 `names` 中时，仍然不会被替换。

类常量、全局常量、属性默认值、参数默认值、PHP 属性（Attribute）参数、枚举项、静态变量初始化和 `declare` 语句属于编译期常量位置。`unsupported` 默认为 `error`，遇到这些位置时编译会报错；设为 `skip` 时会跳过这些位置，并由 `scan` 在 `issues` 中列出 `unsupported` 问题。静态变量初始化在这里按 PHP 8.1 的规则保守处理。

如果没有显式指定 `id`，多文件规则的默认 ID 由包名、补丁类全名、操作类型和同类操作的序号组成。建议为规则写出稳定的 `id`，这样以后调整顺序时不会把新规则误认为旧规则。

表达式替换会直接写入行内标记，同时在同一份 `.patch.json` 备份中保存 `ip:` 记录。原始代码片段和生成的代码都用 Base64 编码，并使用 xxh128 校验。手工修改生成代码、删除或复制标记、丢失备份时，后续的编译和验证会失败。

代码块补丁优先于函数和常量表达式替换。当表达式替换的范围与代码块补丁覆盖的范围重叠时，这个表达式会被跳过，并在报告的 `warnings` 中记录一条 `expression_block_overlap` 警告，其他替换继续执行。已经由成员补丁覆盖的范围以及补丁新生成的代码不会再次参与表达式替换，所以补丁编写者需要在代码块里直接写出替换后的函数名或常量读取方式。

`scan` 可以用于查看匹配结果，而不会改动文件。`scan --json` 或 `$manager->scan()` 返回的结果中，`expressions` 包含 `scanned`、`prefiltered`、`parsed`、`cached` 和 `matched` 计数，`constants` 和 `functions` 按名称记录替换次数，`locations` 列出每次替换的文件、行号、符号和规则 ID，`issues` 列出被跳过的位置和原因，`warnings` 列出与代码块补丁重叠的表达式。扫描过程不会执行补丁文件中的代码，也不会检查回调函数是否已经加载。完整变更和最终结果可以通过 `compile --dry-run --diff` 预览。

## 编译缓存、完整性与恢复

每个命令都会先取得 `stateDir/lock` 上的排他锁，并在继续之前检查未完成的事务日志。如果上一次提交在中途被中断，非只读命令会先用日志恢复原来的文件内容，再执行本次操作；如果此时运行 `scan`、`status`、`verify` 或 `compile --dry-run` 这类只读命令，会得到 `Pending recovery, run compile` 错误，需要先执行一次会写入的命令。

提交前，所有修改会先收集为“旧内容 -> 新内容”的列表，其中的 PHP 文件会先写入临时文件并调用 `php -l` 检查语法。只要有一个文件语法不合法或者检查失败，整批修改都不会提交。检查通过后，事务日志会记录每个文件的旧内容、权限和预期的新内容摘要，随后逐个替换目标文件、备份文件和索引。如果提交过程中某个文件写入失败，会使用日志把已经替换的文件恢复为旧内容；如果恢复时发现文件被其他程序修改，会报告恢复冲突。提交前还会核对每个文件的实际内容是否仍与规划时读取的旧内容一致，防止覆盖并发修改。

没有变化的文件不会被重写，因此重复执行 `compile` 不会改变目标文件的修改时间。编译时会先把目标文件恢复为未打补丁的状态，再根据当前的补丁定义重新应用全部修改，所以删除补丁定义、去掉某个操作或者缩小选择范围之后，只要执行一次 `compile`，对应的旧标记和备份就会自动清理。`revert <ID或包名>` 和 `revert --all` 可以立即撤回修改；如果补丁定义仍然存在，下一次编译会再次安装它。

`revert --force` 会对无法规划恢复的文件跳过处理，在结果中保留 `action: skip` 和 `error`，同时保留该文件已有的索引和备份，其他文件继续撤回。使用 `--force` 时应该检查结果中的 `skip` 项，确认哪些文件没有被恢复。如果没有使用 `--force`，任何文件出错都会中止整次撤回，不会只撤回一部分。事务提交本身失败时，整批修改仍然会回滚。

`verify` 会检查标记、行内标记、备份文件和注入文件，适合在部署后确认源码是否完整。`rebuild-index` 会从目标文件中的标记和备份重建 `manifest.json`，它要求所有标记和备份都完整可读，不会修改目标文件。如果 `manifest.json` 丢失，也可以直接执行 `compile`，它会在 `sourceDirs` 和 `sourceFiles` 中查找带有标记或已经存在备份的文件并恢复索引。

`compile --fast` 会使用状态目录中的 `fast-cache.json`、`discovery-cache.json` 和 `selector-cache.json` 缓存补丁定义、文件指纹和表达式分析结果。缓存带有配置和 PHP 版本组成的键、当前索引的哈希以及内容校验和；只要配置、PHP 版本、补丁定义、目标文件或备份文件发生变化，对应的缓存项就会失效。即使命中缓存，命令仍然会扫描目录并核对文件内容。缓存缺失、损坏或者与当前索引不匹配时，`--fast` 会自动回退到全量编译，并在结果中返回 `fallbackToFull: true`。

`compile --full` 会忽略已有的增量缓存，重新解析全部内容并在提交成功后更新缓存文件。`compile` 不带 `--fast` 或 `--full` 时执行普通编译，不读取构建缓存，并在成功写入后删除已有的缓存文件；下一次使用 `--fast` 时会重新建立缓存。`--dry-run` 只计算修改，不会保存或删除缓存文件。
