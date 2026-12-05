<?php

namespace App\Support;

use GdImage;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Spec 7.8 "strip EXIF" (6-R7, 6-D2), GD only. JPEG, PNG and WebP are re-encoded in their own format, which drops every
 * metadata block (JPEG gets its EXIF orientation applied first); a GIF loses its comment and application blocks (XMP)
 * but keeps its image data and animation loop; BMP carries no metadata and is kept byte for byte. Any other raster image
 * is refused: we can't remove its location data. Not images (and SVG, a text format) pass untouched.
 * shortcut: video (MP4/MOV) location metadata is kept; strip it when ffmpeg or a package is approved.
 */
class ImageCleaner
{
    private const REENCODE = ['image/jpeg', 'image/png', 'image/webp'];

    private const KEEP = ['image/gif', 'image/bmp', 'image/x-ms-bmp'];

    private const THUMB_SIDE = 480;

    /** ftyp brands of still and sequence images that can carry EXIF we can't remove (HEIF/HEIC, AVIF, MIAF, JPEG XL). */
    private const HEIF_BRANDS = ['heic', 'heix', 'hevc', 'hevx', 'heim', 'heis', 'hevm', 'hevs', 'mif1', 'mif2', 'msf1', 'miaf', 'avif', 'avis', 'avci', 'avcs', 'jxl '];

    /**
     * Cleans the file at $path in place. Messages are the end of a sentence that starts with the file's name.
     *
     * @return array{mime: string, thumb: ?string} the type, and a temp WebP thumbnail the caller moves or deletes
     */
    public function clean(string $path, string $mime): array
    {
        // From the bytes too: an older libmagic calls HEIC application/octet-stream, which would keep its GPS.
        if ($this->heifFamily($path)) {
            throw $this->cantClean();
        }
        if (! str_starts_with($mime, 'image/') || $mime === 'image/svg+xml') {
            return ['mime' => $mime, 'thumb' => null];
        }
        if (! in_array($mime, [...self::REENCODE, ...self::KEEP], true) || ($mime === 'image/webp' && $this->animated($path))) {
            throw $this->cantClean();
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
            // In its own call, so every GD image and the GIF buffers are freed before the limit goes back down.
            return ['mime' => $mime, 'thumb' => $this->decodeAndClean($path, $mime)];
        } finally {
            // With bundled libgd an image still held (an exception's trace) counts toward usage and the lower limit is
            // refused with a warning; never let that turn the upload into a 500 (the limit then stays raised for this request).
            $raise && @ini_set('memory_limit', $limit);
        }
    }

    /** @return string the thumbnail's temp path */
    private function decodeAndClean(string $path, string $mime): string
    {
        // Inside the raised limit: it holds the file and its stripped copy.
        $mime === 'image/gif' && $this->stripGif($path);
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

        return $this->thumb($img);
    }

    /**
     * Rewrites the GIF at $path without comment extensions and application extensions other than the animation loop
     * (NETSCAPE2.0, ANIMEXTS1.0); graphic control, plain text and image blocks are kept as they are. A GIF that doesn't
     * parse block by block to its trailer, with nothing after it, is refused. Protected only so a test can see when it runs.
     */
    protected function stripGif(string $path): void
    {
        $b = (string) file_get_contents($path);
        $n = strlen($b);
        if ($n < 13 || ! in_array(substr($b, 0, 6), ['GIF87a', 'GIF89a'], true)) {
            throw $this->unreadable();
        }
        // Header, logical screen descriptor and the global color table.
        $pos = 13 + $this->colorTable(ord($b[10]));
        $out = substr($b, 0, $pos);
        while (true) {
            $start = $pos;
            $byte = $b[$pos] ?? null;
            if ($byte === "\x3B" && $pos === $n - 1) {
                $out .= "\x3B";
                // A short write would leave a truncated GIF to decode and store.
                @file_put_contents($path, $out) === strlen($out) || throw new RuntimeException('Could not write the cleaned GIF.');

                return;
            }
            if ($byte === "\x2C" && $pos + 11 <= $n) {
                // Image descriptor, local color table, LZW minimum code size, then the data sub-blocks.
                $pos = $this->subBlocks($b, $pos + 10 + $this->colorTable(ord($b[$pos + 9])) + 1);
                $out .= substr($b, $start, $pos - $start);
            } elseif ($byte === "\x21" && $pos + 2 <= $n) {
                $label = $b[$pos + 1];
                $pos = $this->subBlocks($b, $pos + 2);
                $keep = $label === "\xF9" || $label === "\x01"
                    || ($label === "\xFF" && in_array(substr($b, $start + 2, 12), ["\x0BNETSCAPE2.0", "\x0BANIMEXTS1.0"], true));
                $keep && $out .= substr($b, $start, $pos - $start);
            } else {
                throw $this->unreadable();
            }
        }
    }

    /** Bytes of the color table a GIF flags byte announces. */
    private function colorTable(int $flags): int
    {
        return $flags & 0x80 ? 3 * (2 << ($flags & 7)) : 0;
    }

    /** The position after the sub-blocks starting at $pos (each a length byte and that many bytes, ended by a 0). */
    private function subBlocks(string $b, int $pos): int
    {
        while (true) {
            if ($pos >= strlen($b)) {
                throw $this->unreadable();
            }
            $length = ord($b[$pos]);
            $pos += 1 + $length;
            if ($length === 0) {
                return $pos;
            }
        }
    }

    private function cantClean(): ValidationException
    {
        return ValidationException::withMessages(['file' => "can't be uploaded: convert it to JPEG or PNG first (we remove location data from photos and can't for this type)."]);
    }

    /** An ISO-BMFF file (an ftyp box at offset 4) whose major or compatible brands name a HEIF, AVIF or JPEG XL image. */
    private function heifFamily(string $path): bool
    {
        $head = (string) file_get_contents($path, length: 256);
        if (strlen($head) < 16 || substr($head, 4, 4) !== 'ftyp') {
            return false;
        }
        $end = min(strlen($head), max(16, unpack('N', $head)[1]));
        $brands = [substr($head, 8, 4), ...str_split(substr($head, 16, $end - 16), 4)];

        return (bool) array_intersect($brands, self::HEIF_BRANDS);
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
        if (! imagewebp($thumb, $path, 80)) {
            @unlink($path);
            throw $this->unreadable();
        }

        return $path;
    }
}
