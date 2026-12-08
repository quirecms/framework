<?php

declare(strict_types=1);

namespace Quire\Tests\Architecture;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * No Quire package puts a generic class name on a site's pages, so a theme's own `.form` or `.table`
 * never meets Quire's. The default theme's stylesheet loads under every child theme, and what core and
 * the extensions print lands in every theme's markup, so each owns a namespace:
 *
 * - the default theme: `qd-`;
 * - core (the renderer, the account pages): `quire-`, but never a name that starts with an extension's
 *   id, so core's `quire-table` can't meet a future quire/table's classes;
 * - an extension: its id (`quire-search-…`), or the blocks it has always printed, listed once here
 *   (`quire-form` and `quire-download` for quire/forms, `quire-consent` for quire/privacy); it may also
 *   print what core prints (privacy's list of services is a `quire-table`) and the blocks of an extension
 *   it requires (quire/newsletter's sign-up is a `quire-form`);
 * - the default theme's overrides of extensions' templates keep those extensions' classes;
 * - shared by every design: `skip-link` and `visually-hidden`.
 *
 * Checked in the stylesheets a site's pages load and in the classes printed for them: class attributes in
 * templates (with the names inside their Twig expressions) and the renderer's `setAttribute('class', …)`.
 * The admin is its own namespace (`q-`): the admin package, every extension's admin/ templates, and the
 * field widgets extensions give the admin's editor.
 */
final class ClassNamesTest extends TestCase
{
    private const array SHARED = ['skip-link', 'visually-hidden'];

    /** The blocks extensions printed before this rule, kept rather than renamed twice. */
    private const array EXCEPTIONS = ['quire-forms' => ['quire-form', 'quire-download'], 'quire-privacy' => ['quire-consent']];

    /** @var array<string, array{type: ?string, requires: list<string>}>|null */
    private ?array $manifests = null;

    /** @var list<string>|null */
    private ?array $core = null;

    public function testStylesheetsStyleOnlyQuireNamespaces(): void
    {
        $found = [];
        foreach ($this->files('*.css') as $owner => $files) {
            foreach ($files as $path => $css) {
                foreach ($this->selectorClasses($css) as $class) {
                    if (!$this->stylable($owner, $class)) {
                        $found[] = $path.': .'.$class;
                    }
                }
            }
        }

        self::assertSame([], array_values(array_unique($found)), 'Stylesheets style generic class names.');
    }

    public function testPackagesPrintOnlyTheirOwnNamespace(): void
    {
        $found = [];
        foreach ($this->files('*.twig', '*.php') as $owner => $files) {
            foreach ($files as $path => $source) {
                foreach ($this->printedClasses($source) as $class) {
                    if (!$this->printable($owner, $class)) {
                        $found[] = $path.': '.$class;
                    }
                }
            }
        }

        self::assertSame([], array_values(array_unique($found)), 'Packages print class names outside their namespace.');
    }

    public function testTheRuleCatchesAGenericName(): void
    {
        self::assertSame(['qd-x', 'form', 'quire-table'], $this->selectorClasses('.qd-x .form, .quire-table > table { }'));
        self::assertSame(['qd-is-now', 'qd-x', 'form'], $this->printedClasses('<p class="form {{ now ? \'qd-is-now\' }}{{ quire_slot_filled(\'sidebar\') ? \' qd-x\' }}">'));
        self::assertSame(['quire-table'], $this->printedClasses("\$div->setAttribute('class', 'quire-table');"));
        self::assertFalse($this->stylable('quire-theme-default', 'form'));
        self::assertFalse($this->printable('quire-core', 'quire-forms-x'), 'core must not use an extension id');
        self::assertFalse($this->printable('quire-core', 'quire-consent'), 'core must not use an extension block');
        self::assertFalse($this->printable('quire-search', 'quire-form__x'), 'one extension must not use another one\'s block');
        self::assertTrue($this->printable('quire-forms', 'quire-form__field'));
        self::assertTrue($this->printable('quire-core', 'quire-heading-row'));
        self::assertTrue($this->printable('quire-newsletter', 'quire-form__field'), 'newsletter requires forms');
        self::assertFalse($this->printable('quire-search', 'quire-newsletter-x'));
    }

    /**
     * The files of each package that a site's pages use, by the package's id.
     *
     * @return array<string, array<string, string>>
     */
    private function files(string ...$names): array
    {
        $root = \dirname(__DIR__, 2).'/packages';
        $files = [];
        $finder = new Finder()->files()->in($root)->name($names)
            ->exclude(['admin', 'tests', 'vendor', 'node_modules'])
            ->notPath('#(^|/)templates/admin/#')->notName('widget.html.twig')->notPath('#(^|/)templates/(emails?|mail)/#')->notName(['admin*.css', 'preview.css']);
        foreach ($finder as $file) {
            $package = explode('/', $file->getRelativePathname())[0];
            if ('testing' === $package || (str_ends_with($file->getFilename(), '.php') && !str_contains($file->getContents(), "setAttribute('class'"))) {
                continue;
            }
            $files[$this->id($package)]['packages/'.$file->getRelativePathname()] = $file->getContents();
        }

        return $files;
    }

    private function id(string $package): string
    {
        return 'theme-default' === $package ? 'quire-theme-default' : 'quire-'.$package;
    }

    /** @return array<string, array{type: ?string, requires: list<string>}> */
    private function manifests(): array
    {
        if (null === $this->manifests) {
            $this->manifests = [];
            $manifests = glob(\dirname(__DIR__, 2).'/packages/*/composer.json');
            foreach (false === $manifests ? [] : $manifests as $manifest) {
                $data = json_decode((string) file_get_contents($manifest), true, flags: \JSON_THROW_ON_ERROR);
                \assert(\is_array($data) && \is_string($data['name'] ?? null) && \is_array($data['require'] ?? []));
                $requires = array_map(static fn (string $name): string => str_replace('/', '-', $name), array_filter(array_keys($data['require'] ?? []), static fn (string $name): bool => str_starts_with($name, 'quire/')));
                $type = $data['type'] ?? null;
                $this->manifests[str_replace('/', '-', $data['name'])] = ['type' => \is_string($type) ? $type : null, 'requires' => array_values($requires)];
            }
        }

        return $this->manifests;
    }

    /** @return list<string> */
    private function extensionIds(): array
    {
        return array_keys(array_filter($this->manifests(), static fn (array $manifest): bool => 'quire-extension' === $manifest['type']));
    }

    /** @return list<string> What core prints, which every extension may print too. */
    private function coreClasses(): array
    {
        if (null === $this->core) {
            $this->core = [];
            foreach ($this->files('*.twig', '*.php')['quire-core'] ?? [] as $source) {
                array_push($this->core, ...$this->printedClasses($source));
            }
        }

        return $this->core;
    }

    private function stylable(string $owner, string $class): bool
    {
        if ('quire-theme-default' === $owner) {
            return \in_array($class, self::SHARED, true) || str_starts_with($class, 'qd-') || str_starts_with($class, 'quire-');
        }

        return $this->printable($owner, $class);
    }

    private function printable(string $owner, string $class): bool
    {
        if (\in_array($class, self::SHARED, true)) {
            return true;
        }
        if ('quire-theme-default' === $owner) {
            return str_starts_with($class, 'qd-') || str_starts_with($class, 'quire-');
        }

        $blocks = array_merge($this->extensionIds(), ...array_values(self::EXCEPTIONS));
        $owns = static fn (string $prefix): bool => $class === $prefix || str_starts_with($class, $prefix.'-') || str_starts_with($class, $prefix.'_');
        if ('quire-core' === $owner) {
            foreach ($blocks as $block) {
                if ($owns($block)) {
                    return false;
                }
            }

            return str_starts_with($class, 'quire-');
        }

        $prefixes = [$owner, ...self::EXCEPTIONS[$owner] ?? []];
        foreach ($this->manifests()[$owner]['requires'] ?? [] as $required) {
            if (\in_array($required, $this->extensionIds(), true)) {
                array_push($prefixes, $required, ...self::EXCEPTIONS[$required] ?? []);
            }
        }
        foreach ($prefixes as $prefix) {
            if ($owns($prefix)) {
                return true;
            }
        }

        return \in_array($class, $this->coreClasses(), true);
    }

    /** @return list<string> */
    private function selectorClasses(string $css): array
    {
        $css = (string) preg_replace(['#/\*.*?\*/#s', '#url\([^)]*\)|"[^"]*"|\'[^\']*\'#'], '', $css);
        $classes = [];
        preg_match_all('/([^{}]+)\{/', $css, $preludes);
        foreach ($preludes[1] as $prelude) {
            if (str_starts_with(trim($prelude), '@')) {
                continue;
            }
            preg_match_all('/\.(-?[_a-zA-Z][\w-]*)/', $prelude, $names);
            array_push($classes, ...$names[1]);
        }

        return array_values(array_unique($classes));
    }

    /** @return list<string> */
    private function printedClasses(string $source): array
    {
        $values = [];
        preg_match_all('/\bclass=\\\\?"((?:[^"\\\\{]|\{[{%].*?[}%]\}|\\\\(?!"))*)\\\\?"/s', $source, $attributes);
        foreach ($attributes[1] as $attribute) {
            preg_match_all('/\{[{%](.*?)[}%]\}/s', $attribute, $expressions);
            foreach ($expressions[1] as $expression) {
                // The literals a class is made of, not a function's arguments (quire_slot_filled('sidebar'))
                preg_match_all('/(?<![(,])(?<!, )\'\s*([a-z][\w-]*)\'/', $expression, $literals);
                array_push($values, ...$literals[1]);
            }
            $values[] = (string) preg_replace('/\{[{%].*?[}%]\}/s', ' ', $attribute);
        }
        preg_match_all("/setAttribute\\('class', '([^']*)'\\)/", $source, $set);
        array_push($values, ...$set[1]);

        $classes = [];
        foreach ($values as $value) {
            $tokens = preg_split('/\s+/', trim($value));
            foreach (false === $tokens ? [] : $tokens as $class) {
                if (1 === preg_match('/^-?[_a-zA-Z][\w-]*$/', $class)) {
                    $classes[] = $class;
                }
            }
        }

        return array_values(array_unique($classes));
    }
}
