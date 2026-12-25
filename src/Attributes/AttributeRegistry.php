<?php
namespace Isekai\Patcher\Attributes;

use RuntimeException;

/**
 * Central registry of attributes recognized by the patch parser.
 *
 * The namespace prefix is derived from this class's namespace and the allowed attribute classes are referenced
 * through class constants, so adding or renaming an attribute only requires updating one list.
 */
final class AttributeRegistry
{
    /** @var list<class-string> */
    private const ATTRIBUTES = [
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

    /**
     * Return the fully qualified attribute class for a patch attribute, null for unrelated attributes.
     *
     * @throws RuntimeException When the name belongs to the Patcher attribute namespace but is not registered.
     */
    public static function resolve(string $type): ?string
    {
        $type = ltrim($type, '\\');
        if (!self::isPatcherAttribute($type)) {
            return null;
        }
        if (!in_array($type, self::ATTRIBUTES, true)) {
            throw new RuntimeException("Unknown patch attribute $type");
        }
        return $type;
    }

    /**
     * Check whether a class name belongs to the Patcher attribute namespace.
     */
    public static function isPatcherAttribute(string $type): bool
    {
        return str_starts_with(ltrim($type, '\\'), __NAMESPACE__.'\\');
    }
}
