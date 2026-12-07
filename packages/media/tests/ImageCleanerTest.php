<?php

declare(strict_types=1);

namespace Quire\Media\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quire\Media\Internal\Image\ImageCleaner;
use Quire\Media\Internal\Image\UnreadableImageException;

/**
 * The fixtures carry a phone's metadata (made by Fixtures/make-fixtures.sh): a GPS position, a serial
 * number, the time, the artist, XMP and IPTC with a city, comments, and in the JPEGs a thumbnail of the
 * uncropped photo. Only what draws the image, its color profile and its orientation may stay.
 */
final class ImageCleanerTest extends TestCase
{
    /** What the fixtures say that a cleaned image must not */
    private const array SECRETS = ['SN123456789', 'Ada Lovelace', 'Ohrid', 'secret comment', 'Acme', 'Phone 9', '2026:05:01', 'GPS', 'http://ns.adobe.com/xap', 'Photoshop 3.0', 'XMP DataXMP'];

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function images(): iterable
    {
        yield 'JPEG' => ['photo.jpg', 'image/jpeg'];
        yield 'progressive JPEG' => ['photo-progressive.jpg', 'image/jpeg'];
        yield 'PNG' => ['photo.png', 'image/png'];
        yield 'WebP' => ['photo.webp', 'image/webp'];
        yield 'animated GIF' => ['anim.gif', 'image/gif'];
    }

    #[DataProvider('images')]
    public function testOnlyWhatDrawsTheImageStays(string $file, string $type): void
    {
        $before = $this->fixture($file);
        $after = new ImageCleaner()->clean($before, $type);

        self::assertNotSame([], array_filter(self::SECRETS, static fn (string $secret): bool => str_contains($before, $secret)), 'The fixture has metadata to remove.');

        foreach (self::SECRETS as $secret) {
            self::assertStringNotContainsString($secret, $after, $file);
        }

        $size = getimagesizefromstring($after);
        self::assertIsArray($size, 'Still an image.');
        self::assertSame([$type, getimagesizefromstring($before)[0] ?? null], [$size['mime'], $size[0]]);
        self::assertSame($after, new ImageCleaner()->clean($after, $type), 'Cleaning twice changes nothing.');
    }

    public function testTheThumbnailOfTheUncroppedPhotoGoes(): void
    {
        $before = $this->fixture('photo.jpg');
        $after = new ImageCleaner()->clean($before, 'image/jpeg');

        // A JPEG within the JPEG: the thumbnail's own start-of-image marker
        self::assertGreaterThan(1, substr_count($before, "\xFF\xD8\xFF"), 'The fixture has a thumbnail.');
        self::assertSame(1, substr_count($after, "\xFF\xD8\xFF"));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function orientations(): iterable
    {
        yield 'JPEG' => ['photo.jpg', 'image/jpeg', "Exif\x00\x00"];
        yield 'PNG' => ['photo.png', 'image/png', 'eXIf'];
        yield 'WebP' => ['photo.webp', 'image/webp', 'EXIF'];
    }

    #[DataProvider('orientations')]
    public function testAPhotoTakenSidewaysKeepsOnlyItsOrientation(string $file, string $type, string $container): void
    {
        $after = new ImageCleaner()->clean($this->fixture($file), $type);
        $tiff = "II\x2A\x00\x08\x00\x00\x00\x01\x00\x12\x01\x03\x00\x01\x00\x00\x00\x06\x00\x00\x00\x00\x00\x00\x00";

        self::assertStringContainsString($container, $after);
        self::assertStringContainsString($tiff, $after, 'One entry: orientation 6 (turned 90° clockwise), nothing else.');
        self::assertSame(1, substr_count($after, "II\x2A\x00") + substr_count($after, "MM\x00\x2A"), 'One TIFF structure: the fresh one.');
    }

    public function testTheColorProfileStays(): void
    {
        foreach (['photo.jpg' => ['image/jpeg', "ICC_PROFILE\x00"], 'photo.png' => ['image/png', 'iCCP'], 'photo.webp' => ['image/webp', 'ICCP']] as $file => [$type, $marker]) {
            self::assertStringContainsString($marker, new ImageCleaner()->clean($this->fixture($file), $type), $file);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unreadable(): iterable
    {
        $jpeg = self::read('photo.jpg');
        $png = self::read('photo.png');
        $webp = self::read('photo.webp');
        $gif = self::read('anim.gif');

        yield 'empty' => ['', 'image/jpeg'];
        yield 'not a JPEG' => ['GIF89a', 'image/jpeg'];
        yield 'JPEG cut off' => [substr($jpeg, 0, (int) (\strlen($jpeg) / 2)), 'image/jpeg'];
        yield 'JPEG without an end' => [substr($jpeg, 0, -2), 'image/jpeg'];
        yield 'JPEG segment too long' => [substr($jpeg, 0, 4)."\xFF\xFF".substr($jpeg, 6), 'image/jpeg'];
        yield 'JPEG without image data' => ["\xFF\xD8\xFF\xFE\x00\x04hi\xFF\xD9", 'image/jpeg'];
        yield 'PNG cut off' => [substr($png, 0, 40), 'image/png'];
        yield 'PNG damaged' => [substr($png, 0, 20).\chr(\ord($png[20]) ^ 0xFF).substr($png, 21), 'image/png'];
        yield 'PNG without IEND' => [substr($png, 0, -12), 'image/png'];
        yield 'WebP cut off' => [substr($webp, 0, 100), 'image/webp'];
        yield 'WebP with data after it' => [$webp.'trailing', 'image/webp'];
        yield 'GIF cut off' => [substr($gif, 0, 30), 'image/gif'];
        yield 'GIF without images' => [substr($gif, 0, 13 + 3 * 256).';', 'image/gif'];
        yield 'another type' => [$png, 'image/svg+xml'];
        yield 'JPEG marker Quire doesn\'t know' => [substr($jpeg, 0, 2)."\xFF\x79\x00\x04hi".substr($jpeg, 2), 'image/jpeg'];
        yield 'JPEG metadata under a frame header' => [substr($jpeg, 0, 2)."\xFF\xC0\x00\x10Exif\x00\x00MM\x00\x2A\x00\x00\x00\x08".substr($jpeg, 2), 'image/jpeg'];
        yield 'GIF loop swallowing what follows' => [str_replace("NETSCAPE2.0\x03\x01\x00\x00\x00", "NETSCAPE2.0\x03\x01\x00\x00\x05", $gif), 'image/gif'];
    }

    #[DataProvider('unreadable')]
    public function testWhatCantBeReadWithCertaintyIsRefused(string $bytes, string $type): void
    {
        $this->expectException(UnreadableImageException::class);
        new ImageCleaner()->clean($bytes, $type);
    }

    /**
     * Only the safety net catches this: a color profile segment is kept whole, so XMP inside it would stay.
     */
    public function testMetadataHiddenInAKeptSegmentIsRefused(): void
    {
        $jpeg = $this->fixture('photo.jpg');
        $profile = "ICC_PROFILE\x00\x01\x01".'<x:xmpmeta xmlns:x="adobe:ns:meta/">Ohrid</x:xmpmeta>';
        $bytes = substr($jpeg, 0, 2)."\xFF\xE2".pack('n', \strlen($profile) + 2).$profile.substr($jpeg, 2);

        $this->expectException(UnreadableImageException::class);
        new ImageCleaner()->clean($bytes, 'image/jpeg');
    }

    /**
     * Compressed image data is random bytes: a run that happens to spell a metadata signature isn't metadata.
     */
    public function testSignaturesByChanceInImageDataAreKept(): void
    {
        $jpeg = $this->fixture('photo.jpg');
        // The main image's scan, after the thumbnail's
        $sos = strrpos($jpeg, "\xFF\xDA");
        self::assertIsInt($sos);
        $data = $sos + 2 + 256 * \ord($jpeg[$sos + 2]) + \ord($jpeg[$sos + 3]);
        $bytes = substr($jpeg, 0, $data)."8BIMII\x2A\x00".substr($jpeg, $data);

        self::assertStringContainsString("8BIMII\x2A\x00", new ImageCleaner()->clean($bytes, 'image/jpeg'));
    }

    /**
     * Damaged in random places, an image is refused or comes out clean: never an error, never kept with
     * its metadata.
     */
    #[DataProvider('images')]
    public function testDamagedImagesAreRefusedOrCleaned(string $file, string $type): void
    {
        $original = $this->fixture($file);
        mt_srand(crc32($file));
        $refused = 0;

        for ($i = 0; $i < 300; ++$i) {
            $bytes = $original;

            for ($flips = mt_rand(1, 4); $flips > 0; --$flips) {
                $at = mt_rand(0, \strlen($bytes) - 1);
                $bytes[$at] = \chr(mt_rand(0, 255));
            }

            if (0 === mt_rand(0, 4)) {
                $bytes = substr($bytes, 0, mt_rand(0, \strlen($bytes)));
            }

            try {
                $after = new ImageCleaner()->clean($bytes, $type);
            } catch (UnreadableImageException) {
                ++$refused;

                continue;
            }

            // What a reader finds in the image is only what draws it: no metadata structure is left to drop.
            self::assertSame($after, new ImageCleaner()->clean($after, $type), \sprintf('%s, variant %d', $file, $i));

            foreach (['SN123456789', 'Ada Lovelace', 'Ohrid'] as $secret) {
                self::assertStringNotContainsString($secret, $after, \sprintf('%s, variant %d', $file, $i));
            }
        }

        self::assertGreaterThan(0, $refused, 'Some variants were damaged beyond reading.');
    }

    private function fixture(string $name): string
    {
        return self::read($name);
    }

    private static function read(string $name): string
    {
        return (string) file_get_contents(__DIR__.'/Fixtures/'.$name);
    }
}
