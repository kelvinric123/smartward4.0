<?php

namespace App\Support;

use Throwable;

/**
 * Whether a logo needs drawing dark to show on white paper.
 *
 * Hospitals often upload a white mark made for the coloured navbar; on a
 * printed sheet it all but vanishes. A logo counts as light when it has a
 * transparent background and what is drawn on it is mostly near-white. A logo
 * with its own (opaque) background, or one in colour, is left as it is.
 */
final class PrintLogo
{
    /** Average brightness (0-255) of the drawn pixels above which a logo counts as light. */
    private const LIGHT_LUMINANCE = 200;

    /** Share of see-through pixels a logo needs before it counts as having no background. */
    private const MIN_TRANSPARENT_SHARE = 0.05;

    public static function isLight(?string $path): bool
    {
        if ($path === null || !is_file($path) || !function_exists('imagecreatefromstring')) {
            return false;
        }

        try {
            $source = @imagecreatefromstring((string) file_get_contents($path));
            if ($source === false) {
                return false; // SVG or another format GD cannot read
            }

            // A small copy is plenty to judge the colours and keeps this quick
            $width = 64;
            $height = max(1, (int) round($width * imagesy($source) / max(1, imagesx($source))));
            $sample = imagecreatetruecolor($width, $height);
            imagealphablending($sample, false);
            imagesavealpha($sample, true);
            imagefill($sample, 0, 0, imagecolorallocatealpha($sample, 0, 0, 0, 127));
            imagecopyresampled($sample, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));

            $pixels = 0;
            $transparent = 0;
            $luminance = 0.0;
            $weight = 0.0;
            for ($y = 0; $y < $height; $y++) {
                for ($x = 0; $x < $width; $x++) {
                    $pixels++;
                    $rgba = imagecolorat($sample, $x, $y);
                    $alpha = ($rgba >> 24) & 0x7F; // 0 opaque .. 127 clear
                    if ($alpha >= 120) {
                        $transparent++;
                        continue;
                    }
                    $opacity = 1 - $alpha / 127;
                    $luminance += (0.2126 * (($rgba >> 16) & 0xFF) + 0.7152 * (($rgba >> 8) & 0xFF) + 0.0722 * ($rgba & 0xFF)) * $opacity;
                    $weight += $opacity;
                }
            }

            if ($weight <= 0 || $transparent / $pixels < self::MIN_TRANSPARENT_SHARE) {
                return false;
            }

            return $luminance / $weight > self::LIGHT_LUMINANCE;
        } catch (Throwable) {
            return false;
        }
    }
}
