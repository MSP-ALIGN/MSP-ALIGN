<?php
declare(strict_types=1);

namespace Align\Ai;

/**
 * 2.59.0 Small helpers for the JSON schemas AI's answers must follow (Provider::ask 'schema'): only what every provider's strict
 * mode takes. Every property is required and nothing else is allowed; a value that may be missing is an empty string, or null
 * for the few numbers (providers limit how many may be null). What comes back is checked by each caller all the same.
 */
final class Schema
{
    /** An object with exactly these properties. */
    public static function obj(array $props): array
    {
        return ['type' => 'object', 'properties' => $props, 'required' => array_keys($props), 'additionalProperties' => false];
    }

    /** A list of $item. */
    public static function list(array $item): array
    {
        return ['type' => 'array', 'items' => $item];
    }

    /** Text ('' when there's none), or one of $of. */
    public static function text(array $of = []): array
    {
        return ['type' => 'string'] + ($of ? ['enum' => array_values($of)] : []);
    }

    /** A whole number, a number or yes/no ($type: integer, number, boolean), null allowed with $null. */
    public static function value(string $type, bool $null = false): array
    {
        return $null ? ['anyOf' => [['type' => $type], ['type' => 'null']]] : ['type' => $type];
    }
}
