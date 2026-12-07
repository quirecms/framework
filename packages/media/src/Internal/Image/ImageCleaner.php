<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Image;

/**
 * Removes what an image says about where, when, by whom and with what it was taken, without decoding
 * its pixels: only what draws the image is kept (an allow-list), plus its color profile and, for photos
 * taken sideways, a fresh orientation. A camera's metadata (GPS position, serial number, times, maker
 * notes), the thumbnail that still shows the uncropped photo, XMP, IPTC and comments are all dropped.
 *
 * An image whose structure can't be read with certainty is refused, never stored as it came.
 *
 * @internal
 */
final class ImageCleaner
{
    private const string PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

    /** PNG chunks that draw the image or say how: all others are dropped. */
    private const array PNG_KEPT = ['IHDR', 'PLTE', 'IDAT', 'IEND', 'tRNS', 'gAMA', 'cHRM', 'sRGB', 'iCCP', 'sBIT', 'bKGD', 'pHYs', 'acTL', 'fcTL', 'fdAT', 'cICP', 'mDCV', 'cLLI'];

    /** WebP chunks that draw the image or say how: all others are dropped. */
    private const array WEBP_KEPT = ['VP8 ', 'VP8L', 'VP8X', 'ALPH', 'ANIM', 'ANMF', 'ICCP'];

    /** Where XMP, IPTC and Photoshop's metadata start: none may be left in a cleaned image. */
    private const array METADATA_SIGNATURES = ['<x:xmpmeta', 'http://ns.adobe.com/xap/', 'XMP DataXMP', 'Photoshop 3.0', '8BIM'];

    /** GIF application extensions that only loop an animation. */
    private const array GIF_LOOPS = ['NETSCAPE2.0', 'ANIMEXTS1.0'];

    /**
     * @param string $mimeType One of image/jpeg, image/png, image/webp and image/gif
     *
     * @throws UnreadableImageException
     */
    public function clean(string $bytes, string $mimeType): string
    {
        // The cleaned image, and its structure: everything kept but the compressed image data
        [$clean, $structure] = match ($mimeType) {
            'image/jpeg' => $this->jpeg($bytes),
            'image/png' => $this->png($bytes),
            'image/webp' => $this->webp($bytes),
            'image/gif' => $this->gif($bytes),
            default => throw new UnreadableImageException(\sprintf('"%s" isn\'t an image type Quire cleans.', $mimeType)),
        };

        // A safety net under the walkers: no kept segment or chunk may carry metadata, e.g. XMP inside a
        // color profile. Compressed image data isn't searched: random bytes there match a signature now and then.
        foreach (self::METADATA_SIGNATURES as $signature) {
            if (str_contains($structure, $signature)) {
                throw new UnreadableImageException('The image is damaged: metadata is left in it.');
            }
        }

        if (substr_count($structure, "II\x2A\x00") + substr_count($structure, "MM\x00\x2A") > 1) {
            throw new UnreadableImageException('The image is damaged: metadata is left in it.');
        }

        return $clean;
    }

    /**
     * @return array{string, string} The image, and its structure without the entropy-coded data
     */
    private function jpeg(string $bytes): array
    {
        $length = \strlen($bytes);

        if ($length < 4 || !str_starts_with($bytes, "\xFF\xD8")) {
            throw new UnreadableImageException('Not a JPEG image.');
        }

        $out = "\xFF\xD8";
        $structure = '';
        $orientation = 1;
        $offset = 2;
        $scanned = false;
        /** @var list<int>|null $frame The frame's component IDs, once its header is read */
        $frame = null;

        while (true) {
            if ($offset + 2 > $length || "\xFF" !== $bytes[$offset]) {
                throw new UnreadableImageException('The JPEG image is cut off or malformed.');
            }

            // Fill bytes before a marker
            while ($offset + 1 < $length && "\xFF" === $bytes[$offset + 1]) {
                ++$offset;
            }

            $marker = \ord($bytes[$offset + 1]);
            $offset += 2;

            if (0xD9 === $marker) {
                if (!$scanned) {
                    throw new UnreadableImageException('The JPEG image has no image data.');
                }

                $out .= "\xFF\xD9";

                break;
            }

            if ($marker >= 0xD0 && $marker <= 0xD7 || 0x01 === $marker || 0xD8 === $marker) {
                throw new UnreadableImageException('The JPEG image is malformed.');
            }

            if ($offset + 2 > $length) {
                throw new UnreadableImageException('The JPEG image is cut off.');
            }

            $size = $this->number('n', $bytes, $offset);

            if ($size < 2 || $offset + $size > $length) {
                throw new UnreadableImageException('The JPEG image has a segment of the wrong length.');
            }

            $segment = substr($bytes, $offset, $size);
            $data = substr($segment, 2);
            $offset += $size;

            if (0xE1 === $marker && str_starts_with($data, "Exif\x00\x00")) {
                $orientation = $this->exifOrientation(substr($data, 6)) ?? $orientation;
            }

            if ($this->keepsJpegSegment($marker, $data, $frame)) {
                $out .= "\xFF".\chr($marker).$segment;
                $structure .= "\xFF".\chr($marker).$segment;
            }

            if (0xDA !== $marker) {
                continue;
            }

            // Start of scan: the entropy-coded data runs to the next marker that isn't a restart or a stuffed 0xFF.
            $scanned = true;
            $start = $offset;

            while (true) {
                $next = strpos($bytes, "\xFF", $offset);

                if (false === $next || $next + 1 >= $length) {
                    throw new UnreadableImageException('The JPEG image is cut off.');
                }

                $following = \ord($bytes[$next + 1]);

                if (0x00 === $following || ($following >= 0xD0 && $following <= 0xD7)) {
                    $offset = $next + 2;

                    continue;
                }

                if (0xFF === $following) {
                    $offset = $next + 1;

                    continue;
                }

                $out .= substr($bytes, $start, $next - $start);
                $offset = $next;

                break;
            }
        }

        if (1 !== $orientation) {
            // Right after SOI and any JFIF segment: a fresh EXIF with nothing but the orientation
            $exif = "Exif\x00\x00".$this->tiffWithOrientation($orientation);
            $jfif = str_starts_with(substr($out, 2), "\xFF\xE0") ? 4 + $this->number('n', $out, 4) : 2;
            $out = substr($out, 0, $jfif)."\xFF\xE1".pack('n', \strlen($exif) + 2).$exif.substr($out, $jfif);
            $structure .= $exif;
        }

        return [$out, $structure];
    }

    /**
     * Whether a segment is kept: what draws the image, each checked for the exact structure of its kind,
     * and the JFIF, color profile and Adobe segments. Other application segments and comments are dropped;
     * anything else is refused.
     *
     * @param list<int>|null $frame The frame's component IDs, set when the frame header is read
     */
    private function keepsJpegSegment(int $marker, string $data, ?array &$frame): bool
    {
        $size = \strlen($data);

        switch (true) {
            // Frame headers (SOF0-15, except DHT, JPG and DAC): one per image
            case $marker >= 0xC0 && $marker <= 0xCF && !\in_array($marker, [0xC4, 0xC8, 0xCC], true):
                $components = $size >= 6 ? \ord($data[5]) : 0;

                if (null !== $frame || !\in_array(\ord(($data[0] ?? "\x00")[0]), [8, 12, 16], true) || $components < 1 || $components > 4 || $size !== 6 + 3 * $components) {
                    throw new UnreadableImageException('The JPEG image has a malformed frame header.');
                }

                $frame = array_map(static fn (int $i): int => \ord($data[6 + 3 * $i]), range(0, $components - 1));

                return true;

            case 0xC4 === $marker: // Huffman tables
                $at = 0;

                while ($at < $size) {
                    $at += 17 + array_sum(array_map(\ord(...), str_split(substr($data, $at + 1, 16))));
                }

                if ($at !== $size || 0 === $size) {
                    throw new UnreadableImageException('The JPEG image has malformed Huffman tables.');
                }

                return true;

            case 0xDB === $marker: // Quantization tables
                $at = 0;

                while ($at < $size) {
                    $at += 0 === (\ord($data[$at]) >> 4) ? 65 : 129;
                }

                if ($at !== $size || 0 === $size) {
                    throw new UnreadableImageException('The JPEG image has malformed quantization tables.');
                }

                return true;

            case 0xDD === $marker: // Restart interval
                if (2 !== $size) {
                    throw new UnreadableImageException('The JPEG image has a malformed restart interval.');
                }

                return true;

            case 0xDA === $marker: // Start of scan
                $components = $size >= 1 ? \ord($data[0]) : 0;

                if (null === $frame || $components < 1 || $components > 4 || $size !== 4 + 2 * $components) {
                    throw new UnreadableImageException('The JPEG image has a malformed scan header.');
                }

                for ($i = 0; $i < $components; ++$i) {
                    if (!\in_array(\ord($data[1 + 2 * $i]), $frame, true)) {
                        throw new UnreadableImageException('The JPEG image has a malformed scan header.');
                    }
                }

                return true;

            case 0xE0 === $marker:
                return str_starts_with($data, "JFIF\x00") && $size >= 14;

            case 0xE2 === $marker:
                return str_starts_with($data, "ICC_PROFILE\x00");

                // Adobe's segment says how the colors are encoded: without it, CMYK and some RGB images show wrong
            case 0xEE === $marker:
                return str_starts_with($data, 'Adobe') && 12 === $size;

            case $marker >= 0xE1 && $marker <= 0xEF || 0xFE === $marker:
                return false;

            default:
                throw new UnreadableImageException('The JPEG image has a segment Quire doesn\'t know.');
        }
    }

    /**
     * @return array{string, string} The image, and its chunks without the compressed image data
     */
    private function png(string $bytes): array
    {
        if (!str_starts_with($bytes, self::PNG_SIGNATURE)) {
            throw new UnreadableImageException('Not a PNG image.');
        }

        $length = \strlen($bytes);
        $offset = 8;
        $out = self::PNG_SIGNATURE;
        $structure = '';
        $orientation = 1;
        $ended = false;

        while ($offset < $length) {
            if ($offset + 12 > $length) {
                throw new UnreadableImageException('The PNG image is cut off.');
            }

            $size = $this->number('N', $bytes, $offset);
            $type = substr($bytes, $offset + 4, 4);

            if ($size > $length - $offset - 12 || 1 !== preg_match('/^[A-Za-z]{4}$/', $type)) {
                throw new UnreadableImageException('The PNG image has a chunk of the wrong length.');
            }

            $data = substr($bytes, $offset + 8, $size);
            $crc = $this->number('N', $bytes, $offset + 8 + $size);

            if ((crc32($type.$data) & 0xFFFFFFFF) !== $crc) {
                throw new UnreadableImageException('The PNG image is damaged.');
            }

            if ('eXIf' === $type) {
                $orientation = $this->exifOrientation($data) ?? $orientation;
            }

            if (\in_array($type, self::PNG_KEPT, true)) {
                if ('IEND' === $type && 1 !== $orientation) {
                    $out .= $this->pngChunk('eXIf', $this->tiffWithOrientation($orientation));
                    $structure .= $this->tiffWithOrientation($orientation);
                }

                $out .= substr($bytes, $offset, $size + 12);
                $structure .= \in_array($type, ['IDAT', 'fdAT'], true) ? $type : $type.$data;
            }

            $offset += $size + 12;

            if ('IEND' === $type) {
                $ended = true;

                break;
            }
        }

        if (!$ended || !str_starts_with(substr($out, 8, 8), "\x00\x00\x00\x0DIHDR")) {
            throw new UnreadableImageException('The PNG image is cut off or malformed.');
        }

        return [$out, $structure];
    }

    private function pngChunk(string $type, string $data): string
    {
        return pack('N', \strlen($data)).$type.$data.pack('N', crc32($type.$data) & 0xFFFFFFFF);
    }

    /**
     * @return array{string, string} The image, and its chunks without the compressed image data
     */
    private function webp(string $bytes): array
    {
        if (\strlen($bytes) < 20 || !str_starts_with($bytes, 'RIFF') || 'WEBP' !== substr($bytes, 8, 4)) {
            throw new UnreadableImageException('Not a WebP image.');
        }

        $declared = $this->number('V', $bytes, 4);
        $length = \strlen($bytes);

        if ($declared + 8 !== $length) {
            throw new UnreadableImageException('The WebP image is cut off or has data after it.');
        }

        $offset = 12;
        $chunks = [];
        $orientation = 1;

        while ($offset < $length) {
            if ($offset + 8 > $length) {
                throw new UnreadableImageException('The WebP image is cut off.');
            }

            $type = substr($bytes, $offset, 4);
            $size = $this->number('V', $bytes, $offset + 4);
            $padded = $size + ($size & 1);

            if ($padded > $length - $offset - 8) {
                throw new UnreadableImageException('The WebP image has a chunk of the wrong length.');
            }

            $data = substr($bytes, $offset + 8, $size);

            if ('EXIF' === $type) {
                $orientation = $this->exifOrientation(str_starts_with($data, "Exif\x00\x00") ? substr($data, 6) : $data) ?? $orientation;
            }

            if (\in_array($type, self::WEBP_KEPT, true)) {
                $chunks[] = [$type, $data];
            }

            $offset += 8 + $padded;
        }

        if ([] === $chunks || !\in_array($chunks[0][0], ['VP8 ', 'VP8L', 'VP8X'], true)) {
            throw new UnreadableImageException('The WebP image has no image data.');
        }

        if (1 !== $orientation) {
            if ('VP8X' !== $chunks[0][0]) {
                $chunks = [['VP8X', $this->vp8x($chunks[0])], ...$chunks];
            }

            $chunks[] = ['EXIF', $this->tiffWithOrientation($orientation)];
        }

        if ('VP8X' === $chunks[0][0]) {
            if (\strlen($chunks[0][1]) < 10) {
                throw new UnreadableImageException('The WebP image is malformed.');
            }

            // Flags: XMP never, EXIF only for the orientation
            $flags = (\ord($chunks[0][1][0]) & 0xF3) | (1 !== $orientation ? 0x08 : 0);
            $chunks[0][1][0] = \chr($flags & 0xFF);
        }

        $body = 'WEBP';
        $structure = '';

        foreach ($chunks as [$type, $data]) {
            $body .= $type.pack('V', \strlen($data)).$data.(1 === (\strlen($data) & 1) ? "\x00" : '');
            // An animation frame's header (16 bytes) is structure; its frame data is image data
            $structure .= match ($type) {
                'VP8 ', 'VP8L', 'ALPH' => $type,
                'ANMF' => $type.substr($data, 0, 16),
                default => $type.$data,
            };
        }

        return ['RIFF'.pack('V', \strlen($body)).$body, $structure];
    }

    /**
     * An extended header for a simple WebP image, which can then carry EXIF.
     *
     * @param array{string, string} $image The image's VP8 or VP8L chunk
     */
    private function vp8x(array $image): string
    {
        [$type, $data] = $image;

        if ('VP8 ' === $type && \strlen($data) >= 10) {
            $width = $this->number('v', $data, 6) & 0x3FFF;
            $height = $this->number('v', $data, 8) & 0x3FFF;
            $alpha = false;
        } elseif ('VP8L' === $type && \strlen($data) >= 5 && "\x2F" === $data[0]) {
            $bits = $this->number('V', $data, 1);
            $width = ($bits & 0x3FFF) + 1;
            $height = (($bits >> 14) & 0x3FFF) + 1;
            $alpha = 0 !== (($bits >> 28) & 1);
        } else {
            throw new UnreadableImageException('The WebP image is malformed.');
        }

        $three = static fn (int $value): string => substr(pack('V', $value), 0, 3);

        return \chr($alpha ? 0x10 : 0x00)."\x00\x00\x00".$three($width - 1).$three($height - 1);
    }

    /**
     * @return array{string, string} The image, and its blocks without the compressed image data
     */
    private function gif(string $bytes): array
    {
        $length = \strlen($bytes);

        if ($length < 13 || (!str_starts_with($bytes, 'GIF87a') && !str_starts_with($bytes, 'GIF89a'))) {
            throw new UnreadableImageException('Not a GIF image.');
        }

        $packed = \ord($bytes[10]);
        $offset = 13 + (0 !== ($packed & 0x80) ? 3 * (2 << ($packed & 0x07)) : 0);

        if ($offset > $length) {
            throw new UnreadableImageException('The GIF image is cut off.');
        }

        $out = substr($bytes, 0, $offset);
        $structure = $out;
        $images = 0;

        while (true) {
            if ($offset >= $length) {
                throw new UnreadableImageException('The GIF image is cut off.');
            }

            $introducer = $bytes[$offset];

            if (';' === $introducer) {
                $out .= ';';

                break;
            }

            if (',' === $introducer) {
                if ($offset + 10 > $length) {
                    throw new UnreadableImageException('The GIF image is cut off.');
                }

                $local = \ord($bytes[$offset + 9]);
                $header = 10 + (0 !== ($local & 0x80) ? 3 * (2 << ($local & 0x07)) : 0) + 1;

                if ($offset + $header > $length) {
                    throw new UnreadableImageException('The GIF image is cut off.');
                }

                $end = $this->gifSubBlocksEnd($bytes, $offset + $header);
                $out .= substr($bytes, $offset, $end - $offset);
                $structure .= substr($bytes, $offset, $header);
                $offset = $end;
                ++$images;

                continue;
            }

            if ('!' !== $introducer || $offset + 2 > $length) {
                throw new UnreadableImageException('The GIF image is malformed.');
            }

            $label = \ord($bytes[$offset + 1]);
            $end = $this->gifSubBlocksEnd($bytes, $offset + 2);
            $first = $offset + 3 <= $length ? substr($bytes, $offset + 3, \ord($bytes[$offset + 2])) : '';

            $block = substr($bytes, $offset, $end - $offset);

            // Graphic control (timing, transparency) and an animation's loop, each exactly as they're made; the
            // rest (comments, XMP, plain text) goes
            if (0xF9 === $label || (0xFF === $label && \in_array($first, self::GIF_LOOPS, true))) {
                $exact = 0xF9 === $label
                    ? 8 === \strlen($block) && "\x04" === $block[2]
                    : 19 === \strlen($block) && "\x03\x01" === substr($block, 14, 2);

                if (!$exact) {
                    throw new UnreadableImageException('The GIF image has a malformed extension.');
                }

                $out .= $block;
                $structure .= $block;
            }

            $offset = $end;
        }

        if (0 === $images) {
            throw new UnreadableImageException('The GIF image has no image data.');
        }

        return [$out, $structure];
    }

    private function gifSubBlocksEnd(string $bytes, int $offset): int
    {
        $length = \strlen($bytes);

        while (true) {
            if ($offset >= $length) {
                throw new UnreadableImageException('The GIF image is cut off.');
            }

            $size = \ord($bytes[$offset]);
            $offset += 1 + $size;

            if (0 === $size) {
                return $offset;
            }
        }
    }

    /**
     * An unsigned number of 2 or 4 bytes ("n", "N", "v" or "V", as for unpack()) at an offset.
     */
    private function number(string $format, string $bytes, int $offset): int
    {
        $width = \in_array($format, ['n', 'v'], true) ? 2 : 4;

        if ($offset < 0 || $offset + $width > \strlen($bytes)) {
            throw new UnreadableImageException('The image is cut off.');
        }

        $value = unpack($format, $bytes, $offset);

        return \is_array($value) && \is_int($value[1] ?? null) ? $value[1] : throw new UnreadableImageException('The image is malformed.');
    }

    /**
     * The orientation in a TIFF structure (EXIF), or null when it has none or can't be read.
     */
    private function exifOrientation(string $tiff): ?int
    {
        if (\strlen($tiff) < 8) {
            return null;
        }

        $format = match (substr($tiff, 0, 4)) {
            "II\x2A\x00" => ['v', 'V'],
            "MM\x00\x2A" => ['n', 'N'],
            default => null,
        };

        if (null === $format) {
            return null;
        }

        $ifd = $this->number($format[1], $tiff, 4);

        if ($ifd + 2 > \strlen($tiff)) {
            return null;
        }

        $count = $this->number($format[0], $tiff, $ifd);

        for ($i = 0; $i < $count; ++$i) {
            $entry = $ifd + 2 + 12 * $i;

            if ($entry + 12 > \strlen($tiff)) {
                return null;
            }

            if (0x0112 === $this->number($format[0], $tiff, $entry)) {
                $value = $this->number($format[0], $tiff, $entry + 8);

                return $value >= 1 && $value <= 8 ? $value : null;
            }
        }

        return null;
    }

    /**
     * A TIFF structure (EXIF) with one entry: the orientation.
     */
    private function tiffWithOrientation(int $orientation): string
    {
        // Little-endian header, first IFD at 8; one entry: tag 0x0112, SHORT, count 1, value; no next IFD
        return "II\x2A\x00".pack('V', 8).pack('v', 1).pack('vvVvv', 0x0112, 3, 1, $orientation, 0).pack('V', 0);
    }
}
