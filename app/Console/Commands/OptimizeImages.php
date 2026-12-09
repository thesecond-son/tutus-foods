<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Shrinks uploaded photos in place (same path, same format) so pages load faster.
 * Originals are copied to storage/app/image-backups first. Safe to run again:
 * an image that is already small enough is skipped.
 */
class OptimizeImages extends Command
{
    protected $signature = 'images:optimize
        {--max=1920 : Longest side in pixels}
        {--min-kb=150 : Skip files smaller than this}
        {--dry-run : Only report what would change}';

    protected $description = 'Resize and recompress large uploaded images (homepage, products)';

    public function handle(): int
    {
        if (! function_exists('imagecreatefromjpeg')) {
            $this->error('The PHP GD extension is required.');

            return self::FAILURE;
        }

        $max = (int) $this->option('max');
        $minBytes = (int) $this->option('min-kb') * 1024;
        $dry = (bool) $this->option('dry-run');
        $root = storage_path('app/public');
        $backupRoot = storage_path('app/image-backups/'.now()->format('Ymd-His'));
        $before = $after = 0;

        foreach (['homepage', 'products'] as $dir) {
            if (! is_dir("$root/$dir")) {
                continue;
            }

            foreach (File::allFiles("$root/$dir") as $file) {
                $path = $file->getPathname();
                $ext = strtolower($file->getExtension());
                $size = $file->getSize();

                if (! in_array($ext, ['jpg', 'jpeg', 'png', 'webp']) || $size < $minBytes) {
                    continue;
                }

                $new = $this->shrink($path, $ext, $max);
                if ($new === null || strlen($new) >= $size * 0.9) {
                    continue; // not worth it
                }

                $rel = substr($path, strlen($root) + 1);
                $this->line(sprintf('%s  %s KB -> %s KB', $rel, round($size / 1024), round(strlen($new) / 1024)));
                $before += $size;
                $after += strlen($new);

                if (! $dry) {
                    File::ensureDirectoryExists(dirname("$backupRoot/$rel"));
                    File::copy($path, "$backupRoot/$rel");
                    File::put($path, $new);
                }
            }
        }

        $this->info(sprintf('%s: %s KB -> %s KB', $dry ? 'Would save' : 'Saved', round($before / 1024), round($after / 1024)));
        if (! $dry && $before) {
            $this->info("Originals kept in $backupRoot");
        }

        return self::SUCCESS;
    }

    /**
     * EXIF orientation of a JPEG (1 = upright), read without the exif extension.
     * Returns 0 if the file can't be parsed.
     */
    public function jpegOrientation(string $path): int
    {
        $data = @file_get_contents($path, false, null, 0, 131072);
        if ($data === false || substr($data, 0, 2) !== "\xFF\xD8") {
            return 0;
        }

        $pos = 2;
        $len = strlen($data);
        while ($pos + 4 <= $len && $data[$pos] === "\xFF") {
            $marker = ord($data[$pos + 1]);
            $size = unpack('n', substr($data, $pos + 2, 2))[1];
            if ($marker === 0xDA) {
                break; // image data starts: no EXIF found
            }
            if ($marker === 0xE1 && substr($data, $pos + 4, 6) === "Exif\0\0") {
                $tiff = $pos + 10;
                $le = substr($data, $tiff, 2) === 'II';
                $u16 = fn ($o) => unpack($le ? 'v' : 'n', substr($data, $o, 2))[1] ?? 0;
                $u32 = fn ($o) => unpack($le ? 'V' : 'N', substr($data, $o, 4))[1] ?? 0;
                $ifd = $tiff + $u32($tiff + 4);
                $count = $u16($ifd);
                for ($i = 0; $i < $count; $i++) {
                    $entry = $ifd + 2 + $i * 12;
                    if ($entry + 12 > $len) {
                        return 0;
                    }
                    if ($u16($entry) === 0x0112) {
                        return $u16($entry + 8);
                    }
                }

                return 1;
            }
            $pos += 2 + $size;
        }

        return 1;
    }

    /** Returns the re-encoded image bytes, or null if it could not be read. */
    protected function shrink(string $path, string $ext, int $max): ?string
    {
        $img = match ($ext) {
            'jpg', 'jpeg' => @imagecreatefromjpeg($path),
            'png' => @imagecreatefrompng($path),
            'webp' => @imagecreatefromwebp($path),
        };
        if (! $img) {
            return null;
        }

        // Re-encoding drops the camera's rotation tag, so apply it to the pixels first.
        if (in_array($ext, ['jpg', 'jpeg'])) {
            $orientation = $this->jpegOrientation($path);
            if (! in_array($orientation, [1, 3, 6, 8])) {
                imagedestroy($img);

                return null; // mirrored or unreadable: leave it alone
            }
            $angle = [1 => 0, 3 => 180, 6 => -90, 8 => 90][$orientation];
            if ($angle) {
                $img = imagerotate($img, $angle, 0);
            }
        }

        $w = imagesx($img);
        $h = imagesy($img);
        $scale = min(1, $max / max($w, $h));

        if ($scale < 1) {
            $nw = (int) round($w * $scale);
            $nh = (int) round($h * $scale);
            $resized = imagecreatetruecolor($nw, $nh);
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
            imagecopyresampled($resized, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
            imagedestroy($img);
            $img = $resized;
        } else {
            imagesavealpha($img, true);
        }

        ob_start();
        match ($ext) {
            'jpg', 'jpeg' => imagejpeg($img, null, 82),
            'png' => imagepng($img, null, 9),
            'webp' => imagewebp($img, null, 80),
        };
        imagedestroy($img);

        return ob_get_clean();
    }
}
