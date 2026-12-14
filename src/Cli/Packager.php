<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Cli;

use Tschueller\DevImages\Controller\ApiController;

/** Builds a deployment ZIP: runtime files plus the operator documentation the shipped README links to (no tests, dev tools, runtime data). */
final class Packager
{
    /**
     * Whitelist. Documentation is listed file by file on purpose: internal project documents (docs/project/) and
     * private notes in docs/ never ship, even if someone puts a new file there.
     */
    private const DOCS = ['docs/installation.md', 'docs/configuration.md', 'docs/resource-protection.md', 'docs/photo-library.md', 'docs/development.md', 'docs/architecture.md', 'docs/images/generator.png'];
    // config/ is listed file by file: local copies of the operator configuration (with its token) never ship.
    private const INCLUDE = ['public', 'src', 'config/.htaccess', 'config/config.defaults.php', 'config/config.example.php', 'library', 'resources', 'bin', 'storage/.htaccess', 'storage/.gitkeep', 'LICENSE', 'THIRD_PARTY_NOTICES.md', 'README.md', 'CHANGELOG.md', 'CONTRIBUTING.md', 'SECURITY.md', '.htaccess'];
    /**
     * The operator's own photos, pages and PHP settings (.user.ini) never ship either, in any letter case: Windows
     * treats "Own" like "own".
     */
    private const OWN_FILES = '#^(library|public)/own/|(^|/)\.user\.ini$#i';

    /**
     * Writes the ZIP and returns the process exit code (0 = success).
     *
     * @param string      $root   Project root directory.
     * @param string|null $target ZIP path; null writes dist/devimages-<version>.zip, with "+unreleased" after the
     *                            version if CHANGELOG.md has entries that belong to no release yet.
     */
    public static function run(string $root, ?string $target): int
    {
        if (!class_exists(\ZipArchive::class)) {
            fwrite(STDERR, "ext-zip is required to build the package.\n");
            return 1;
        }
        $unreleased = is_file($root . '/CHANGELOG.md') && self::hasUnreleasedChanges((string) file_get_contents($root . '/CHANGELOG.md'));
        $target ??= $root . '/dist/devimages-' . ApiController::VERSION . ($unreleased ? '+unreleased' : '') . '.zip';
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0775, true);
        }
        @unlink($target);
        $zip = new \ZipArchive();
        if ($zip->open($target, \ZipArchive::CREATE) !== true) {
            fwrite(STDERR, "Cannot create $target\n");
            return 1;
        }
        $count = 0;
        foreach ([...self::INCLUDE, ...self::DOCS] as $entry) {
            $path = $root . '/' . $entry;
            if (is_file($path)) {
                $zip->addFile($path, $entry);
                $count++;
            } elseif (is_dir($path)) {
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
                foreach ($it as $f) {
                    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
                    if ($f->isFile() && !preg_match(self::OWN_FILES, $rel)) {
                        $zip->addFile($f->getPathname(), $rel);
                        $count++;
                    }
                }
            }
        }
        $zip->addEmptyDir('storage');
        $zip->close();
        printf("Wrote %s (%d files, %.1f MB)\n", $target, $count, filesize($target) / 1048576);
        if ($unreleased) {
            echo 'Note: CHANGELOG.md has entries under "Unreleased", so this package is not release ' . ApiController::VERSION
                . ". For a release set a new version first (docs/development.md, section \"Release\").\n";
        }
        return 0;
    }

    /**
     * Whether the change log lists changes that are not part of a numbered release.
     *
     * @param string $changelog Content of CHANGELOG.md.
     */
    public static function hasUnreleasedChanges(string $changelog): bool
    {
        return preg_match('/^## \[Unreleased\][^\n]*\n(.*?)(?=^## |\z)/ms', $changelog, $section) === 1
            && preg_match('/^\s*[-*] /m', $section[1]) === 1;
    }
}
