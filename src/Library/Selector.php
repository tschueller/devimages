<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Library;

use Tschueller\DevImages\Http\ApiException;

/** Chooses a photo: random or deterministic (seed), optionally restricted to categories. */
final class Selector
{
    /** @param PhotoLibrary $library Photos to choose from. */
    public function __construct(private PhotoLibrary $library)
    {
    }

    /**
     * Photos that belong to at least one of the categories.
     *
     * @param list<string> $categories Category slugs; empty = all photos.
     * @return list<Photo> Candidates sorted by id.
     * @throws \Tschueller\DevImages\Http\ApiException 400 for unknown categories, 404 if no photo matches.
     */
    public function candidates(array $categories): array
    {
        $known = $this->library->categories();
        foreach ($categories as $c) {
            if (!isset($known[$c])) {
                throw new ApiException(400, 'unknown_category', "Unknown category '$c'.", 'Available categories: ' . implode(', ', array_keys($known)) . '. See /api/meta.');
            }
        }
        $out = [];
        foreach ($this->library->all() as $p) {
            if ($categories === [] || array_intersect($categories, $p->categories) !== []) {
                $out[] = $p;
            }
        }
        if ($out === []) {
            throw new ApiException(404, 'no_images', 'The photo library contains no matching images.', 'Check /api/meta for available categories.');
        }
        return $out;
    }

    /**
     * Same seed + same category set + same library => same photo, on every platform.
     *
     * The seed is hashed (SHA-256) together with the sorted categories; the hash picks one candidate. Adding or
     * removing photos changes the candidate list and can therefore change the photo of a seed; use the id for
     * references that must never change.
     *
     * @param list<Photo>  $candidates Non-empty list from candidates(), sorted by id.
     * @param string       $seed       Any text chosen by the caller.
     * @param list<string> $categories Requested categories (order does not matter).
     */
    public function bySeed(array $candidates, string $seed, array $categories): Photo
    {
        sort($categories);
        $h = hash('sha256', $seed . '|' . implode(',', $categories));
        return $candidates[hexdec(substr($h, 0, 8)) % count($candidates)];
    }

    /**
     * Picks a random candidate (the controller then redirects to its ?id= URL).
     *
     * @param list<Photo> $candidates Non-empty list from candidates().
     */
    public function random(array $candidates): Photo
    {
        return $candidates[random_int(0, count($candidates) - 1)];
    }
}
