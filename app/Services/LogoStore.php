<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Stores the venue logo as a clean PNG (max 512 px wide, transparency flattened on white).
 * Re-encoding with GD drops metadata and anything hidden in the upload; white backgrounds print
 * correctly on thermal printers later (phase 3).
 */
final class LogoStore
{
    public const DISK = 'local';

    public const MAX_WIDTH = 512;

    public function store(UploadedFile $file): string
    {
        $source = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        if ($source === false) {
            throw ValidationException::withMessages(['logo' => __('pos.validation.logo_unreadable')]);
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, self::MAX_WIDTH / $width);
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));

        $canvas = imagecreatetruecolor($newWidth, $newHeight);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        ob_start();
        imagepng($canvas, null, 9);
        $png = (string) ob_get_clean();

        $path = 'venue/logo-'.Str::random(16).'.png';
        Storage::disk(self::DISK)->put($path, $png);

        return $path;
    }

    public function delete(?string $path): void
    {
        if ($path !== null && str_starts_with($path, 'venue/')) {
            Storage::disk(self::DISK)->delete($path);
        }
    }
}
