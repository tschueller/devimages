<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Integration;

use Tschueller\DevImages\Cli\Packager;
use Tschueller\DevImages\Controller\ApiController;
use Tschueller\DevImages\Tests\Support\AppProbe;
use Tschueller\DevImages\Tests\Support\TestEnv;
use PHPUnit\Framework\TestCase;

/** Regression test (review finding M10): the release ZIP must contain everything its README points to. */
final class PackagerTest extends TestCase
{
    public function testPackageContainsRuntimeAndLinkedDocsButNoDevFiles(): void
    {
        $dir = TestEnv::tempDir('zip');
        $target = $dir . '/p.zip';
        ob_start();
        $code = Packager::run(TestEnv::root(), $target);
        ob_end_clean();
        $this->assertSame(0, $code);

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($target));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();
        TestEnv::removeDir($dir);

        // every relative link of the shipped README must resolve to a file inside the package
        $readme = (string) file_get_contents(TestEnv::root() . '/README.md');
        preg_match_all('/\]\(((?:docs|library)\/[^)#]+|LICENSE|THIRD_PARTY_NOTICES\.md|CHANGELOG\.md|CONTRIBUTING\.md|SECURITY\.md)\)/', $readme, $m);
        $this->assertGreaterThan(5, count($m[1]));
        foreach (array_unique($m[1]) as $link) {
            $this->assertContains($link, $names, "README link $link must be shipped");
        }
        foreach (['public/index.php', 'public/.htaccess', '.htaccess', 'src/App.php', 'config/config.defaults.php', 'library/CREDITS.md', 'resources/fonts/NotoSans-Regular.ttf', 'resources/fonts/NotoSans-Medium.ttf', 'resources/fonts/NotoSans-SemiBold.ttf', 'resources/fonts/NotoSans-Bold.ttf', 'resources/fonts/OFL.txt', 'resources/page.example.html', 'bin/devimg', 'storage/.htaccess'] as $required) {
            $this->assertContains($required, $names, $required);
        }
        foreach ($names as $n) {
            $this->assertDoesNotMatchRegularExpression('#^(tests|vendor|dev|dist|node_modules|docs/project|\.github)/|^config/config\.php$|^storage/(cache|state|locks|ratelimit|logs)/#', $n, "unexpected file $n");
        }
    }

    /** Private photos and pages (with the operator's address) must not end up in a package that may be passed on. */
    public function testOwnPhotosAndPagesAreNotPackaged(): void
    {
        $dir = TestEnv::tempDir('zipown');
        mkdir($dir . '/project/library/images', 0775, true);
        mkdir($dir . '/project/library/own', 0775, true);
        file_put_contents($dir . '/project/library/images/sample.jpg', 'sample');
        file_put_contents($dir . '/project/library/own/private.jpg', 'private');
        mkdir($dir . '/project/public/own', 0775, true);
        file_put_contents($dir . '/project/public/index.php', 'front controller');
        file_put_contents($dir . '/project/public/own/privacy.html', 'private');

        ob_start();
        Packager::run($dir . '/project', $dir . '/p.zip');
        ob_end_clean();

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($dir . '/p.zip'));
        $found = array_map(static fn (string $n): bool => $zip->locateName($n) !== false,
            ['library/images/sample.jpg', 'library/own/private.jpg', 'public/index.php', 'public/own/privacy.html']);
        $zip->close();
        TestEnv::removeDir($dir);
        $this->assertSame([true, false, true, false], $found);
    }

    /** Windows treats "Own" like "own", so a folder written differently holds private files all the same. */
    public function testOwnFoldersAreExcludedInAnyLetterCase(): void
    {
        $dir = TestEnv::tempDir('zipcase');
        mkdir($dir . '/project/library/Own', 0775, true);
        mkdir($dir . '/project/public/OWN', 0775, true);
        file_put_contents($dir . '/project/library/Own/private.jpg', 'private');
        file_put_contents($dir . '/project/public/OWN/privacy.html', 'private');
        file_put_contents($dir . '/project/public/index.php', 'front controller');

        ob_start();
        Packager::run($dir . '/project', $dir . '/p.zip');
        ob_end_clean();

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($dir . '/p.zip'));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();
        TestEnv::removeDir($dir);
        $this->assertEqualsCanonicalizing(['public/index.php', 'storage/'], $names);
    }

    /** A .user.ini holds settings of one host; packaged, it would overwrite those of another on update. */
    public function testHostSettingsAreNotPackaged(): void
    {
        $dir = TestEnv::tempDir('zipini');
        mkdir($dir . '/project/public/assets', 0775, true);
        file_put_contents($dir . '/project/public/index.php', 'front controller');
        file_put_contents($dir . '/project/public/.user.ini', 'error_log = /somewhere');
        file_put_contents($dir . '/project/public/assets/.user.ini', 'error_log = /somewhere');

        ob_start();
        Packager::run($dir . '/project', $dir . '/p.zip');
        ob_end_clean();

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($dir . '/p.zip'));
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();
        TestEnv::removeDir($dir);
        $this->assertEqualsCanonicalizing(['public/index.php', 'storage/'], $names);
    }

    /** A local copy of the configuration may hold the diagnostics token: only the shipped files are packaged. */
    public function testOnlyShippedConfigurationFilesArePackaged(): void
    {
        $dir = TestEnv::tempDir('zipcfg');
        mkdir($dir . '/project/config', 0775, true);
        foreach (['.htaccess', 'config.defaults.php', 'config.example.php', 'config.php', 'config.php.bak', 'config.original.php'] as $name) {
            file_put_contents($dir . '/project/config/' . $name, $name);
        }

        ob_start();
        Packager::run($dir . '/project', $dir . '/p.zip');
        ob_end_clean();

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($dir . '/p.zip'));
        $configFiles = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if (str_starts_with((string) $zip->getNameIndex($i), 'config/')) {
                $configFiles[] = $zip->getNameIndex($i);
            }
        }
        $zip->close();
        TestEnv::removeDir($dir);
        $this->assertEqualsCanonicalizing(['config/.htaccess', 'config/config.defaults.php', 'config/config.example.php'], $configFiles);
    }

    /** A package with changes that belong to no release is recognisable by its name. */
    public function testPackageNameShowsUnreleasedChanges(): void
    {
        $dir = TestEnv::tempDir('zipname');
        $version = ApiController::VERSION;
        $names = [];
        foreach (['released' => "## [Unreleased]\n\n## [$version] - 2026-01-01\n\n- done\n", 'pending' => "## [Unreleased]\n\n- pending\n"] as $state => $changelog) {
            mkdir("$dir/$state", 0775, true);
            file_put_contents("$dir/$state/CHANGELOG.md", $changelog);
            ob_start();
            Packager::run("$dir/$state", null);
            ob_end_clean();
            $names[$state] = array_map('basename', glob("$dir/$state/dist/*.zip"));
        }
        TestEnv::removeDir($dir);
        $this->assertSame(['released' => ["devimages-$version.zip"], 'pending' => ["devimages-$version+unreleased.zip"]], $names);
    }

    /** The delivered package must render multi-line text correctly, with LF and with CRLF line endings in its files. */
    public function testUnpackedPackageRendersMultilineTextWithLfAndCrlf(): void
    {
        $dir = TestEnv::tempDir('zipbuild');
        $target = $dir . '/p.zip';
        ob_start();
        Packager::run(TestEnv::root(), $target);
        ob_end_clean();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($target));
        $lf = $dir . '/lf';
        $zip->extractTo($lf);
        $zip->close();
        $crlf = $dir . '/crlf';
        $this->copyConverted($lf, $crlf);

        try {
            foreach ([$lf, $crlf] as $root) {
                $this->assertSame(1, AppProbe::request($root, '/avatar/32?initials=ts')['paths'], $root); // initials as an outline
                $svg = AppProbe::request($root, '/placeholder/600x400.svg?text=ONE%0ATWO');
                $this->assertSame(['ONE', 'TWO'], $svg['lines'], $root);
                $this->assertSame(['ONE', 'TWO'], AppProbe::request($root, '/placeholder/600x400.svg?text=ONE%5CnTWO')['lines'], $root);
                $this->assertSame(2, AppProbe::request($root, '/placeholder/600x400.png?bg=ffffff&fg=000000&text=ONE%0ATWO')['bands'], $root);
            }
        } finally {
            TestEnv::removeDir($dir);
        }
    }

    private function copyConverted(string $from, string $to): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($from) + 1));
            @mkdir($to . '/' . dirname($rel), 0775, true);
            $data = (string) file_get_contents($f->getPathname());
            if (in_array($f->getExtension(), ['php', 'js', 'html', 'css', 'json', 'md'], true)) {
                $data = str_replace("\n", "\r\n", str_replace("\r\n", "\n", $data));
            }
            file_put_contents($to . '/' . $rel, $data);
        }
        @mkdir($to . '/storage', 0775, true);
    }
}
