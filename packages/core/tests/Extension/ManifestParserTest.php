<?php

declare(strict_types=1);

namespace Quire\Tests\Extension;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quire\Extension\Exception\ExtensionDiscoveryException;
use Quire\Extension\Exception\InvalidManifestException;
use Quire\Extension\ExtensionManifest;
use Quire\Extension\ExtensionType;
use Quire\Extension\ManifestParser;
use Quire\Translation\TranslationDelivery;
use Quire\Translation\TranslationsDeclaration;

final class ManifestParserTest extends TestCase
{
    private FakeComposerInstallation $composer;

    protected function setUp(): void
    {
        $this->composer = new FakeComposerInstallation();
        $this->composer->addPackage('acme/reviews');
        $this->composer->addPackage('acme/quire-star-reviews');
    }

    public function testIgnoresPackagesThatAreNotQuireExtensions(): void
    {
        self::assertNull($this->parse(['name' => 'symfony/console', 'type' => 'library']));
        self::assertNull($this->parse(['name' => 'quire/core', 'type' => 'symfony-bundle']));
        self::assertNull($this->parse(['name' => 'acme/no-type']));
    }

    public function testDerivesDefaultsFromThePackage(): void
    {
        $manifest = $this->parse($this->package('acme/quire-star-reviews', ['description' => 'Stars for everything.']));

        self::assertNotNull($manifest);
        self::assertSame('acme-quire-star-reviews', $manifest->id);
        self::assertSame('acme/quire-star-reviews', $manifest->packageName);
        self::assertSame(ExtensionType::Extension, $manifest->type);
        self::assertSame('1.2.3', $manifest->version);
        self::assertSame($this->composer->packagePath('acme/quire-star-reviews'), $manifest->path);
        self::assertSame('Star Reviews', $manifest->title);
        self::assertSame('Stars for everything.', $manifest->description);
        self::assertNull($manifest->category);
        self::assertNull($manifest->icon);
        self::assertSame([], $manifest->requires);
        self::assertSame([], $manifest->optional);
    }

    public function testReadsAFullManifest(): void
    {
        $manifest = $this->parse($this->package('acme/reviews', [
            'type' => 'quire-theme',
            'description' => 'Composer description',
            'extra' => ['quire' => [
                'id' => 'acme-reviews',
                'title' => 'Reviews',
                'description' => 'Star ratings and reviews.',
                'category' => 'content',
                'icon' => 'star',
                'requires' => ['quire-comments', 'quire-comments'],
                'optional' => ['quire-taxonomy'],
            ]],
        ]));

        self::assertNotNull($manifest);
        self::assertSame('acme-reviews', $manifest->id);
        self::assertSame(ExtensionType::Theme, $manifest->type);
        self::assertSame('Reviews', $manifest->title);
        self::assertSame('Star ratings and reviews.', $manifest->description);
        self::assertSame('content', $manifest->category);
        self::assertSame('star', $manifest->icon);
        self::assertSame(['quire-comments'], $manifest->requires, 'Duplicates are removed.');
        self::assertSame(['quire-taxonomy'], $manifest->optional);
    }

    public function testReadsTheParentOfATheme(): void
    {
        $manifest = $this->parse($this->package('acme/reviews', ['type' => 'quire-theme', 'extra' => ['quire' => ['theme' => ['parent' => 'quire-theme-default']]]]));

        self::assertSame(ExtensionType::Theme, $manifest?->type);
        self::assertSame('quire-theme-default', $manifest->parent);
        self::assertNull($this->parse($this->package('acme/reviews'))?->parent);

        $pictured = $this->parse($this->package('acme/reviews', ['type' => 'quire-theme', 'extra' => ['quire' => ['theme' => ['screenshot' => 'docs/screenshot.png']]]]));
        self::assertSame('docs/screenshot.png', $pictured?->screenshot);
        self::assertStringEndsWith(\DIRECTORY_SEPARATOR.'docs/screenshot.png', (string) $pictured->screenshotPath());
        self::assertNull($manifest->screenshotPath());

        $edition = $this->parse($this->package('acme/reviews', ['type' => 'quire-theme', 'extra' => ['quire' => ['theme' => ['supports' => ['edition', 'edition']]]]]));
        self::assertSame(['edition'], $edition?->supports, 'What it says it draws.');
        self::assertSame([], $manifest->supports);

        self::assertTrue($manifest->parentStylesheets, 'A child theme builds on its parent\'s look unless it says otherwise.');
        $ownLook = $this->parse($this->package('acme/reviews', ['type' => 'quire-theme', 'extra' => ['quire' => ['theme' => ['parent' => 'quire-theme-default', 'parent_stylesheets' => false]]]]));
        self::assertFalse($ownLook?->parentStylesheets);
    }

    public function testReadsTheMenusAThemeDraws(): void
    {
        $manifest = $this->parse($this->package('acme/reviews', ['type' => 'quire-theme', 'extra' => ['quire' => ['theme' => ['menus' => [
            'header' => ['label' => ' Header ', 'description' => 'At the top of every page', 'depth' => 2],
            'footer' => ['label' => 'Footer'],
        ]]]]]));

        self::assertSame([
            'header' => ['label' => 'Header', 'description' => 'At the top of every page', 'depth' => 2],
            'footer' => ['label' => 'Footer', 'description' => null, 'depth' => 1],
        ], $manifest?->menus, 'In their order, the first the main menu; one level unless it says more.');
        self::assertSame([], $this->parse($this->package('acme/reviews', ['type' => 'quire-theme']))?->menus);
    }

    public function testReadsTheNpmPackagesItsScriptsImport(): void
    {
        $manifest = $this->parse($this->package('acme/reviews', ['extra' => ['quire' => ['importmap' => [
            '@hotwired/turbo' => '8.0.23',
            'bootstrap/dist/css/bootstrap.min.css' => '5.3.8',
            'chart.js' => '4.5.0-rc.1',
        ]]]]));

        self::assertSame(['@hotwired/turbo' => '8.0.23', 'bootstrap/dist/css/bootstrap.min.css' => '5.3.8', 'chart.js' => '4.5.0-rc.1'], $manifest?->importmap);
        self::assertSame([], $this->parse($this->package('acme/reviews'))?->importmap);
    }

    public function testReadsWhatAPackageSaysAboutItsTexts(): void
    {
        $default = $this->parse($this->package('acme/reviews'))?->translations();
        self::assertEquals(new TranslationsDeclaration('acme/reviews', ['acme-reviews']), $default, 'English, bundled, in the domain of its ID.');

        $hub = $this->parse($this->package('acme/reviews', ['extra' => ['quire' => ['translations' => ['version' => 1, 'source' => 'pt_BR', 'delivery' => 'hub', 'domains' => ['acme-reviews', 'acme-stars', 'acme-stars']]]]]))?->translations();
        self::assertEquals(new TranslationsDeclaration('acme/reviews', ['acme-reviews', 'acme-stars'], TranslationDelivery::Hub, 'pt_BR'), $hub);

        $this->composer->addPackage('quire/comments');
        $quire = $this->parse($this->package('quire/comments', ['extra' => ['quire' => ['translations' => ['version' => 1, 'domains' => ['quire-comments']]]]]))?->translations();
        self::assertSame(['quire-comments'], $quire?->domains, 'Quire\'s own packages may have "quire-…" domains.');
    }

    public function testADeclarationMadeInCodeIsCheckedToo(): void
    {
        $this->expectExceptionMessageIsOrContains('lists "quire", which is reserved for Quire\'s own packages');

        new TranslationsDeclaration('acme/reviews', ['quire'], TranslationDelivery::Hub);
    }

    public function testAcceptsAnEmptyManifestObject(): void
    {
        self::assertNotNull($this->parse($this->package('acme/reviews', ['extra' => ['quire' => []]])));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function provideInvalidManifests(): iterable
    {
        yield 'extra is not an object' => [['extra' => 'nope'], '"extra" must be a JSON object'];
        yield 'manifest is a list' => [['extra' => ['quire' => ['acme']]], '"extra.quire" must be a JSON object'];
        yield 'invalid ID' => [['extra' => ['quire' => ['id' => 'Acme_Reviews']]], 'IDs may only contain lowercase letters, digits and single hyphens, e.g. "acme-reviews"'];
        yield 'core\'s own ID' => [['extra' => ['quire' => ['id' => 'quire']]], '"quire" is Quire\'s own name, which no extension or theme may take'];
        yield 'core\'s extender ID' => [['extra' => ['quire' => ['id' => 'core']]], '"core" is Quire\'s own name'];
        yield 'a name of core\'s activity' => [['extra' => ['quire' => ['id' => 'user']]], '"user" is a name core uses for its own activity and settings'];
        yield 'a group of core\'s settings' => [['extra' => ['quire' => ['id' => 'site']]], '"site" is a name core uses for its own activity and settings'];
        yield 'typo in a key' => [['extra' => ['quire' => ['require' => []]]], '"extra.quire.require" is not a known key. Did you mean "requires"?'];
        yield 'unknown key' => [['extra' => ['quire' => ['colour' => 'red']]], 'Known keys:'];
        yield 'empty title' => [['extra' => ['quire' => ['title' => '  ']]], '"extra.quire.title" must be a non-empty string'];
        yield 'requires is not a list' => [['extra' => ['quire' => ['requires' => 'quire-comments']]], '"extra.quire.requires" must be a list of extension IDs'];
        yield 'package name instead of ID' => [['extra' => ['quire' => ['requires' => ['quire/comments']]]], 'not package names like "quire/comments"'];
        yield 'requires itself' => [['extra' => ['quire' => ['requires' => ['acme-reviews']]]], 'lists the extension itself ("acme-reviews")'];
        yield 'both required and optional' => [['extra' => ['quire' => ['requires' => ['quire-tags'], 'optional' => ['quire-tags']]]], '"quire-tags" is listed in both'];
        yield 'theme section in an extension' => [['extra' => ['quire' => ['theme' => ['parent' => 'acme-base']]]], '"extra.quire.theme" is only for packages of type "quire-theme"'];
        yield 'theme section is a list' => [['type' => 'quire-theme', 'extra' => ['quire' => ['theme' => ['acme-base']]]], '"extra.quire.theme" must be a JSON object'];
        yield 'unknown theme key' => [['type' => 'quire-theme', 'extra' => ['quire' => ['theme' => ['parnet' => 'acme-base']]]], '"extra.quire.theme.parnet" is not a known key. Known keys: parent, parent_stylesheets, screenshot, supports, menus.'];
        yield 'menus that are a list' => [['type' => 'quire-theme', 'extra' => ['quire' => ['theme' => ['menus' => ['header']]]]], '"extra.quire.theme.menus" must be a JSON object of the menus the theme draws'];
        yield 'a menu name with capitals' => [['type' => 'quire-theme', 'extra' => ['quire' => ['theme' => ['menus' => ['Header' => ['label' => 'Header']]]]]], '"extra.quire.theme.menus.Header": a menu\'s name is up to 32 lowercase letters'];
        yield 'a menu without a label' => [['type' => 'quire-theme', 'extra' => ['quire' => ['theme' => ['menus' => ['header' => ['depth' => 2]]]]]], '"extra.quire.theme.menus.header.label" must be the menu\'s name for people'];
        yield 'a menu too deep' => [['type' => 'quire-theme', 'extra' => ['quire' => ['theme' => ['menus' => ['header' => ['label' => 'Header', 'depth' => 4]]]]]], '"extra.quire.theme.menus.header.depth" must be how many levels the theme draws, from 1 to 3; got 4.'];
        yield 'a menu key it doesn\'t know' => [['type' => 'quire-theme', 'extra' => ['quire' => ['theme' => ['menus' => ['header' => ['label' => 'Header', 'levels' => 2]]]]]], '"extra.quire.theme.menus.header.levels" is not a known key. Known keys: label, description, depth.'];
        yield 'parent_stylesheets that isn\'t true or false' => [['type' => 'quire-theme', 'extra' => ['quire' => ['theme' => ['parent' => 'acme-base', 'parent_stylesheets' => 'no']]]], '"extra.quire.theme.parent_stylesheets" must be true or false; got "no".'];
        yield 'parent_stylesheets without a parent' => [['type' => 'quire-theme', 'extra' => ['quire' => ['theme' => ['parent_stylesheets' => false]]]], '"extra.quire.theme.parent_stylesheets" is only for a theme with a parent.'];
        yield 'something a theme can\'t say it draws' => [['type' => 'quire-theme', 'extra' => ['quire' => ['theme' => ['supports' => ['editions']]]]], '"extra.quire.theme.supports" must be a list of what the theme draws, of: "edition"'];
        yield 'supports that isn\'t a list' => [['type' => 'quire-theme', 'extra' => ['quire' => ['theme' => ['supports' => 'edition']]]], '"extra.quire.theme.supports" must be a list'];
        yield 'screenshot outside the package' => [['type' => 'quire-theme', 'extra' => ['quire' => ['theme' => ['screenshot' => '../shot.png']]]], '"extra.quire.theme.screenshot" must be the path of a PNG, JPEG or WebP image in the package'];
        yield 'screenshot that is no picture' => [['type' => 'quire-theme', 'extra' => ['quire' => ['theme' => ['screenshot' => 'shot.svg']]]], '"extra.quire.theme.screenshot" must be the path of a PNG, JPEG or WebP image'];
        yield 'parent is a package name' => [['type' => 'quire-theme', 'extra' => ['quire' => ['theme' => ['parent' => 'acme/base']]]], '"extra.quire.theme.parent" must be the ID of a theme'];
        yield 'importmap is a list' => [['extra' => ['quire' => ['importmap' => ['@hotwired/turbo']]]], '"extra.quire.importmap" must be a JSON object of packages and their versions'];
        yield 'importmap names a URL' => [['extra' => ['quire' => ['importmap' => ['https://cdn.example.com/turbo.js' => '8.0.23']]]], 'which is not the name of an npm package'];
        yield 'importmap has a range' => [['extra' => ['quire' => ['importmap' => ['@hotwired/turbo' => '^8.0']]]], '"extra.quire.importmap.@hotwired/turbo" must be an exact version, such as "1.2.3", so every site gets the same file; got "^8.0".'];
        yield 'importmap version is not a string' => [['extra' => ['quire' => ['importmap' => ['@hotwired/turbo' => 8]]]], 'must be an exact version'];
        yield 'translations is a list' => [['extra' => ['quire' => ['translations' => ['acme-reviews']]]], '"extra.quire.translations" must be a JSON object'];
        yield 'unknown translations key' => [['extra' => ['quire' => ['translations' => ['version' => 1, 'domain' => 'acme-reviews']]]], '"extra.quire.translations.domain" is not a known key. Known keys: version, source, delivery, domains.'];
        yield 'translations without a version' => [['extra' => ['quire' => ['translations' => ['delivery' => 'hub', 'domains' => ['acme-reviews']]]]], '"extra.quire.translations.version" must be 1, the version of the format this Quire reads; got null.'];
        yield 'a newer translations format' => [['extra' => ['quire' => ['translations' => ['version' => 2]]]], 'got 2. A newer format needs a newer Quire.'];
        yield 'a source that isn\'t a language code' => [['extra' => ['quire' => ['translations' => ['version' => 1, 'source' => 'pt-BR']]]], '"extra.quire.translations.source" must be the language the texts are written in'];
        yield 'an unknown delivery' => [['extra' => ['quire' => ['translations' => ['version' => 1, 'delivery' => 'cdn']]]], '"extra.quire.translations.delivery" must be "bundled" or "hub"; got "cdn".'];
        yield 'from the hub without domains' => [['extra' => ['quire' => ['translations' => ['version' => 1, 'delivery' => 'hub']]]], '"extra.quire.translations.domains" must list the domains of a package whose texts come from the hub'];
        yield 'no domains' => [['extra' => ['quire' => ['translations' => ['version' => 1, 'domains' => []]]]], '"extra.quire.translations.domains" must be a list of translation domains'];
        yield 'a domain that isn\'t one' => [['extra' => ['quire' => ['translations' => ['version' => 1, 'domains' => ['Acme Reviews']]]]], 'lists "Acme Reviews", which is not a domain'];
        yield 'a domain of Quire\'s' => [['extra' => ['quire' => ['translations' => ['version' => 1, 'domains' => ['quire']]]]], 'lists "quire", which is reserved for Quire\'s own packages'];
        yield 'a domain like Quire\'s' => [['extra' => ['quire' => ['translations' => ['version' => 1, 'domains' => ['quire-admin']]]]], 'lists "quire-admin", which is reserved for Quire\'s own packages'];
        yield 'the site\'s domain' => [['extra' => ['quire' => ['translations' => ['version' => 1, 'delivery' => 'hub', 'domains' => ['site']]]]], 'lists "site", which is the site\'s own'];
        yield 'a domain of Symfony\'s' => [['extra' => ['quire' => ['translations' => ['version' => 1, 'domains' => ['security']]]]], 'lists "security", which is one of Symfony\'s own domains'];
        yield 'parent is the theme itself' => [['type' => 'quire-theme', 'extra' => ['quire' => ['theme' => ['parent' => 'acme-reviews']]]], 'is the theme itself'];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('provideInvalidManifests')]
    public function testRejectsInvalidManifestsWithAnActionableMessage(array $overrides, string $expectedMessage): void
    {
        try {
            $this->parse($this->package('acme/reviews', $overrides));
        } catch (InvalidManifestException $e) {
            self::assertStringStartsWith('[acme/reviews] Invalid Quire manifest in composer.json: ', $e->getMessage());
            self::assertStringContainsString($expectedMessage, $e->getMessage());

            return;
        }

        self::fail('An invalid manifest was accepted.');
    }

    public function testFailsWhenTheInstallDirectoryIsMissing(): void
    {
        $this->expectException(ExtensionDiscoveryException::class);
        $this->expectExceptionMessageIsOrContains('[acme/gone] The package should be installed at');

        $this->parse(['name' => 'acme/gone', 'type' => 'quire-extension', 'install-path' => '../acme/gone']);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function providePackageNames(): iterable
    {
        yield 'simple' => ['acme/reviews', 'acme-reviews', 'Reviews'];
        yield 'quire prefix' => ['quire/quire-admin', 'quire-quire-admin', 'Admin'];
        yield 'underscores and dots' => ['Acme.Labs/star_reviews', 'acme-labs-star-reviews', 'Star Reviews'];
    }

    #[DataProvider('providePackageNames')]
    public function testDerivesIdAndTitleFromPackageName(string $packageName, string $expectedId, string $expectedTitle): void
    {
        self::assertSame($expectedId, ManifestParser::idFromPackageName($packageName));
        self::assertSame($expectedTitle, ManifestParser::titleFromPackageName($packageName));
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function package(string $name, array $overrides = []): array
    {
        return [
            'name' => $name,
            'version' => '1.2.3.0',
            'pretty_version' => '1.2.3',
            'type' => 'quire-extension',
            'install-path' => '../'.$name,
            ...$overrides,
        ];
    }

    /**
     * @param array<mixed> $package
     */
    private function parse(array $package): ?ExtensionManifest
    {
        return new ManifestParser()->parse($package, $this->composer->vendorComposerDir());
    }
}
