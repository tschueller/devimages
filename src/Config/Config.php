<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Config;

/** Immutable, validated configuration with dot-notation access. */
final class Config
{
    /**
     * Use load() in application code; the constructor takes already validated values.
     *
     * @param array<string, mixed> $values   Validated configuration, grouped by section.
     * @param string               $root     Project root; relative paths are resolved against it.
     * @param list<string>         $warnings Problems found while validating (ignored or reset values).
     */
    public function __construct(
        private array $values,
        private string $root,
        private array $warnings = [],
    ) {
    }

    /**
     * Loads defaults + operator override (config/config.php, $overrideFile or env DEVIMG_CONFIG).
     * Invalid values fall back to the default and are reported in warnings(); loading never fails.
     *
     * @param string      $root         Project root directory.
     * @param string|null $overrideFile Operator config file; null uses DEVIMG_CONFIG or config/config.php.
     */
    public static function load(string $root, ?string $overrideFile = null): self
    {
        $defaults = require $root . '/config/config.defaults.php';
        $warnings = [];
        $override = [];

        $file = $overrideFile ?? (getenv('DEVIMG_CONFIG') ?: $root . '/config/config.php');
        if (is_file($file)) {
            try {
                $loaded = (static fn () => require $file)();
                if (is_array($loaded)) {
                    $override = $loaded;
                } else {
                    $warnings[] = 'Config file must return an array; ignored.';
                }
            } catch (\Throwable $e) {
                $warnings[] = 'Config file could not be loaded: ' . $e->getMessage();
            }
        }

        [$values, $w] = ConfigValidator::merge($defaults, $override);
        return new self($values, $root, array_merge($warnings, $w));
    }

    /**
     * Returns a value by dot notation, e.g. "limits.max_width".
     *
     * @param string $key Section and key separated by a dot.
     * @throws \InvalidArgumentException For unknown keys (a programming error, not an operator error).
     */
    public function get(string $key): mixed
    {
        $node = $this->values;
        foreach (explode('.', $key) as $part) {
            if (!is_array($node) || !array_key_exists($part, $node)) {
                throw new \LogicException("Unknown config key: $key");
            }
            $node = $node[$part];
        }
        return $node;
    }

    /**
     * Resolves a configured path (section "paths") to an absolute path without trailing slash.
     *
     * @param string $key Key in the "paths" section, e.g. "storage".
     */
    public function path(string $key): string
    {
        $p = (string) $this->get('paths.' . $key);
        if (preg_match('#^([A-Za-z]:[\\\\/]|/)#', $p) === 1) {
            return rtrim($p, '/\\');
        }
        return $this->root . '/' . trim($p, '/\\');
    }

    /** Project root directory. */
    public function root(): string
    {
        return $this->root;
    }

    /**
     * Problems found while loading the configuration, for `bin/devimg config:check`.
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * All values, grouped by section.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->values;
    }
}
