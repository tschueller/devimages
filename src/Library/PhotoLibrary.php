<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Library;

use Tschueller\DevImages\Support\Storage;
use Tschueller\DevImages\Support\StorageException;

/**
 * File-based photo library: <id>.(jpg|png|webp) + <id>.json sidecar in library/images/ (the sample photos shipped
 * with the project) or library/own/ (the operator's photos, ignored by git). Category titles and descriptions come
 * from library/categories.json (shipped) and library/own/categories.json (operator), which wins field by field.
 * The index is rebuilt automatically whenever a file name, size or mtime changes, so operators never
 * have to flush anything after adding or replacing images.
 */
final class PhotoLibrary
{
    public const ID_PATTERN = '/^[a-z0-9][a-z0-9-]{0,63}$/';
    public const SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]{0,31}$/';
    /** Licenses that need no attribution where the image is used; others are flagged for review. */
    public const UNRESTRICTED_LICENSES = ['CC0-1.0', 'CC0', 'Public Domain', 'Public domain', 'PDM-1.0'];
    /** License name for photos that others may not reuse; it is the only one without a license link. */
    public const ALL_RIGHTS_RESERVED = 'All rights reserved';
    /** Folder of the sample photos that are part of the project. */
    public const SHIPPED_FOLDER = 'images';
    /** Folder of the operator's own photos; never committed or packaged. */
    public const OWN_FOLDER = 'own';
    /** All photo folders; if an id exists in both, the one listed first is served. */
    public const FOLDERS = [self::SHIPPED_FOLDER, self::OWN_FOLDER];
    /** File name of the category texts, without extension; no photo may use it as its id. */
    public const CATEGORIES_NAME = 'categories';
    /** Category texts in the order they are applied: the operator's file never gets touched by an update. */
    private const CATEGORY_FILES = [self::CATEGORIES_NAME . '.json', self::OWN_FOLDER . '/' . self::CATEGORIES_NAME . '.json'];
    private const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'webp'];
    /** "source_url" and "license_url" are not listed: whether they are needed depends on the entry. */
    private const REQUIRED = ['title', 'author', 'license', 'alt'];
    /** Bump when the validation rules change, so an index built with the old rules is not reused. */
    private const INDEX_VERSION = 5;

    /** @var array{photos: array<string, array>, categories: array<string, array>, problems: list<string>}|null */
    private ?array $index = null;

    /**
     * @param string  $libraryDir      Library directory (contains images/, own/ and categories.json).
     * @param Storage $storage         Runtime directories; the index is kept in state/.
     * @param int     $maxSourcePixels Larger images are excluded (decoding them could exceed memory_limit).
     */
    public function __construct(
        private string $libraryDir,
        private Storage $storage,
        private int $maxSourcePixels,
    ) {
    }

    /**
     * Whether a license name means "All rights reserved" (in any letter case).
     *
     * @param string $license License name.
     */
    public static function isReserved(string $license): bool
    {
        return strcasecmp($license, self::ALL_RIGHTS_RESERVED) === 0;
    }

    /**
     * Whether an entry has terms the operator should look at: attribution or redistribution rules. The operator's own
     * reserved photos (no source page) are not reported.
     *
     * @param string $license   License name.
     * @param string $sourceUrl Source page, empty for own photos.
     */
    public static function needsLicenseReview(string $license, string $sourceUrl): bool
    {
        return !in_array($license, self::UNRESTRICTED_LICENSES, true) && !(self::isReserved($license) && $sourceUrl === '');
    }

    /** @return array<string, Photo> sorted by id */
    public function all(): array
    {
        $out = [];
        foreach ($this->index()['photos'] as $id => $a) {
            $out[$id] = Photo::fromArray($a);
        }
        return $out;
    }

    /**
     * Returns a photo by id, or null if unknown or excluded.
     *
     * @param string $id Photo id.
     */
    public function get(string $id): ?Photo
    {
        $a = $this->index()['photos'][$id] ?? null;
        return $a === null ? null : Photo::fromArray($a);
    }

    /**
     * Absolute path of the photo's image file.
     *
     * @param Photo $p The photo.
     */
    public function path(Photo $p): string
    {
        return $this->libraryDir . '/' . $p->file;
    }

    /** @return array<string, array{title: string, description: string, count: int}> */
    public function categories(): array
    {
        return $this->index()['categories'];
    }

    /** @return list<string> human-readable problems that excluded images or ignored metadata */
    public function problems(): array
    {
        return $this->index()['problems'];
    }

    private function index(): array
    {
        if ($this->index !== null) {
            return $this->index;
        }
        try {
            $file = $this->storage->dir('state') . '/library-index.php';
        } catch (StorageException) {
            return $this->index = $this->build(); // without storage the index is built for every request
        }
        $sig = $this->signature();
        if (is_file($file)) {
            $cached = @include $file;
            if (is_array($cached) && ($cached['sig'] ?? null) === $sig) {
                return $this->index = $cached['data'];
            }
        }
        $data = $this->build();
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $php = '<?php return ' . var_export(['sig' => $sig, 'data' => $data], true) . ';';
        // A shortened file (disk full) must never replace the index: it would be a PHP syntax error.
        if (@file_put_contents($tmp, $php) !== strlen($php) || !@rename($tmp, $file)) {
            @unlink($tmp);
        }
        return $this->index = $data;
    }

    /** Fingerprint of everything that influences the index (names, sizes, mtimes). */
    private function signature(): string
    {
        $parts = [];
        foreach ([...self::FOLDERS, ''] as $sub) {
            $dir = $this->libraryDir . ($sub === '' ? '' : '/' . $sub);
            foreach (@scandir($dir) ?: [] as $name) {
                if ($name[0] === '.') {
                    continue;
                }
                $p = $dir . '/' . $name;
                if (is_file($p) && ($sub !== '' || $name === 'categories.json')) {
                    $parts[] = $sub . '/' . $name . ':' . filesize($p) . ':' . filemtime($p);
                }
            }
        }
        return hash('sha256', implode("\n", $parts) . '|' . $this->maxSourcePixels . '|' . self::INDEX_VERSION);
    }

    /** Reads all photo folders and returns photos, categories and the problems found. */
    private function build(): array
    {
        $photos = [];
        $problems = [];
        foreach (self::FOLDERS as $folder) {
            $dir = $this->libraryDir . '/' . $folder;
            // Problems name the folder only for own photos; plain names refer to library/images/.
            $prefix = $folder === self::SHIPPED_FOLDER ? '' : "$folder/";

            foreach (@scandir($dir) ?: [] as $name) {
                $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                if ($name[0] === '.' || !in_array($ext, self::IMAGE_EXT, true)) {
                    continue;
                }
                $id = strtolower(pathinfo($name, PATHINFO_FILENAME));
                $path = $dir . '/' . $name;
                if (preg_match(self::ID_PATTERN, $id) !== 1) {
                    $problems[] = "$prefix$name: file name is not a valid id (use a-z, 0-9, '-', max 64 chars); skipped.";
                    continue;
                }
                if ($id === self::CATEGORIES_NAME) {
                    // Its sidecar would be categories.json, the file of the category texts.
                    $problems[] = "$prefix$name: '$id' is reserved for the category texts; rename the file. Skipped.";
                    continue;
                }
                if (isset($photos[$id])) {
                    $problems[] = "$prefix$name: duplicate id '$id'; skipped.";
                    continue;
                }
                $sidecarProblems = [];
                $meta = $this->readSidecar($dir . '/' . pathinfo($name, PATHINFO_FILENAME) . '.json', $name, $sidecarProblems);
                if ($meta === null) {
                    foreach ($sidecarProblems as $problem) {
                        $problems[] = $prefix . $problem;
                    }
                    continue;
                }
                $info = ImageInfo::read($path);
                if ($info === null) {
                    $problems[] = "$prefix$name: not a readable JPEG/PNG/WebP image; skipped.";
                    continue;
                }
                if ($info['width'] * $info['height'] > $this->maxSourcePixels) {
                    $problems[] = "$prefix$name: {$info['width']}x{$info['height']} exceeds limits.max_source_pixels; skipped.";
                    continue;
                }
                $photos[$id] = (new Photo(
                    $id, "$folder/$name", $info['width'], $info['height'], (int) filemtime($path), (int) filesize($path),
                    $meta['title'], $meta['categories'], $meta['author'], $meta['license'], $meta['license_url'],
                    $meta['source_url'], $meta['alt'], $meta['retrieved'],
                ))->toArray();
            }
        }
        ksort($photos);

        return [
            'photos' => $photos,
            'categories' => $this->buildCategories($photos, $problems),
            'problems' => $problems,
        ];
    }

    /**
     * Reads and validates a metadata file; returns null and records the reason if the image must not be served.
     *
     * @param list<string> $problems Collected problems, extended in place.
     */
    private function readSidecar(string $file, string $imageName, array &$problems): ?array
    {
        if (!is_file($file)) {
            $problems[] = "$imageName: metadata file " . basename($file) . ' is missing; image is not served without license information.';
            return null;
        }
        $m = json_decode((string) file_get_contents($file), true);
        if (!is_array($m)) {
            $problems[] = basename($file) . ': invalid JSON; image skipped.';
            return null;
        }
        foreach (self::REQUIRED as $k) {
            if (!isset($m[$k]) || !is_string($m[$k]) || trim($m[$k]) === '') {
                $problems[] = basename($file) . ": required field '$k' is missing or empty; image skipped.";
                return null;
            }
        }
        $m['source_url'] ??= ''; // optional: own photos have no source page
        $m['license_url'] ??= '';
        // "All rights reserved" has no license text to link to; every other license needs the link.
        if ($m['license_url'] === '' && !self::isReserved($m['license'])) {
            $problems[] = basename($file) . ": required field 'license_url' is missing or empty; image skipped.";
            return null;
        }
        foreach (['license_url', 'source_url'] as $k) {
            if ($m[$k] === '') {
                continue;
            }
            if (!is_string($m[$k]) || preg_match('#^https?://#i', $m[$k]) !== 1) {
                $problems[] = basename($file) . ": '$k' must be an http(s) URL; image skipped.";
                return null;
            }
        }
        $cats = $m['categories'] ?? null;
        if (!is_array($cats) || $cats === []) {
            $problems[] = basename($file) . ": 'categories' must be a non-empty list; image skipped.";
            return null;
        }
        foreach ($cats as $c) {
            if (!is_string($c) || preg_match(self::SLUG_PATTERN, $c) !== 1) {
                $problems[] = basename($file) . ": invalid category slug (use a-z, 0-9, '-'); image skipped.";
                return null;
            }
        }
        $m['categories'] = array_values(array_unique($cats));
        $m['retrieved'] = isset($m['retrieved']) && is_string($m['retrieved']) ? $m['retrieved'] : '';
        return $m;
    }

    /** @param array<string, array> $photos @param list<string> $problems */
    private function buildCategories(array $photos, array &$problems): array
    {
        $counts = [];
        foreach ($photos as $p) {
            foreach ($p['categories'] as $c) {
                $counts[$c] = ($counts[$c] ?? 0) + 1;
            }
        }
        ksort($counts);

        $titles = [];
        foreach (self::CATEGORY_FILES as $name) {
            $file = $this->libraryDir . '/' . $name;
            if (!is_file($file)) {
                continue;
            }
            $j = json_decode((string) file_get_contents($file), true);
            if (!is_array($j)) {
                $problems[] = "$name: invalid JSON; ignored.";
                continue;
            }
            foreach ($j as $slug => $entry) {
                if (is_array($entry)) {
                    $titles[$slug] = $entry + ($titles[$slug] ?? []);
                }
            }
        }
        $out = [];
        foreach ($counts as $slug => $n) {
            $t = $titles[$slug] ?? [];
            $out[$slug] = [
                'title' => is_string($t['title'] ?? null) ? $t['title'] : ucfirst(str_replace('-', ' ', (string) $slug)),
                'description' => is_string($t['description'] ?? null) ? $t['description'] : '',
                'count' => $n,
            ];
        }
        return $out;
    }
}
