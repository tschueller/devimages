<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Cli;

use Tschueller\DevImages\App;
use Tschueller\DevImages\Guard\RateLimiter;
use Tschueller\DevImages\Library\ImageInfo;
use Tschueller\DevImages\Library\PhotoImporter;
use Tschueller\DevImages\Library\PhotoLibrary;

/** Operator commands: doctor, config:check, library:add, library:check, library:credits, cache:*, package. */
final class Cli
{
    /**
     * Runs one command and returns the process exit code (0 = success).
     *
     * @param string       $root Project root directory.
     * @param list<string> $argv Command name followed by its arguments (without the script name).
     */
    public static function main(string $root, array $argv): int
    {
        $cmd = $argv[0] ?? 'help';
        $app = App::create($root);
        return match ($cmd) {
            'doctor' => self::doctor($app),
            'config:check' => self::configCheck($app),
            'library:add' => self::libraryAdd($app, array_slice($argv, 1)),
            'library:check' => self::libraryCheck($app),
            'library:credits' => self::libraryCredits($app->library, $app->config->path('library')),
            'cache:stats' => self::cacheStats($app),
            'cache:prune' => self::cachePrune($app, false),
            'cache:clear' => self::cachePrune($app, true),
            'package' => Packager::run($root, $argv[1] ?? null),
            default => self::help(),
        };
    }

    /** Prints the list of commands. */
    private static function help(): int
    {
        echo <<<TXT
        DevImages operator CLI

          doctor           check PHP, GD/FreeType/WebP, storage, locking, library, config
          config:check     validate config/config.php and list ignored values
          library:add      add your own photo: library:add <image> (--help lists the options)
          library:check    validate all library images and metadata (also EXIF orientation hints)
          library:credits  regenerate library/CREDITS.md for the sample photos in library/images/
          cache:stats      show cache size and file count
          cache:prune      remove expired files and enforce the size limit
          cache:clear      remove all cached images
          package [file]   build a release ZIP (default: dist/devimages-<version>.zip)

        TXT;
        return 0;
    }

    private static function doctor(App $app): int
    {
        $fail = 0;
        foreach ($app->environment()->checks() as $c) {
            $mark = ['ok' => '[ OK ]', 'warn' => '[WARN]', 'fail' => '[FAIL]'][$c['status']];
            echo "$mark {$c['name']}: {$c['detail']}\n";
            $fail += $c['status'] === 'fail' ? 1 : 0;
        }
        echo $fail === 0 ? "\nNo blocking problems found.\n" : "\n$fail blocking problem(s).\n";
        // The command line PHP may differ from the PHP that serves web requests (version, php.ini, extensions).
        echo "Note: this checks the command line PHP. For the PHP that serves requests use /_diag (see docs/installation.md).\n";
        return $fail === 0 ? 0 : 1;
    }

    private static function configCheck(App $app): int
    {
        $w = $app->config->warnings();
        if ($w === []) {
            echo "Configuration is valid.\n";
            return 0;
        }
        foreach ($w as $line) {
            echo "WARN $line\n";
        }
        return 1;
    }

    /**
     * Reports images that are not served and entries that need a look (orientation, license).
     *
     * @param App $app The application.
     */
    private static function libraryCheck(App $app): int
    {
        $photos = $app->library->all();
        $problems = $app->library->problems();
        $own = count(array_filter($photos, static fn($p) => str_starts_with($p->file, PhotoLibrary::OWN_FOLDER . '/')));
        $shipped = count($photos) - $own;
        echo count($photos) . " valid images ($shipped sample photos, $own of your own), "
            . count($app->library->categories()) . " categories.\n";
        foreach ($photos as $p) {
            $path = $app->library->path($p);
            $info = ImageInfo::read($path);
            if ($info !== null && $info['orientation'] !== 1) {
                $problems[] = "{$p->file}: EXIF orientation {$info['orientation']} is applied at runtime; consider re-saving it upright.";
            }
            if (PhotoLibrary::needsLicenseReview($p->license, $p->sourceUrl)) {
                $problems[] = "{$p->file}: license '{$p->license}' needs review (attribution/redistribution terms). See docs/photo-library.md.";
            }
        }
        foreach ($problems as $line) {
            echo "WARN $line\n";
        }
        return $problems === [] ? 0 : 1;
    }

    /**
     * Adds an own photo (see LibraryAdd). CREDITS.md stays untouched: it is public and lists only shipped photos.
     *
     * @param App          $app  The application (configuration, storage, library).
     * @param list<string> $args Arguments after the command name.
     */
    private static function libraryAdd(App $app, array $args): int
    {
        $libraryDir = $app->config->path('library');
        $maxPixels = (int) $app->config->get('limits.max_source_pixels');
        $command = new LibraryAdd(
            new PhotoImporter($libraryDir, $app->storage, $maxPixels),
            array_map('strval', array_keys($app->library->categories())),
            STDIN,
            STDOUT,
            STDERR,
            stream_isatty(STDIN),
            self::latestOwnAuthor($app->library->all()),
        );
        return $command->run($args);
    }

    /**
     * Author of the most recently added own photo (one without a source page), or an empty string.
     *
     * @param array<string, \Tschueller\DevImages\Library\Photo> $photos All photos of the library.
     */
    private static function latestOwnAuthor(array $photos): string
    {
        $author = '';
        $latest = '';
        foreach ($photos as $p) {
            if ($p->sourceUrl === '' && $p->retrieved >= $latest) {
                $latest = $p->retrieved;
                $author = $p->author;
            }
        }
        return $author;
    }

    /**
     * Writes library/CREDITS.md for the photos in library/images/. Own photos stay out of this public file.
     *
     * @param PhotoLibrary $library    Photos to list.
     * @param string       $libraryDir Directory the file is written to.
     */
    private static function libraryCredits(PhotoLibrary $library, string $libraryDir): int
    {
        $md = "# Image credits\n\nGenerated by `php bin/devimg library:credits` from the metadata files in `library/images/`. Do not edit by hand.\n\n";
        $md .= "| Image | Title | Author | License | Source |\n|---|---|---|---|---|\n";
        foreach ($library->all() as $p) {
            if (!str_starts_with($p->file, PhotoLibrary::SHIPPED_FOLDER . '/')) {
                continue;
            }
            $esc = static fn (string $s): string => str_replace('|', '\\|', $s);
            $source = $p->sourceUrl === '' ? 'own photo' : "[Source]({$p->sourceUrl})";
            $license = $p->licenseUrl === '' ? $esc($p->license) : "[{$esc($p->license)}]({$p->licenseUrl})";
            $md .= "| `{$p->id}` | {$esc($p->title)} | {$esc($p->author)} | $license | $source |\n";
        }
        file_put_contents($libraryDir . '/CREDITS.md', $md);
        echo 'Wrote ' . $libraryDir . "/CREDITS.md\n";
        return 0;
    }

    private static function cacheStats(App $app): int
    {
        $files = 0;
        $bytes = 0;
        $dir = $app->cache->dir();
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile()) {
                $files++;
                $bytes += $f->getSize();
            }
        }
        printf(
            "Server cache: %s\nFiles: %d of %d limit\nSize: %.2f MB of %.0f MB limit\nTTL: %d days\n",
            $app->config->get('cache.enabled') ? 'enabled' : 'disabled (cache.enabled)',
            $files,
            $app->cache->maxFiles(),
            $bytes / 1048576,
            $app->cache->maxBytes() / 1048576,
            $app->cache->ttlSeconds() / 86400,
        );
        return 0;
    }

    private static function cachePrune(App $app, bool $all): int
    {
        $r = $app->pruner->run($all);
        // Client buckets are pruned too; without rate limits they are not needed at all.
        RateLimiter::removeClientBuckets($app->storage, RateLimiter::fromConfig($app->config, $app->storage)?->idleSeconds() ?? 0);
        if ($r === null) {
            echo "Another prune run is active.\n";
            return 1;
        }
        printf("Removed %d files (%.2f MB). Remaining: %d files, %.2f MB.\n", $r['removed'], $r['freed'] / 1048576, $r['files'], $r['bytes'] / 1048576);
        return 0;
    }
}
