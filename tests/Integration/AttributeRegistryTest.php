<?php

use Isekai\Patcher\Attributes\{
    Add,
    AttributeRegistry,
    HookBefore,
    HookBeforeReturn,
    InjectFile,
    InsertAfter,
    InsertBefore,
    InsertBeforeScript,
    MatchCode,
    Patch,
    PatchFiles,
    Remove,
    Replace,
    ReplaceCode,
    ReplaceConstant,
    ReplaceFunction
};
use PHPUnit\Framework\TestCase;

class AttributeRegistryTest extends TestCase {
    public function testResolvesRegisteredAttributes(): void {
        $attributes = [
            Patch::class,
            Add::class,
            HookBefore::class,
            HookBeforeReturn::class,
            InsertBefore::class,
            InsertAfter::class,
            Replace::class,
            ReplaceCode::class,
            MatchCode::class,
            Remove::class,
            PatchFiles::class,
            ReplaceConstant::class,
            ReplaceFunction::class,
            InsertBeforeScript::class,
            InjectFile::class,
        ];
        foreach ($attributes as $attribute) {
            self::assertSame($attribute, AttributeRegistry::resolve($attribute));
            self::assertSame($attribute, AttributeRegistry::resolve('\\' . $attribute));
            self::assertTrue(AttributeRegistry::isPatcherAttribute($attribute));
            self::assertTrue(AttributeRegistry::isPatcherAttribute('\\' . $attribute));
        }
    }

    public function testIgnoresUnrelatedAttributes(): void {
        self::assertNull(AttributeRegistry::resolve('Example\\OtherAttribute'));
        self::assertNull(AttributeRegistry::resolve('\\Example\\Patch'));
        self::assertFalse(AttributeRegistry::isPatcherAttribute('Example\\Patch'));
        self::assertFalse(AttributeRegistry::isPatcherAttribute(''));
    }

    public function testRejectsUnknownPatcherAttribute(): void {
        foreach ([
            'Isekai\\Patcher\\Attributes\\UnknownAttribute',
            '\\Isekai\\Patcher\\Attributes\\UnknownAttribute',
        ] as $type) {
            try {
                AttributeRegistry::resolve($type);
                self::fail("Expected $type to be rejected");
            } catch (RuntimeException $e) {
                self::assertStringContainsString('Unknown patch attribute', $e->getMessage());
                self::assertStringContainsString('UnknownAttribute', $e->getMessage());
            }
        }
    }
}
