<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Library;

/** One library image with its (validated) metadata. */
final class Photo
{
    /**
     * @param string       $id         Permanent identifier, also the file name without extension.
     * @param string       $file       Path inside the library directory, e.g. "images/a.jpg" or "own/b.jpg".
     * @param int          $width      Width after EXIF orientation.
     * @param int          $height     Height after EXIF orientation.
     * @param int          $mtime      File modification time (part of the cache key).
     * @param int          $size       File size in bytes (part of the cache key).
     * @param string       $title      Display title.
     * @param list<string> $categories Category slugs.
     * @param string       $author     Author or creator.
     * @param string       $license    License name, e.g. "CC0 1.0" or "Public domain".
     * @param string       $licenseUrl Link to the license text.
     * @param string       $sourceUrl  Page the image was taken from; empty for the operator's own photos.
     * @param string       $alt        Alternative text describing the image.
     * @param string       $retrieved  Date the image and its license were retrieved (YYYY-MM-DD).
     */
    public function __construct(
        public readonly string $id,
        public readonly string $file,
        public readonly int $width,
        public readonly int $height,
        public readonly int $mtime,
        public readonly int $size,
        public readonly string $title,
        public readonly array $categories,
        public readonly string $author,
        public readonly string $license,
        public readonly string $licenseUrl,
        public readonly string $sourceUrl,
        public readonly string $alt,
        public readonly string $retrieved,
    ) {
    }

    /**
     * Restores a photo from the cached library index.
     *
     * @param array<string, mixed> $a Values as written by toArray().
     */
    public static function fromArray(array $a): self
    {
        return new self(
            $a['id'], $a['file'], $a['width'], $a['height'], $a['mtime'], $a['size'], $a['title'],
            $a['categories'], $a['author'], $a['license'], $a['licenseUrl'], $a['sourceUrl'], $a['alt'], $a['retrieved'],
        );
    }

    /**
     * All fields, for the library index (contains the file name; not for public output).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /** Public JSON representation (no server paths). */
    public function toPublic(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'categories' => $this->categories,
            'alt' => $this->alt,
            'author' => $this->author,
            'license' => $this->license,
            'license_url' => $this->licenseUrl,
            'source_url' => $this->sourceUrl,
            'retrieved' => $this->retrieved,
            'width' => $this->width,
            'height' => $this->height,
        ];
    }
}
