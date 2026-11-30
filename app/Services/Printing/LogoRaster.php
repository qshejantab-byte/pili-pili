<?php

namespace App\Services\Printing;

use App\Models\Setting;
use App\Services\LogoStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * Converts the venue logo into the 1-bit raster that thermal printers print (ESC/POS GS v 0).
 * Black and white only (plan §1: logo printed in black and white). Width is a multiple of 8 dots.
 */
final class LogoRaster
{
    /** Printable dots per line at 203 dpi. */
    public const DOTS = [58 => 384, 80 => 576, 112 => 832];

    private const MAX_HEIGHT = 200;

    /** @return array{width_bytes: int, height: int, data: string}|null base64 raster, or null without a logo */
    public static function forPaper(int $paperMm): ?array
    {
        $path = Setting::current()?->logo_path;
        if ($path === null || ! Storage::disk(LogoStore::DISK)->exists($path)) {
            return null;
        }
        $maxWidth = intdiv((int) ((self::DOTS[$paperMm] ?? 576) * 0.6), 8) * 8;

        return Cache::remember("logo-raster:{$path}:{$maxWidth}", now()->addDay(), function () use ($path, $maxWidth) {
            $source = @imagecreatefromstring(Storage::disk(LogoStore::DISK)->get($path));
            if ($source === false) {
                return null;
            }
            [$w, $h] = [imagesx($source), imagesy($source)];
            $scale = min($maxWidth / $w, self::MAX_HEIGHT / $h, 1);
            $width = max(8, intdiv((int) round($w * $scale), 8) * 8);
            $height = max(1, (int) round($h * $scale));

            $canvas = imagecreatetruecolor($width, $height);
            imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
            imagecopyresampled($canvas, $source, 0, 0, 0, 0, $width, $height, $w, $h);

            $bytes = '';
            for ($y = 0; $y < $height; $y++) {
                for ($x = 0; $x < $width; $x += 8) {
                    $byte = 0;
                    for ($bit = 0; $bit < 8; $bit++) {
                        $rgb = imagecolorat($canvas, $x + $bit, $y);
                        $luma = (($rgb >> 16 & 0xFF) * 299 + ($rgb >> 8 & 0xFF) * 587 + ($rgb & 0xFF) * 114) / 1000;
                        if ($luma < 140) {
                            $byte |= 0x80 >> $bit;
                        }
                    }
                    $bytes .= chr($byte);
                }
            }

            return ['width_bytes' => intdiv($width, 8), 'height' => $height, 'data' => base64_encode($bytes)];
        });
    }
}
