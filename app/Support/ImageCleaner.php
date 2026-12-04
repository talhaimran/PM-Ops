<?php

namespace App\Support;

use GdImage;
use Illuminate\Validation\ValidationException;

/**
 * Spec 7.8 "strip EXIF" (6-R7, 6-D2), GD only. JPEG, PNG and WebP are re-encoded in their own format, which drops every
 * metadata block (JPEG gets its EXIF orientation applied first); GIF and BMP carry no EXIF and are kept byte for byte.
 * Any other raster image is refused: we can't remove its location data. Not images (and SVG, a text format) pass untouched.
 * shortcut: GIF comment/XMP extension blocks are kept, strip them if anyone asks.
 */
class ImageCleaner
{
    private const REENCODE = ['image/jpeg', 'image/png', 'image/webp'];

    private const KEEP = ['image/gif', 'image/bmp', 'image/x-ms-bmp'];

    private const THUMB_SIDE = 480;

    /**
     * Cleans the file at $path in place. Messages are the end of a sentence that starts with the file's name.
     *
     * @return array{mime: string, thumb: ?string} the type, and a temp WebP thumbnail the caller moves or deletes
     */
    public function clean(string $path, string $mime): array
    {
        if (! str_starts_with($mime, 'image/') || $mime === 'image/svg+xml') {
            return ['mime' => $mime, 'thumb' => null];
        }
        if (! in_array($mime, [...self::REENCODE, ...self::KEEP], true) || ($mime === 'image/webp' && $this->animated($path))) {
            throw ValidationException::withMessages(['file' => "can't be uploaded: convert it to JPEG or PNG first (we remove location data from photos and can't for this type)."]);
        }
        // From the header only, before anything is decoded.
        $size = @getimagesize($path);
        if (! $size) {
            throw $this->unreadable();
        }
        $max = (int) config('pm.image_max_pixels');
        if ($max < $size[0] * $size[1]) {
            throw ValidationException::withMessages(['file' => 'is '.number_format(ceil($size[0] * $size[1] / 1_000_000)).' megapixels; the largest image is '.number_format($max / 1_000_000).'.']);
        }

        $limit = ini_get('memory_limit');
        $raise = $limit !== '-1' && ini_parse_quantity($limit) < 512 * 1024 * 1024;
        $raise && ini_set('memory_limit', '512M');
        try {
            $img = match ($mime) {
                'image/jpeg' => @imagecreatefromjpeg($path),
                'image/png' => @imagecreatefrompng($path),
                'image/webp' => @imagecreatefromwebp($path),
                'image/gif' => @imagecreatefromgif($path),
                default => @imagecreatefrombmp($path),
            };
            if (! $img) {
                throw $this->unreadable();
            }
            if ($mime === 'image/jpeg') {
                $img = $this->orient($img, (int) ((@exif_read_data($path) ?: [])['Orientation'] ?? 1));
            }
            if (in_array($mime, self::REENCODE, true)) {
                $this->encode($img, $mime, $path);
            }

            return ['mime' => $mime, 'thumb' => $this->thumb($img)];
        } finally {
            $raise && ini_set('memory_limit', $limit);
        }
    }

    private function unreadable(): ValidationException
    {
        return ValidationException::withMessages(['file' => "can't be read as an image."]);
    }

    /** A VP8X header with the animation flag. */
    private function animated(string $path): bool
    {
        $head = (string) file_get_contents($path, length: 21);

        return substr($head, 12, 4) === 'VP8X' && strlen($head) === 21 && (ord($head[20]) & 0x02);
    }

    /** EXIF orientation 2..8 applied, so the picture looks the same once the tag is gone. */
    private function orient(GdImage $img, int $orientation): GdImage
    {
        in_array($orientation, [2, 7], true) && imageflip($img, IMG_FLIP_HORIZONTAL);
        in_array($orientation, [4, 5], true) && imageflip($img, IMG_FLIP_VERTICAL);

        return match ($orientation) {
            3 => imagerotate($img, 180, 0),
            5, 6, 7 => imagerotate($img, -90, 0),
            8 => imagerotate($img, 90, 0),
            default => $img,
        };
    }

    private function encode(GdImage $img, string $mime, string $path): void
    {
        imagesavealpha($img, true);
        $ok = match ($mime) {
            'image/jpeg' => imagejpeg($img, $path, 90),
            'image/png' => imagepng($img, $path),
            default => imagewebp($img, $path, 90),
        };
        if (! $ok) {
            throw $this->unreadable();
        }
    }

    /** A WebP, longest side THUMB_SIDE (smaller images keep their size), alpha kept. */
    private function thumb(GdImage $img): string
    {
        imagepalettetotruecolor($img);
        $scale = min(1, self::THUMB_SIDE / max(imagesx($img), imagesy($img)));
        $thumb = $scale < 1 ? imagescale($img, max(1, (int) round(imagesx($img) * $scale)), max(1, (int) round(imagesy($img) * $scale))) : $img;
        imagealphablending($thumb, false);
        imagesavealpha($thumb, true);
        $path = tempnam(sys_get_temp_dir(), 'pm-thumb');
        imagewebp($thumb, $path, 80);

        return $path;
    }
}
