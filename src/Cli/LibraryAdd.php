<?php
declare(strict_types=1);

namespace Tschueller\DevImages\Cli;

use Tschueller\DevImages\Library\PhotoImporter;
use Tschueller\DevImages\Library\PhotoLibrary;

/**
 * The dialogue of `bin/devimg library:add`: reads options, asks for missing metadata when a person sits at the
 * terminal, and hands everything to PhotoImporter.
 */
final class LibraryAdd
{
    public const USAGE = <<<'TEXT'
    Usage: php bin/devimg library:add <image> [options]

      --id=<id>              name of the photo in URLs (default: from the title)
      --title=<text>         display title
      --alt=<text>           short description of the motif
      --category=<a,b>       one or more category slugs
      --new-category         allow a category that does not exist yet
      --author=<text>        who made the photo
      --license=<name>       "All rights reserved", CC0-1.0, PDM-1.0, CC-BY-4.0, CC-BY-SA-4.0 or another name
      --license-url=<url>    link to the license (filled in for the CC licenses above)
      --source=<url>         page a photo by someone else comes from; leave out for your own photo
      --max-edge=<pixels>    longest side of the stored photo (default 2400)

    Missing values are asked for in a terminal; without a terminal the command stops and names them.
    For your own photo the dialogue stores "All rights reserved" unless you enter another license.

    TEXT;

    private const LICENSE_URLS = [
        'CC0-1.0' => 'https://creativecommons.org/publicdomain/zero/1.0/',
        'PDM-1.0' => 'https://creativecommons.org/publicdomain/mark/1.0/',
        'CC-BY-4.0' => 'https://creativecommons.org/licenses/by/4.0/',
        'CC-BY-SA-4.0' => 'https://creativecommons.org/licenses/by-sa/4.0/',
    ];
    private const OPTIONS = ['id', 'title', 'alt', 'category', 'author', 'license', 'license-url', 'source', 'max-edge'];

    /** @var array<string, string> option values given on the command line */
    private array $options = [];
    /** @var list<string> required options that are missing and cannot be asked for */
    private array $missing = [];
    private bool $allowNewCategory = false;

    /**
     * @param PhotoImporter $importer    Does the actual work.
     * @param list<string>  $categories  Slugs that already exist.
     * @param resource      $in          Input for answers.
     * @param resource      $out         Output for questions and results.
     * @param resource      $err         Output for errors.
     * @param bool          $interactive Whether missing values may be asked for.
     * @param string        $knownAuthor Author of the latest own photo, suggested for the next one.
     */
    public function __construct(
        private PhotoImporter $importer,
        private array $categories,
        private $in,
        private $out,
        private $err,
        private bool $interactive,
        private string $knownAuthor = '',
    ) {
    }

    /**
     * Runs the command and returns the process exit code: 0 added (or help shown), 1 not added.
     *
     * @param list<string> $args Arguments after "library:add".
     */
    public function run(array $args): int
    {
        try {
            $file = $this->parse($args);
            if ($file === null) {
                $this->write(self::USAGE);
                return 0;
            }
            $maxEdge = $this->maxEdge();
            $info = $this->importer->inspect($file, $maxEdge);
            $this->write(sprintf("Image: %dx%d %s -> stored as %dx%d JPEG\n", $info['width'], $info['height'], strtoupper($info['type']), $info['outWidth'], $info['outHeight']));
            foreach ($info['warnings'] as $warning) {
                $this->write("Warning: $warning\n");
            }

            [$id, $meta] = $this->collect($file);
            if ($this->missing !== []) {
                throw new \RuntimeException('Missing options: ' . implode(', ', $this->missing) . '. Nothing was added.');
            }
            $paths = $this->importer->import($file, $id, $meta, $maxEdge);
        } catch (\RuntimeException $e) {
            fwrite($this->err, 'Error: ' . $e->getMessage() . "\n");
            return 1;
        }

        $this->write("Added {$paths['image']}\n      {$paths['sidecar']}\n");
        $this->write("library/own/ is not part of git: for a server, upload both files to its library/own/ folder.\n");
        if (array_diff($meta['categories'], $this->categories) !== []) {
            $this->write("Title and description of a new category can be set in library/own/categories.json.\n");
        }
        if (PhotoLibrary::needsLicenseReview($meta['license'], $meta['source_url'])) {
            $this->write("Note: license '{$meta['license']}' needs review (attribution/redistribution terms), see docs/photo-library.md.\n");
        } elseif (PhotoLibrary::isReserved($meta['license'])) {
            $this->write("Note: 'All rights reserved' is not a protection: whoever reaches the service can still fetch the photo.\n");
        }
        return 0;
    }

    /**
     * Splits the arguments into options and the input file.
     *
     * @param list<string> $args Command line arguments.
     * @return string|null The input file, or null if help was requested.
     * @throws \RuntimeException For unknown options or a wrong number of files.
     */
    private function parse(array $args): ?string
    {
        $files = [];
        foreach ($args as $arg) {
            if ($arg === '--help' || $arg === '-h') {
                return null;
            }
            if ($arg === '--new-category') {
                $this->allowNewCategory = true;
                continue;
            }
            if (!str_starts_with($arg, '--')) {
                $files[] = $arg;
                continue;
            }
            [$name, $value] = array_pad(explode('=', substr($arg, 2), 2), 2, null);
            if (!in_array($name, self::OPTIONS, true) || $value === null) {
                throw new \RuntimeException("Unknown option '$arg'. Options are written as --name=value; see --help.");
            }
            $this->options[$name] = $value;
        }
        if (count($files) !== 1) {
            throw new \RuntimeException('Give exactly one image file; see --help.');
        }
        return $files[0];
    }

    /** The --max-edge option, or the default. */
    private function maxEdge(): int
    {
        $value = $this->options['max-edge'] ?? (string) PhotoImporter::DEFAULT_MAX_EDGE;
        if (preg_match('/^\d{3,5}$/', $value) !== 1) {
            throw new \RuntimeException('--max-edge must be a number of pixels between 100 and 99999.');
        }
        return (int) $value;
    }

    /**
     * Gathers id and metadata from options and answers. Own photos and photos by others get different questions.
     *
     * @param string $file Input file, used to suggest the id if the title yields none.
     * @return array{0: string, 1: array<string, mixed>} Id and sidecar content.
     */
    private function collect(string $file): array
    {
        $title = $this->value('title', 'Title');
        $suggestion = PhotoImporter::suggestId($title) ?: PhotoImporter::suggestId($file);
        $id = $this->value('id', 'ID (name in the image address)', $suggestion === '' ? null : $suggestion, false, function (string $id): ?string {
            return $this->importer->idExists($id) ? "The id '$id' already exists in the library." : null;
        });
        $alt = $this->value('alt', 'Describe the motif in a few words');
        $categories = $this->categories();

        if ($this->isOwnPhoto()) {
            $default = $this->interactive && $this->knownAuthor !== '' ? $this->knownAuthor : null;
            $author = $this->value('author', 'Your name', $default);
            $license = $this->ownLicense();
            $source = '';
        } else {
            $author = $this->value('author', 'Author (who made the photo)');
            $license = $this->value('license', 'License the author gave it (' . implode(', ', array_keys(self::LICENSE_URLS)) . ', or its name)');
            $source = null; // asked after the license link
        }
        $license = $this->canonicalLicense($license);
        $licenseUrl = $this->licenseUrl($license);
        // fieldError() accepts an empty source, but a photo by someone else needs one to document its origin.
        $source ??= $this->value('source', 'Source URL (page the photo comes from)', null, false, static function (string $url): ?string {
            return $url === '' ? 'A photo by someone else needs the address of the page it comes from.' : null;
        });

        return [$id, [
            'title' => $title,
            'categories' => $categories,
            'author' => $author,
            'license' => $license,
            'license_url' => $licenseUrl,
            'source_url' => $source,
            'alt' => $alt,
            'retrieved' => date('Y-m-d'),
        ]];
    }

    /**
     * Own photo or by someone else? A --source option answers it; without a terminal a missing source means own.
     */
    private function isOwnPhoto(): bool
    {
        if (isset($this->options['source'])) {
            return trim($this->options['source']) === '';
        }
        return !$this->interactive || $this->yesNo('Is this your own photo?', true);
    }

    /**
     * The license of an own photo. The dialogue suggests keeping all rights, so releasing a photo takes typing the
     * license name; without a terminal the license has to be named.
     */
    private function ownLicense(): string
    {
        if (!$this->interactive) {
            return $this->value('license', 'License');
        }
        if (!isset($this->options['license'])) {
            $this->write("Press Enter to keep all rights, or type a license such as CC0-1.0 (anyone may use the photo, cannot be undone).\n");
        }
        return $this->value('license', 'License of your photo', PhotoLibrary::ALL_RIGHTS_RESERVED, false, static function (string $license): ?string {
            return in_array(strtolower($license), ['y', 'yes', 'n', 'no'], true) ? 'Type a license name, or press Enter to keep all rights.' : null;
        });
    }

    /**
     * Writes known license names in their usual form, whatever letter case was typed.
     *
     * @param string $license License name as entered.
     */
    private function canonicalLicense(string $license): string
    {
        if (strcasecmp($license, 'CC0') === 0) {
            return 'CC0-1.0';
        }
        foreach ([PhotoLibrary::ALL_RIGHTS_RESERVED, ...array_keys(self::LICENSE_URLS)] as $known) {
            if (strcasecmp($known, $license) === 0) {
                return $known;
            }
        }
        return $license;
    }

    /**
     * The license link: filled in for known licenses, none for "All rights reserved", otherwise asked for.
     *
     * @param string $license License name; empty if it is missing without a terminal.
     */
    private function licenseUrl(string $license): string
    {
        if (isset(self::LICENSE_URLS[$license])) {
            $this->options['license-url'] ??= self::LICENSE_URLS[$license];
        }
        if ($license === '' || (PhotoLibrary::isReserved($license) && !isset($this->options['license-url']))) {
            return '';
        }
        return $this->value('license-url', 'License URL (page with the license text)');
    }

    /**
     * Asks a yes/no question until the answer is one of both.
     *
     * @param string $question Question without the choice hint.
     * @param bool   $default  Result of an empty answer.
     */
    private function yesNo(string $question, bool $default): bool
    {
        while (true) {
            $answer = strtolower($this->ask($question . ($default ? ' [Y/n]: ' : ' [y/N]: ')));
            if ($answer === '') {
                return $default;
            }
            if (in_array($answer, ['y', 'yes', 'n', 'no'], true)) {
                return $answer[0] === 'y';
            }
            $this->write("  Please answer y or n.\n");
        }
    }

    /**
     * One value: from its option, otherwise asked for, otherwise the default. An invalid option is an error, an
     * invalid answer is asked again.
     *
     * @param string                        $field    Option name, also used for validation.
     * @param string                        $question Text of the question.
     * @param string|null                   $default  Value for an empty answer; null makes the value required.
     * @param bool                          $mayBeEmpty Whether an empty value is valid.
     * @param (callable(string): ?string)|null $check Additional check returning an error message.
     */
    private function value(string $field, string $question, ?string $default = null, bool $mayBeEmpty = false, ?callable $check = null): string
    {
        $validate = static function (string $value) use ($field, $check): ?string {
            return PhotoImporter::fieldError($field, $value) ?? ($check === null ? null : $check($value));
        };
        if (isset($this->options[$field])) {
            $value = trim($this->options[$field]);
            $error = $validate($value);
            if ($error !== null) {
                throw new \RuntimeException("--$field: $error");
            }
            return $value;
        }
        if (!$this->interactive) {
            if ($default === null) {
                $this->missing[] = "--$field";
                return '';
            }
            $error = $validate($default);
            if ($error !== null) {
                throw new \RuntimeException("--$field: $error");
            }
            return $default;
        }
        while (true) {
            $suffix = $default === null || $default === '' ? '' : " [$default]";
            $answer = $this->ask("$question$suffix: ");
            $value = $answer === '' && ($default !== null || $mayBeEmpty) ? (string) $default : $answer;
            $error = $validate($value);
            if ($error === null) {
                return $value;
            }
            $this->write("  $error\n");
        }
    }

    /**
     * The categories; each one that does not exist yet needs a confirmation, so a typo does not create a category.
     *
     * @return list<string>
     */
    private function categories(): array
    {
        if (isset($this->options['category'])) {
            $list = $this->split($this->options['category']);
            $error = $this->categoryError($list);
            if ($error !== null) {
                throw new \RuntimeException("--category: $error");
            }
            $new = array_diff($list, $this->categories);
            if ($new !== [] && !$this->allowNewCategory && !($this->interactive && $this->confirmNew($new))) {
                throw new \RuntimeException('New category ' . implode(', ', $new) . ': add --new-category to create it. Nothing was added.');
            }
            return $list;
        }
        if (!$this->interactive) {
            $this->missing[] = '--category';
            return [];
        }
        $existing = $this->categories === [] ? 'none yet' : implode(', ', $this->categories);
        while (true) {
            $list = $this->split($this->ask("Categories, comma separated (existing: $existing): "));
            $error = $this->categoryError($list);
            if ($error !== null) {
                $this->write("  $error\n");
                continue;
            }
            $new = array_diff($list, $this->categories);
            if ($new === [] || $this->allowNewCategory || $this->confirmNew($new)) {
                return $list;
            }
        }
    }

    /**
     * Splits a comma separated list, dropping empty parts and duplicates.
     *
     * @param string $value Input such as "city, water".
     * @return list<string>
     */
    private function split(string $value): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', $value)), static fn (string $s): bool => $s !== '')));
    }

    /**
     * Validates a category list.
     *
     * @param list<string> $list Slugs.
     * @return string|null Error message, or null if the list is acceptable.
     */
    private function categoryError(array $list): ?string
    {
        if ($list === []) {
            return 'Give at least one category.';
        }
        foreach ($list as $slug) {
            $error = PhotoImporter::fieldError('category', $slug);
            if ($error !== null) {
                return $error;
            }
        }
        return null;
    }

    /**
     * Asks whether new categories should be created; only an explicit yes counts.
     *
     * @param array<string> $new Slugs that do not exist yet.
     */
    private function confirmNew(array $new): bool
    {
        $answer = strtolower($this->ask('New category: ' . implode(', ', $new) . '. Create it? [y/N]: '));
        return $answer === 'y' || $answer === 'yes';
    }

    /**
     * Asks one question and returns the trimmed answer.
     *
     * @param string $question Prompt text.
     * @throws \RuntimeException If the input ends (Ctrl+Z / Ctrl+D).
     */
    private function ask(string $question): string
    {
        $this->write($question);
        $line = fgets($this->in);
        if ($line === false) {
            throw new \RuntimeException('Input ended. Nothing was added.');
        }
        return trim($line);
    }

    /** Writes to the normal output. */
    private function write(string $text): void
    {
        fwrite($this->out, $text);
    }
}
