<?php

declare(strict_types=1);

namespace JustinHoltWeb\Legs\Helpers;

use JustinHoltWeb\Legs\Elements\Table;
use JustinHoltWeb\Legs\Fields\TableField;

/**
 * Legs 5's class names, which Craft stores (the element type, the field type), mapped to Legs 6's.
 *
 * Used by the Craft 6 upgrade migration. A Legs 5 class name is a whole stored value, and no
 * other plugin's value can equal one, so values are replaced only on an exact match.
 */
final class LegacyClassMap
{
    public const array MAP = [
        'justinholtweb\\legs\\elements\\Table' => Table::class,
        'justinholtweb\\legs\\fields\\TableField' => TableField::class,
    ];

    public static function className(string $value): string
    {
        return self::MAP[$value] ?? $value;
    }

    /**
     * Replaces Legs 5 class names anywhere in a stored value: plain strings, array keys
     * (`elementSources.<class>`), nested arrays (project config, including its `__assoc__` pairs)
     * and JSON held in a string.
     */
    public static function replace(mixed $value): mixed
    {
        if (is_string($value)) {
            if (isset(self::MAP[$value])) {
                return self::MAP[$value];
            }

            $trimmed = ltrim($value);

            if (($trimmed[0] ?? '') === '{' || ($trimmed[0] ?? '') === '[') {
                if (! str_contains($value, 'justinholtweb') || ! json_validate($value)) {
                    return $value;
                }

                $decoded = json_decode($value, true);
                $updated = self::replace($decoded);

                return $updated === $decoded ? $value : (string) json_encode($updated, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
            }

            return $value;
        }

        if (! is_array($value)) {
            return $value;
        }

        $updated = [];

        foreach ($value as $key => $item) {
            $updated[is_string($key) ? self::className($key) : $key] = self::replace($item);
        }

        return $updated;
    }
}
