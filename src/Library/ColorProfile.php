<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Library;

/**
 * Reads the name of an ICC colour profile embedded in a JPEG, PNG or WebP file.
 *
 * GD ignores colour profiles: pixel values are kept as they are and the profile is dropped. For wide-gamut photos
 * (Display P3 from phones, Adobe RGB from cameras) the colours then look muted. The importer uses this class to
 * warn about it; it does not convert colours.
 */
final class ColorProfile
{
    /** Only the start of a file is searched: profiles are stored before the image data. */
    private const READ_LIMIT = 4194304;

    /** Upper bound for a compressed profile after unpacking, so that a crafted file cannot use up the memory. */
    private const MAX_PROFILE_SIZE = 4194304;

    /**
     * Returns the profile's description, "unknown" if it cannot be read, or null if no profile is embedded.
     *
     * @param string $path Image file.
     * @param string $type Image type: jpg, png or webp.
     */
    public static function name(string $path, string $type): ?string
    {
        $data = (string) @file_get_contents($path, false, null, 0, self::READ_LIMIT);
        $profile = match ($type) {
            'jpg' => self::fromJpeg($data),
            'png' => self::fromPng($data),
            'webp' => self::fromWebp($data),
            default => null,
        };
        return $profile === null ? null : (self::description($profile) ?? 'unknown');
    }

    /**
     * Whether a profile name stands for sRGB, so ignoring the profile does not change colours.
     *
     * @param string $name Name returned by name().
     */
    public static function isSrgb(string $name): bool
    {
        return stripos($name, 'sRGB') !== false || stripos(str_replace(' ', '', $name), 'IEC61966-2') !== false;
    }

    /** Collects the profile from the APP2 "ICC_PROFILE" segments (large profiles are split into several). */
    private static function fromJpeg(string $data): ?string
    {
        $chunks = [];
        $pos = 2; // after the SOI marker
        while ($pos + 4 <= strlen($data) && $data[$pos] === "\xFF") {
            $marker = ord($data[$pos + 1]);
            if ($marker === 0xDA) {
                break; // start of image data
            }
            $length = (ord($data[$pos + 2]) << 8) | ord($data[$pos + 3]);
            if ($marker === 0xE2 && substr($data, $pos + 4, 12) === "ICC_PROFILE\0") {
                $chunks[ord($data[$pos + 16])] = substr($data, $pos + 18, $length - 16);
            }
            $pos += 2 + $length;
        }
        if ($chunks === []) {
            return null;
        }
        ksort($chunks);
        return implode('', $chunks);
    }

    /** Reads the iCCP chunk: profile name, compression byte, zlib-compressed profile. */
    private static function fromPng(string $data): ?string
    {
        $pos = 8; // after the signature
        while ($pos + 8 <= strlen($data)) {
            $length = self::uint32($data, $pos);
            $type = substr($data, $pos + 4, 4);
            if ($type === 'IDAT') {
                break;
            }
            if ($type === 'iCCP') {
                $body = substr($data, $pos + 8, $length);
                $nameEnd = strpos($body, "\0");
                if ($nameEnd === false) {
                    return '';
                }
                // Without zlib, or above the size limit, the profile is not inspected; it is still reported as present.
                $profile = function_exists('gzuncompress') ? @gzuncompress(substr($body, $nameEnd + 2), self::MAX_PROFILE_SIZE) : false;
                return $profile === false ? '' : $profile;
            }
            $pos += 12 + $length;
        }
        return null;
    }

    /** Reads the ICCP chunk of the RIFF container. */
    private static function fromWebp(string $data): ?string
    {
        $pos = 12; // after "RIFF", size and "WEBP"
        while ($pos + 8 <= strlen($data)) {
            $length = (int) unpack('V', substr($data, $pos + 4, 4))[1];
            if (substr($data, $pos, 4) === 'ICCP') {
                return substr($data, $pos + 8, $length);
            }
            $pos += 8 + $length + ($length % 2); // chunks are padded to an even size
        }
        return null;
    }

    /** Extracts the text of the profile's "desc" tag (ICC v2 "desc" or v4 "mluc"), or null. */
    private static function description(string $icc): ?string
    {
        if (strlen($icc) < 132) {
            return null;
        }
        $count = min(self::uint32($icc, 128), 200);
        for ($i = 0; $i < $count; $i++) {
            $entry = 132 + 12 * $i;
            if (substr($icc, $entry, 4) !== 'desc') {
                continue;
            }
            $offset = self::uint32($icc, $entry + 4);
            $type = substr($icc, $offset, 4);
            if ($type === 'desc') {
                $text = substr($icc, $offset + 12, self::uint32($icc, $offset + 8));
            } elseif ($type === 'mluc') {
                // First record of the multi-language table: length and offset of a UTF-16BE string.
                $text = substr($icc, $offset + self::uint32($icc, $offset + 24), self::uint32($icc, $offset + 20));
                $text = mb_convert_encoding($text, 'UTF-8', 'UTF-16BE');
            } else {
                return null;
            }
            $text = trim((string) preg_replace('/[^\x20-\x7E]/', '', $text));
            return $text === '' ? null : $text;
        }
        return null;
    }

    /** Big-endian 32-bit number at the given position; 0 if the data ends before it. */
    private static function uint32(string $data, int $pos): int
    {
        return strlen($data) >= $pos + 4 ? (int) unpack('N', substr($data, $pos, 4))[1] : 0;
    }
}
