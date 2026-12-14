<?php

namespace App\Support;

/**
 * Address-book tag colours.
 *
 * The RustDesk client stores a tag colour as the opaque ARGB integer of a Flutter `Color`, in a
 * text column. The web forms collect a `#rrggbb` value, so both the console manager and the
 * self-service manager need the same conversion; keeping it here is what stops the two screens
 * from writing different values for the same colour.
 */
final class TagColor
{
    /** The blue the console falls back to when no usable value was supplied. */
    public const DEFAULT_HEX = '1e88e5';

    /**
     * Convert a `#rrggbb` (or bare `rrggbb`) value to the stored ARGB integer string.
     */
    public static function argbFromHex(?string $hex): string
    {
        $hex = ltrim((string) $hex, '#');
        if (preg_match('/^[0-9a-fA-F]{6}$/', $hex) !== 1) {
            $hex = self::DEFAULT_HEX;
        }

        return (string) (0xFF000000 | hexdec($hex));
    }

    /**
     * The `#rrggbb` form of a stored ARGB integer, for editing. Unknown values fall back to the
     * default rather than surfacing an empty colour input.
     */
    public static function hexFromArgb(?string $argb): string
    {
        $value = (int) ((string) $argb !== '' ? (string) $argb : '0');
        $rgb = $value & 0xFFFFFF;

        return sprintf('#%06x', $rgb === 0 ? hexdec(self::DEFAULT_HEX) : $rgb);
    }
}
