<?php

declare(strict_types=1);

namespace Quire\Tests\Extension;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quire\Extension\Exception\ExtensionRequiredBySiteException;
use Quire\Extension\Exception\InvalidManifestException;
use Quire\Extension\SiteRequirements;
use Quire\Extension\State\SiteRequiredStateStore;

final class SiteRequirementsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/quire-site-requires-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        @unlink($this->dir.'/composer.json');
        rmdir($this->dir);
    }

    public function testReadsTheSitesRequirementsSortedOnce(): void
    {
        $this->composer(['extra' => ['quire' => ['requires' => ['quire-media', 'quire-forms', 'quire-media']]]]);

        self::assertSame(['quire-forms', 'quire-media'], SiteRequirements::read($this->dir));
    }

    public function testNoneWithoutAListOrAComposerFile(): void
    {
        self::assertSame([], SiteRequirements::read($this->dir));

        $this->composer(['name' => 'acme/site']);
        self::assertSame([], SiteRequirements::read($this->dir));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalid(): iterable
    {
        yield 'not a list' => [['quire-media' => true]];
        yield 'a string' => ['quire-media'];
        yield 'a package name' => [['quire/media']];
        yield 'not a string' => [[42]];
        yield 'upper case' => [['Quire-Media']];
    }

    #[DataProvider('invalid')]
    public function testRefusesWhatIsntAListOfIds(mixed $requires): void
    {
        $this->composer(['extra' => ['quire' => ['requires' => $requires]]]);

        $this->expectException(InvalidManifestException::class);
        $this->expectExceptionMessageIsOrContains('extra.quire.requires');
        SiteRequirements::read($this->dir);
    }

    public function testTheStoreAddsThemAndNeverDisablesThem(): void
    {
        $inner = new InMemoryExtensionStateStore(['quire-seo']);
        $store = new SiteRequiredStateStore($inner, ['quire-media']);

        self::assertSame(['quire-media', 'quire-seo'], $store->enabledIds());

        try {
            $store->disable(['quire-seo', 'quire-media']);
            self::fail('A required extension was disabled.');
        } catch (ExtensionRequiredBySiteException $e) {
            self::assertSame(['quire-media'], $e->ids);
        }

        self::assertSame(['quire-seo'], $inner->enabledIds(), 'Nothing was disabled.');

        $store->disable(['quire-seo']);
        self::assertSame(['quire-media'], $store->enabledIds(), 'Required, it stays enabled with nothing stored.');
    }

    /**
     * @param array<string, mixed> $composer
     */
    private function composer(array $composer): void
    {
        file_put_contents($this->dir.'/composer.json', json_encode($composer, \JSON_THROW_ON_ERROR));
    }
}
