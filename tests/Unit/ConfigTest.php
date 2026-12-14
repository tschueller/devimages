<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Tests\Unit;

use Tschueller\DevImages\Config\Config;
use Tschueller\DevImages\Tests\Support\TestEnv;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    private function load(array $override): Config
    {
        $dir = TestEnv::tempDir('cfg');
        $file = $dir . '/c.php';
        file_put_contents($file, '<?php return ' . var_export($override, true) . ';');
        try {
            return Config::load(TestEnv::root(), $file);
        } finally {
            TestEnv::removeDir($dir);
        }
    }

    public function testDefaultsAreUsedWithoutOverride(): void
    {
        $c = Config::load(TestEnv::root(), TestEnv::root() . '/tests/.tmp/does-not-exist.php');
        $this->assertSame(2000, $c->get('limits.max_size'));
        $this->assertSame(10, $c->get('limits.min_size'));
        $this->assertSame([], $c->warnings());
    }

    public function testValidOverrideIsApplied(): void
    {
        $c = $this->load(['limits' => ['max_size' => 1000], 'cache' => ['ttl_days' => 7]]);
        $this->assertSame(1000, $c->get('limits.max_size'));
        $this->assertSame(7, $c->get('cache.ttl_days'));
        $this->assertSame([], $c->warnings());
    }

    public function testInvalidValuesFallBackToDefaultWithWarning(): void
    {
        $c = $this->load(['limits' => ['max_size' => 'big', 'max_pixels' => -5, 'min_size' => 15], 'defaults' => ['placeholder_bg' => 'zzz']]);
        $this->assertSame(2000, $c->get('limits.max_size'));
        $this->assertSame(4000000, $c->get('limits.max_pixels'));
        $this->assertSame(10, $c->get('limits.min_size'));
        $this->assertSame('d1d5db', $c->get('defaults.placeholder_bg'));
        $this->assertCount(4, $c->warnings());
    }

    public function testProtectionAndCacheSwitchesAcceptBooleansOnly(): void
    {
        $c = $this->load(['cache' => ['enabled' => false], 'protection' => ['enabled' => 0, 'svg_limit_enabled' => 'no']]);
        $this->assertFalse($c->get('cache.enabled'));
        $this->assertTrue($c->get('protection.enabled'), 'a protection is never switched off by a mistyped value');
        $this->assertTrue($c->get('protection.svg_limit_enabled'));
        $this->assertCount(2, $c->warnings());
    }

    public function testHardCeilingsCannotBeExceeded(): void
    {
        $c = $this->load(['limits' => ['max_size' => 100000, 'max_pixels' => 999999999], 'protection' => ['max_concurrent_generations' => 5000]]);
        $this->assertSame(2000, $c->get('limits.max_size'));
        $this->assertSame(4000000, $c->get('limits.max_pixels'));
        $this->assertSame(4, $c->get('protection.max_concurrent_generations'));
    }

    public function testFooterLinksAcceptWebAddressesAndLocalPathsOnly(): void
    {
        $c = $this->load(['site' => ['imprint_url' => 'https://example.com/legal?lang=de#top', 'privacy_url' => '/privacy.html']]);
        $this->assertSame('https://example.com/legal?lang=de#top', $c->get('site.imprint_url'));
        $this->assertSame('/privacy.html', $c->get('site.privacy_url'));
        $this->assertSame([], $c->warnings());

        $bad = $this->load(['site' => ['imprint_url' => 'javascript:alert(1)', 'privacy_url' => '//other.example']]);
        $this->assertSame(['', ''], [$bad->get('site.imprint_url'), $bad->get('site.privacy_url')]);
        $this->assertCount(2, $bad->warnings());
    }

    public function testDisclaimerIsOneLineOfPlainTextAndALinkLikeTheLegalOnes(): void
    {
        $c = $this->load(['site' => ['disclaimer_notice' => "  Privat – <b>nur</b> zum Testen.\n", 'disclaimer_url' => '/disclaimer.html']]);
        $this->assertSame('Privat – <b>nur</b> zum Testen.', $c->get('site.disclaimer_notice'), 'trimmed, kept as text');
        $this->assertSame('/disclaimer.html', $c->get('site.disclaimer_url'));
        $this->assertSame([], $c->warnings());

        foreach (["two\nlines", "bell\x07", "broken \xC3", str_repeat('ä', 301), ['array']] as $invalid) {
            $c = $this->load(['site' => ['disclaimer_notice' => $invalid, 'disclaimer_url' => 'javascript:alert(1)']]);
            $this->assertSame(['', ''], [$c->get('site.disclaimer_notice'), $c->get('site.disclaimer_url')]);
            $this->assertCount(2, $c->warnings());
        }
        $this->assertSame(str_repeat('ä', 300), $this->load(['site' => ['disclaimer_notice' => str_repeat('ä', 300)]])->get('site.disclaimer_notice'));
    }

    public function testUnknownKeysAndSectionsAreIgnoredWithWarning(): void
    {
        $c = $this->load(['nonsense' => ['a' => 1], 'limits' => ['bogus' => 1]]);
        $this->assertCount(2, $c->warnings());
    }

    public function testMinLargerThanMaxResetsBoth(): void
    {
        $c = $this->load(['limits' => ['min_size' => 500, 'max_size' => 100]]);
        $this->assertSame(10, $c->get('limits.min_size'));
        $this->assertSame(2000, $c->get('limits.max_size'));
        $this->assertNotEmpty($c->warnings());
    }

    public function testImpossibleSizeAndPixelCombinationIsRejected(): void
    {
        // review finding M4: min_size 100 needs at least 10 000 pixels; 9000 would make every size invalid
        $c = $this->load(['limits' => ['min_size' => 100, 'max_size' => 500, 'max_pixels' => 9000]]);
        $this->assertSame(4000000, $c->get('limits.max_pixels'));
        $this->assertSame(100, $c->get('limits.min_size'));
        $this->assertNotEmpty($c->warnings());
        $ok = $this->load(['limits' => ['min_size' => 100, 'max_size' => 500, 'max_pixels' => 10000]]);
        $this->assertSame(10000, $ok->get('limits.max_pixels'));
        $this->assertSame([], $ok->warnings());
    }

    public function testBrokenConfigFileDoesNotBreakLoading(): void
    {
        $dir = TestEnv::tempDir('cfg');
        file_put_contents($dir . '/c.php', '<?php throw new RuntimeException("boom");');
        $c = Config::load(TestEnv::root(), $dir . '/c.php');
        TestEnv::removeDir($dir);
        $this->assertSame(2000, $c->get('limits.max_size'));
        $this->assertNotEmpty($c->warnings());
    }

    public function testPathsResolveRelativeAndAbsolute(): void
    {
        $c = $this->load(['paths' => ['library' => 'my/lib', 'storage' => '/abs/storage']]);
        $this->assertSame(TestEnv::root() . '/my/lib', $c->path('library'));
        $this->assertSame('/abs/storage', $c->path('storage'));
    }
}
