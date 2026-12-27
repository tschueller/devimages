<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Support;

use Tschueller\DevImages\Config\Config;
use Tschueller\DevImages\Image\AvatarSpec;
use Tschueller\DevImages\Image\Color;
use Tschueller\DevImages\Image\PlaceholderSpec;
use Tschueller\DevImages\Image\RasterPlaceholder;
use Tschueller\DevImages\Image\SvgPlaceholder;
use Tschueller\DevImages\Image\TextLayout;
use Tschueller\DevImages\Library\PhotoLibrary;

/**
 * Runtime capability checks, used by `bin/devimg doctor` and the token-protected /_diag endpoint.
 * Each check is a real test (not an assumption), so it can prove what a given host supports.
 */
final class Environment
{
    /**
     * @param Config       $config  Paths and limits to check against.
     * @param Storage      $storage Runtime directories whose write access is tested.
     * @param PhotoLibrary $library Library whose content is checked.
     */
    public function __construct(private Config $config, private Storage $storage, private PhotoLibrary $library)
    {
    }

    /** @return list<array{name: string, status: string, detail: string}> status: ok|warn|fail */
    public function checks(): array
    {
        $r = [];
        $add = static function (string $name, string $status, string $detail) use (&$r): void {
            $r[] = ['name' => $name, 'status' => $status, 'detail' => $detail];
        };

        $add('PHP version', version_compare(PHP_VERSION, '8.3.0', '>=') ? 'ok' : 'fail', PHP_VERSION . ' (' . PHP_SAPI . ', ' . PHP_OS_FAMILY . '); required >= 8.3, recommended >= 8.4');
        foreach (['gd' => 'fail', 'mbstring' => 'fail', 'exif' => 'warn', 'fileinfo' => 'warn'] as $ext => $level) {
            $add("Extension $ext", extension_loaded($ext) ? 'ok' : $level, extension_loaded($ext) ? 'loaded' : ($level === 'warn' ? 'missing (optional)' : 'missing (required)'));
        }

        if (extension_loaded('gd')) {
            $gd = gd_info();
            $add('GD FreeType', !empty($gd['FreeType Support']) ? 'ok' : 'fail', !empty($gd['FreeType Support']) ? 'supported' : 'missing: raster placeholders and avatar initials need it; SVG still works');
            $add('GD JPEG', !empty($gd['JPEG Support']) ? 'ok' : 'fail', !empty($gd['JPEG Support']) ? 'supported' : 'missing');
            $add('GD PNG', !empty($gd['PNG Support']) ? 'ok' : 'fail', !empty($gd['PNG Support']) ? 'supported' : 'missing');
            $add('GD WebP', !empty($gd['WebP Support']) ? 'ok' : 'fail', !empty($gd['WebP Support']) ? 'supported' : 'missing: WebP is a required output format of DevImages');
        }

        $font = $this->config->path('font');
        $fontOk = is_readable($font);
        $add('Font file', $fontOk ? 'ok' : 'fail', $fontOk ? 'readable' : 'not readable (paths.font)');
        if ($fontOk && function_exists('imagettfbbox')) {
            $box = @imagettfbbox(12, 0, $font, 'Test');
            $add('FreeType text rendering', $box !== false ? 'ok' : 'fail', $box !== false ? 'text can be measured' : 'imagettfbbox failed');
        }

        foreach (AvatarSpec::WEIGHTS as $weight => $face) {
            $file = $this->config->root() . "/resources/fonts/NotoSans-$face.ttf";
            $ok = is_readable($file) && (!function_exists('imagettfbbox') || @imagettfbbox(12, 0, $file, 'TS') !== false);
            $add("Avatar font $weight", $ok ? 'ok' : 'fail', $ok ? "Noto Sans $face" : "Cannot use NotoSans-$face.ttf");
        }

        foreach ($this->renderChecks() as [$name, $ok, $detail]) {
            $add($name, $ok ? 'ok' : 'fail', $detail);
        }

        $add('memory_limit', $this->memoryOk() ? 'ok' : 'warn', (string) ini_get('memory_limit') . ($this->memoryOk() ? '' : '; too small for limits.max_source_pixels (about 10 bytes per source pixel are needed): larger library images would be refused. Lower limits.max_source_pixels or raise memory_limit'));

        $off = $this->disabledProtections();
        $add('Resource protection', $off === [] ? 'ok' : 'warn', $off === [] ? 'all mechanisms enabled' : 'switched off: ' . implode(', ', $off));
        $add('Server cache', 'ok', $this->config->get('cache.enabled') ? 'enabled' : 'disabled (cache.enabled)');

        [$ok, $detail] = $this->storageTest();
        $add('Storage writable', $ok ? 'ok' : 'fail', $detail);
        [$ok, $detail] = $this->lockTest();
        $add('File locking (flock)', $ok ? 'ok' : 'warn', $detail);

        $add('Library', count($this->library->all()) > 0 ? 'ok' : 'warn', count($this->library->all()) . ' images, ' . count($this->library->categories()) . ' categories');
        foreach ($this->library->problems() as $p) {
            $add('Library problem', 'warn', $p);
        }
        foreach ($this->config->warnings() as $w) {
            $add('Config', 'warn', $w);
        }
        return $r;
    }

    /** @return list<string> names of the protection mechanisms the configuration has switched off */
    private function disabledProtections(): array
    {
        if (!$this->config->get('protection.enabled')) {
            return ['all (protection.enabled)'];
        }
        $names = ['client_limit_enabled' => 'client rate limit', 'global_limit_enabled' => 'global rate limit', 'svg_limit_enabled' => 'SVG rate limit', 'concurrency_enabled' => 'concurrency limit'];
        return array_values(array_filter($names, fn (string $key): bool => !$this->config->get("protection.$key"), ARRAY_FILTER_USE_KEY));
    }

    /** Photos need about 10 bytes per source pixel (decoded copy plus target); see PhotoRenderer::assertMemory(). */
    private function memoryOk(): bool
    {
        $limit = ini_get('memory_limit');
        if ($limit === false || $limit === '-1') {
            return true;
        }
        $bytes = (int) $limit * match (strtolower(substr($limit, -1))) {
            'g' => 1073741824,
            'm' => 1048576,
            'k' => 1024,
            default => 1,
        };
        return $bytes >= (int) $this->config->get('limits.max_source_pixels') * 10 + 8 * 1048576;
    }

    /**
     * Renders a real image in every output format. A green result proves the whole rendering chain
     * (GD, FreeType, font, encoders) instead of only listing extensions.
     *
     * @return list<array{0: string, 1: bool, 2: string}>
     */
    private function renderChecks(): array
    {
        $out = [];
        if (!extension_loaded('gd') || !is_readable($this->config->path('font'))) {
            return $out;
        }
        $layout = new TextLayout($this->config->path('font'));
        $raster = new RasterPlaceholder($this->config, $layout);
        foreach (['png' => IMAGETYPE_PNG, 'jpg' => IMAGETYPE_JPEG, 'webp' => IMAGETYPE_WEBP] as $format => $type) {
            try {
                $spec = new PlaceholderSpec(200, 100, $format, new Color(59, 130, 246), new Color(0, 0, 0), 'Test');
                $bytes = $raster->render($spec);
                $info = @getimagesizefromstring($bytes);
                // Fully decode the result (not only read its header) to prove the encoder wrote a usable image.
                $image = $info !== false ? @imagecreatefromstring($bytes) : false;
                $ok = $image !== false && $info[2] === $type && imagesx($image) === 200 && imagesy($image) === 100;
                $out[] = ["Render $format", $ok, $ok ? 'placeholder rendered and decoded' : 'output is not a valid ' . $format . ' image'];
            } catch (\Throwable $e) {
                $out[] = ["Render $format", false, 'rendering failed: ' . get_class($e)];
            }
        }
        try {
            $spec = new PlaceholderSpec(200, 100, 'svg', new Color(59, 130, 246), new Color(0, 0, 0), 'Test');
            // SVG is plain text and needs no XML extension to be served, so the check must not depend on one either:
            // well-formedness is verified only where an XML parser is available.
            $svg = (new SvgPlaceholder($layout))->render($spec);
            $ok = str_starts_with($svg, '<?xml') && str_contains($svg, '<svg') && str_contains($svg, 'width="200"');
            if ($ok && class_exists(\DOMDocument::class)) {
                $ok = (new \DOMDocument())->loadXML($svg) !== false;
            }
            $out[] = ['Render svg', $ok, $ok ? 'placeholder rendered' . (class_exists(\DOMDocument::class) ? ' and parsed' : '') : 'SVG output is malformed'];
        } catch (\Throwable $e) {
            $out[] = ['Render svg', false, 'rendering failed: ' . get_class($e)];
        }
        return $out;
    }

    /** @return array{0: bool, 1: string} */
    private function storageTest(): array
    {
        try {
            $file = $this->storage->dir('state') . '/doctor-' . bin2hex(random_bytes(4));
            $a = $file . '.a';
            $b = $file . '.b';
            if (@file_put_contents($a, 'x') === false || @file_put_contents($b, 'y') === false) {
                return [false, 'cannot write to storage directory'];
            }
            $renamed = @rename($a, $b); // atomic replace is what the cache relies on
            $content = @file_get_contents($b);
            @unlink($a);
            @unlink($b);
            return $renamed && $content === 'x' ? [true, 'writable; atomic rename over existing file works'] : [false, 'rename over an existing file failed'];
        } catch (\Throwable $e) {
            return [false, 'storage directory not usable'];
        }
    }

    /** @return array{0: bool, 1: string} */
    private function lockTest(): array
    {
        try {
            $file = $this->storage->dir('locks') . '/doctor.lock';
            $h1 = fopen($file, 'c');
            $h2 = fopen($file, 'c');
            if ($h1 === false || $h2 === false) {
                return [false, 'cannot open lock file'];
            }
            $first = flock($h1, LOCK_EX | LOCK_NB);
            $second = flock($h2, LOCK_EX | LOCK_NB);
            flock($h1, LOCK_UN);
            fclose($h1);
            fclose($h2);
            return $first && !$second
                ? [true, 'exclusive locks work']
                : [false, 'flock does not exclude concurrent handles; identical images may occasionally be generated twice (results stay consistent)'];
        } catch (\Throwable $e) {
            return [false, 'lock test failed'];
        }
    }
}
