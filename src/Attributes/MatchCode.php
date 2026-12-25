<?php
namespace Isekai\Patcher\Attributes;

/**
 * Declares a patch method as a source of anchor code for matchMethod lookups.
 *
 * The method is not applied to the target; its body is used as the match text for InsertBefore, InsertAfter,
 * ReplaceCode, and related operations.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::TARGET_PROPERTY | \Attribute::TARGET_CLASS_CONSTANT)]
final class MatchCode {}
