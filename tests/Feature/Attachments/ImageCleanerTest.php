<?php

use App\Models\User;
use App\Services\AttachmentService;
use App\Support\ImageCleaner;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

// Spec 7.8 "strip EXIF" (6-R7, 6-D2; Review Focus 5): metadata is really gone, and a huge image is refused before decoding.

/** A big-endian EXIF APP1 segment: Orientation $orientation and a GPS IFD with GPSLatitudeRef "N", built by hand. */
function exifSegment(int $orientation): string
{
    $tiff = "MM\x00\x2A".pack('N', 8)
        .pack('n', 2)
        .pack('nnN', 0x0112, 3, 1).pack('nn', $orientation, 0)
        .pack('nnNN', 0x8825, 4, 1, 38)
        .pack('N', 0)
        .pack('n', 1).pack('nnN', 0x0001, 2, 2)."N\x00\x00\x00".pack('N', 0);
    $body = "Exif\x00\x00".$tiff;

    return "\xFF\xE1".pack('n', strlen($body) + 2).$body;
}

/** $png with a tEXt chunk before IEND. */
function withTextChunk(string $png, string $text): string
{
    $chunk = pack('N', strlen($text)).'tEXt'.$text.pack('N', crc32('tEXt'.$text));

    return substr($png, 0, -12).$chunk.substr($png, -12);
}

beforeEach(function () {
    Storage::fake('attachments');
    $this->ann = User::factory()->create();
    makeWorkspace($this->ann, 'acme');
    $this->issue = makeIssue(makeProject($this->ann, 'WEB'), $this->ann);
    $this->store = fn (string $name, string $bytes) => app(AttachmentService::class)->store($this->issue, $this->ann, UploadedFile::fake()->createWithContent($name, $bytes), $name);
    $this->tmp = function (string $bytes) {
        $path = tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($path, $bytes);

        return $path;
    };
});

test('a JPEG with GPS and orientation 6 is stored rotated, and neither it nor its thumbnail keeps any EXIF', function () {
    $jpeg = imageBytes('jpeg', 40, 20);
    $tagged = substr($jpeg, 0, 2).exifSegment(6).substr($jpeg, 2);
    $before = exif_read_data(($this->tmp)($tagged));
    expect($before['Orientation'])->toBe(6)->and($before['GPSLatitudeRef'])->toBe('N');

    $a = ($this->store)('photo.jpg', $tagged);

    foreach ([$a->path, $a->thumb_path] as $path) {
        $file = ($this->tmp)(Storage::disk('attachments')->get($path));
        $exif = @exif_read_data($file);
        expect($exif['GPSLatitudeRef'] ?? null)->toBeNull()->and($exif['Orientation'] ?? null)->toBeNull()
            ->and(array_slice(getimagesize($file), 0, 2))->toBe([20, 40]);
    }
    expect(Storage::disk('attachments')->get($a->path))->not->toContain('Exif');
});

test('a PNG loses its tEXt chunk and keeps its alpha', function () {
    $a = ($this->store)('shot.png', withTextChunk(imageBytes('png'), "Comment\x00GPS 51.5N secret"));

    $stored = Storage::disk('attachments')->get($a->path);
    $img = imagecreatefromstring($stored);
    expect($stored)->not->toContain('tEXt')->and($stored)->not->toContain('secret')
        ->and(imagecolorsforindex($img, imagecolorat($img, 39, 10))['alpha'])->toBe(60);
});

test('a GIF with no metadata blocks is kept byte for byte, with a thumbnail', function () {
    $gif = imageBytes('gif');
    $a = ($this->store)('a.gif', $gif);

    expect(Storage::disk('attachments')->get($a->path))->toBe($gif)->and($a->thumb_path)->not->toBeNull();
});

test('a PNG whose header claims 100,000 x 100,000 is refused before decoding', function () {
    $ihdr = pack('NN', 100_000, 100_000)."\x08\x06\x00\x00\x00";
    $png = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.$ihdr.pack('N', crc32('IHDR'.$ihdr)).str_repeat("\0", 64);
    memory_reset_peak_usage();
    $start = memory_get_usage();

    expect(fn () => ($this->store)('huge.png', $png))
        ->toThrow(ValidationException::class, 'WEB-1: huge.png is 10,000 megapixels; the largest image is 50.');
    expect(memory_get_peak_usage() - $start)->toBeLessThan(16 * 1024 * 1024)
        ->and(Storage::disk('attachments')->allFiles())->toBe([]);
});

test('the cleaner refuses what GD can\'t clean, and leaves other files alone', function () {
    $cleaner = app(ImageCleaner::class);

    expect(fn () => $cleaner->clean(($this->tmp)("II*\0\x08\0\0\0"), 'image/tiff'))->toThrow(ValidationException::class, "can't be uploaded: convert it to JPEG or PNG first");
    expect(fn () => $cleaner->clean(($this->tmp)('not a jpeg'), 'image/jpeg'))->toThrow(ValidationException::class, "can't be read as an image");
    expect($cleaner->clean(($this->tmp)('<svg/>'), 'image/svg+xml'))->toBe(['mime' => 'image/svg+xml', 'thumb' => null])
        ->and($cleaner->clean(($this->tmp)('%PDF-1.4'), 'application/pdf'))->toBe(['mime' => 'application/pdf', 'thumb' => null]);
});

test('the ftyp brand check does not depend on finfo: HEIF and AVIF brands are refused even as application/octet-stream', function (string $brands) {
    expect(fn () => app(ImageCleaner::class)->clean(($this->tmp)("\0\0\0\x18ftyp{$brands}".str_repeat("\0", 32)), 'application/octet-stream'))
        ->toThrow(ValidationException::class, "can't be uploaded");
})->with(['heic' => ["heic\0\0\0\0mif1heic"], 'compatible mif1' => ["xxxx\0\0\0\0isommif1"], 'avif' => ["avif\0\0\0\0avifmiaf"]]);

test('an MP4 (ftyp isom/mp42) is not mistaken for a photo', function () {
    expect(app(ImageCleaner::class)->clean(($this->tmp)("\0\0\0\x18ftypmp42\0\0\0\0mp42isom".str_repeat("\0", 32)), 'video/mp4'))->toBe(['mime' => 'video/mp4', 'thumb' => null]);
});

/** A limit under 512M the cleaner must raise, but above what this process already holds (a full suite run is past 256M). */
function lowLimit(): string
{
    $mb = max(256, intdiv(memory_get_usage(true), 1048576) + 64);
    $mb < 512 || test()->markTestSkipped("The process already holds {$mb} MB; no limit under 512M is left to test.");

    return "{$mb}M";
}

test('memory_limit is raised only around the decode and is back afterwards, also when the image is large', function () {
    // Built before the limit is lowered: the fixture's own 48 MB, on top of what a full suite run already holds, goes over it.
    $path = ($this->tmp)(imageBytes('jpeg', 4000, 3000));
    $before = ini_get('memory_limit');
    ini_set('memory_limit', $low = lowLimit());
    try {
        $result = app(ImageCleaner::class)->clean($path, 'image/jpeg');

        expect(ini_get('memory_limit'))->toBe($low)->and($result['thumb'])->toBeFile();
        // A refusal after the raise restores it too.
        expect(fn () => app(ImageCleaner::class)->clean(($this->tmp)('not a jpeg but '.str_repeat('x', 100)), 'image/jpeg'))->toThrow(ValidationException::class);
        expect(ini_get('memory_limit'))->toBe($low);
    } finally {
        ini_set('memory_limit', $before);
    }
});

/** $gif with $blocks inserted right after its header, logical screen descriptor and global color table. */
function gifWithBlocks(string $gif, string $blocks): string
{
    $at = 13 + (ord($gif[10]) & 0x80 ? 3 * (2 << (ord($gif[10]) & 7)) : 0);

    return substr($gif, 0, $at).$blocks.substr($gif, $at);
}

test('a GIF loses its XMP and comment blocks, keeps its NETSCAPE2.0 loop and every byte of image data', function () {
    $gif = imageBytes('gif');
    $loop = "\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00";
    $xmpData = '<x:xmpmeta><exif:GPSLatitude>51,30.0N</exif:GPSLatitude></x:xmpmeta>';
    $xmp = "\x21\xFF\x0BXMP DataXMP".chr(strlen($xmpData)).$xmpData."\x00";
    $comment = "\x21\xFE\x0Esecret comment\x00";
    $control = "\x21\xF9\x04\x00\x0A\x00\x00\x00";

    $a = ($this->store)('anim.gif', gifWithBlocks($gif, $loop.$xmp.$comment.$control));

    $stored = Storage::disk('attachments')->get($a->path);
    expect($stored)->toBe(gifWithBlocks($gif, $loop.$control))
        ->and($stored)->not->toContain('GPSLatitude')->not->toContain('secret')
        ->and(imagecreatefromstring($stored))->toBeInstanceOf(GdImage::class)
        ->and($a->size)->toBe(strlen($stored));
});

test('a GIF that does not parse to its trailer is refused, and nothing is stored', function (string $bytes) {
    expect(fn () => ($this->store)('bad.gif', $bytes))->toThrow(ValidationException::class, "WEB-1: bad.gif can't be read as an image.");
    expect(Storage::disk('attachments')->allFiles())->toBe([]);
})->with([
    'truncated' => [substr(imageBytes('gif'), 0, -10)],
    'no trailer' => [substr(imageBytes('gif'), 0, -1)],
    'data after the trailer' => [imageBytes('gif').'<html><script>x</script>'],
    'unknown block' => [gifWithBlocks(imageBytes('gif'), "\x99")],
]);

test('a GIF is stripped with memory_limit already raised, and the limit is back afterwards', function () {
    $cleaner = new class extends ImageCleaner
    {
        public ?string $seen = null;

        protected function stripGif(string $path): void
        {
            $this->seen = ini_get('memory_limit');
            parent::stripGif($path);
        }
    };
    $before = ini_get('memory_limit');
    ini_set('memory_limit', $low = lowLimit());
    try {
        $cleaner->clean(($this->tmp)(imageBytes('gif')), 'image/gif');

        expect($cleaner->seen)->toBe('512M')->and(ini_get('memory_limit'))->toBe($low);
    } finally {
        ini_set('memory_limit', $before);
    }
});

test('a stripped GIF that can\'t be written back is an error, never decoded half-written', function () {
    $path = ($this->tmp)(imageBytes('gif'));
    chmod($path, 0444);

    expect(fn () => app(ImageCleaner::class)->clean($path, 'image/gif'))->toThrow(RuntimeException::class, 'Could not write the cleaned GIF.');
    expect(file_get_contents($path))->toBe(imageBytes('gif'));
});
