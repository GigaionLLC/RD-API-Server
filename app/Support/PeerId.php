<?php

namespace App\Support;

/**
 * How a RustDesk peer ID is shown on screen.
 *
 * The ID is nine digits that a person reads off one device and types into another, so it is
 * displayed in groups of three — 123 456 789 — and offered for copying as the unbroken value.
 * Anything that is not a run of digits (an alias-shaped or imported ID) is returned unchanged,
 * because grouping it would invent structure that is not there.
 */
final class PeerId
{
    /**
     * The ID as it should be read by a person.
     */
    public static function grouped(?string $id, string $separator = ' '): string
    {
        return self::group($id, $separator);
    }

    /**
     * The value a client expects: the same characters, no grouping.
     */
    public static function plain(?string $id): string
    {
        return trim((string) $id);
    }

    private static function group(?string $id, string $separator): string
    {
        $value = self::plain($id);

        if ($value === '' || ! ctype_digit($value) || strlen($value) < 4) {
            return $value;
        }

        // Pad on the left so the first group is the short one: 1 234 567, not 1234 567.
        $padded = str_pad($value, (int) (ceil(strlen($value) / 3) * 3), ' ', STR_PAD_LEFT);
        $groups = str_split($padded, 3);

        return trim(implode($separator, array_map('trim', $groups)));
    }
}
