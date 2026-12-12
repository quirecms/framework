<?php

declare(strict_types=1);

namespace Quire\Tests\Theme;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quire\Extend\Assets;
use Quire\Extension\InstalledExtensions;
use Quire\Theme\Internal\AssetsPass;
use Quire\Theme\Internal\ImportMapConfigReader;
use Quire\Theme\Internal\ShippedPackages;
use Quire\Theme\Themes;
use Symfony\Component\AssetMapper\Exception\RuntimeException;
use Symfony\Component\AssetMapper\ImportMap\ImportMapEntry;
use Symfony\Component\AssetMapper\ImportMap\ImportMapType;
use Symfony\Component\AssetMapper\ImportMap\RemotePackageStorage;
use Symfony\Component\AssetMapper\ImportMap\Resolver\JsDelivrEsmResolver;
use Symfony\Component\AssetMapper\ImportMap\Resolver\PackageResolverInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ShippedPackagesTest extends TestCase
{
    private const string CONTENT = 'export default 1;';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/quire-shipped-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testWhatQuireShipsIsntDownloaded(): void
    {
        $this->ship('quire/admin', ['@acme/menu' => $this->entry('@acme/menu.js', dependencies: ['crelt'])]);

        self::assertSame(
            ['menu' => ['content' => self::CONTENT, 'dependencies' => ['crelt'], 'extraFiles' => []]],
            $this->resolver(new MockHttpClient(static fn (): never => self::fail('Nothing is downloaded.')))->downloadPackages(['menu' => $this->wanted('@acme/menu')]),
        );
    }

    #[DataProvider('others')]
    public function testAnythingElseIsDownloaded(string $specifier, string $version, ImportMapType $type, bool $esm = true): void
    {
        $this->ship('quire/admin', ['@acme/menu' => $this->entry('@acme/menu.js')]);
        $urls = [];
        $client = new MockHttpClient(static function (string $method, string $url) use (&$urls): MockResponse {
            $urls[] = $url;

            return new MockResponse('downloaded');
        });

        $got = $this->resolver($client)->downloadPackages(['shipped' => $this->wanted('@acme/menu'), 'other' => $this->wanted($specifier, $version, $type, $esm)]);

        self::assertSame(self::CONTENT, $got['shipped']['content'] ?? null);
        self::assertSame('downloaded', $got['other']['content'] ?? null);
        self::assertCount(1, $urls);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: ImportMapType, 3?: bool}>
     */
    public static function others(): iterable
    {
        yield 'another package' => ['@acme/menus', '1.0.0', ImportMapType::JS];
        yield 'another version, e.g. the site\'s own' => ['@acme/menu', '1.0.1', ImportMapType::JS];
        yield 'another file of it' => ['@acme/menu/dist/menu.js', '1.0.0', ImportMapType::JS];
        yield 'another type' => ['@acme/menu', '1.0.0', ImportMapType::CSS];
        yield 'another build of it' => ['@acme/menu', '1.0.0', ImportMapType::JS, false];
    }

    #[DataProvider('otherVendors')]
    public function testOnlyQuiresOwnPackagesMayShip(string $package): void
    {
        $this->ship($package, ['@acme/menu' => $this->entry('@acme/menu.js')]);

        self::assertSame('downloaded', $this->resolver(new MockHttpClient(new MockResponse('downloaded')))->downloadPackages(['menu' => $this->wanted('@acme/menu')])['menu']['content'] ?? null);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function otherVendors(): iterable
    {
        yield ['acme/reviews'];
        yield ['quirex/admin'];
        yield ['acme-quire/admin'];
    }

    /**
     * @param array<string, mixed> $entry
     */
    #[DataProvider('brokenFiles')]
    public function testABrokenFileFailsBeforeAnythingIsDownloaded(array $entry, string $message): void
    {
        $this->ship('quire/admin', ['crelt' => $this->entry('crelt.js'), '@acme/menu' => [...$this->entry('@acme/menu.js'), ...$entry]]);
        new Filesystem()->dumpFile($this->directory.'/outside.js', self::CONTENT);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains($message);

        $this->resolver(new MockHttpClient(static fn (): never => self::fail('Nothing is downloaded.')))->downloadPackages(['other' => $this->wanted('other'), 'crelt' => $this->wanted('crelt'), 'menu' => $this->wanted('@acme/menu')]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function brokenFiles(): iterable
    {
        yield 'changed' => [['sha256' => hash('sha256', 'what it was')], '"@acme/menu" that Quire ships was changed'];
        yield 'missing' => [['file' => 'gone.js'], '"@acme/menu" that Quire ships is missing'];
        yield 'outside its folder' => [['file' => '../../outside.js'], 'names a file outside its folder, "../../outside.js"'];
        yield 'outside, further in' => [['file' => '@acme/../../../outside.js'], 'names a file outside its folder'];
        yield 'an absolute path' => [['file' => '/etc/hostname'], 'names a file outside its folder'];
        yield 'without a checksum' => [['sha256' => null], 'has an incomplete entry, "@acme/menu"'];
    }

    public function testALockThatIsntJsonFails(): void
    {
        $this->ship('quire/admin', []);
        new Filesystem()->dumpFile($this->directory.'/vendor/quire/admin/importmap/lock.json', '{');

        $this->expectExceptionMessageIsOrContains('"importmap/lock.json" of quire/admin isn\'t valid JSON');
        $this->resolver(new MockHttpClient())->downloadPackages(['menu' => $this->wanted('@acme/menu')]);
    }

    public function testADownloadIsTriedAgainWhenItsHostFails(): void
    {
        $this->ship('quire/admin', []);
        $client = new MockHttpClient([new MockResponse('', ['http_code' => 503]), new MockResponse('', ['error' => 'Could not resolve host']), new MockResponse('downloaded')]);

        self::assertSame('downloaded', $this->resolver($client)->downloadPackages(['menu' => $this->wanted('@acme/menu')])['menu']['content'] ?? null);
        self::assertSame(3, $client->getRequestsCount());
    }

    public function testADownloadIsTriedThreeTimesInAll(): void
    {
        $this->ship('quire/admin', []);
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 503]));

        try {
            $this->resolver($client)->downloadPackages(['menu' => $this->wanted('@acme/menu')]);
            self::fail('It didn\'t fail.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Error 503', $e->getMessage());
        }

        self::assertSame(3, $client->getRequestsCount());
    }

    public function testAPackageThatDoesntExistIsntTriedAgain(): void
    {
        $this->ship('quire/admin', []);
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 404]));

        try {
            $this->resolver($client)->downloadPackages(['menu' => $this->wanted('@acme/menu')]);
            self::fail('It didn\'t fail.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Error 404', $e->getMessage());
        }

        self::assertSame(1, $client->getRequestsCount());
    }

    /**
     * AssetMapper's resolver as {@see AssetsPass} wires it.
     */
    private function resolver(MockHttpClient $client): PackageResolverInterface
    {
        $container = new ContainerBuilder();
        $container->setParameter(Assets::PARAMETER, []);
        $container->setParameter(Assets::PACKAGES_PARAMETER, []);
        $container->setParameter(Themes::CHAIN_PARAMETER, []);
        $container->register('client', MockHttpClient::class)->setSynthetic(true);
        $container->register(InstalledExtensions::class)->setArguments([$this->directory.'/vendor/composer/installed.json']);
        $container->register(AssetsPass::CONFIG_READER, ImportMapConfigReader::class)->setArguments([$this->directory.'/importmap.php', new RemotePackageStorage($this->directory)]);
        $container->register('asset_mapper.importmap.resolver', JsDelivrEsmResolver::class)->setArguments([new Reference('client')]);
        $container->setAlias('resolver', 'asset_mapper.importmap.resolver')->setPublic(true);
        $container->addCompilerPass(new AssetsPass());
        $container->compile(true);
        $container->set('client', $client);

        $resolver = $this->service($container, 'resolver');
        self::assertInstanceOf(ShippedPackages::class, $resolver);

        return $resolver;
    }

    private function service(ContainerBuilder $container, string $id): object
    {
        return $container->get($id);
    }

    private function wanted(string $specifier, string $version = '1.0.0', ImportMapType $type = ImportMapType::JS, bool $esm = true): ImportMapEntry
    {
        return ImportMapEntry::createRemote($specifier, $type, '', $version, $specifier, false, $esm);
    }

    /**
     * @param list<string> $dependencies
     *
     * @return array<string, mixed>
     */
    private function entry(string $file, array $dependencies = []): array
    {
        return ['version' => '1.0.0', 'type' => 'js', 'file' => $file, 'sha256' => hash('sha256', self::CONTENT), 'dependencies' => $dependencies];
    }

    /**
     * Installs a package that ships these, each with the same content.
     *
     * @param array<string, array<string, mixed>> $lock
     */
    private function ship(string $package, array $lock): void
    {
        $filesystem = new Filesystem();
        $path = $this->directory.'/vendor/'.$package;
        $filesystem->dumpFile($this->directory.'/vendor/composer/installed.json', json_encode(['packages' => [['name' => $package, 'version' => '1.0.0', 'type' => 'quire-extension', 'install-path' => '../'.$package, 'extra' => ['quire' => ['title' => 'Test']]]]], \JSON_THROW_ON_ERROR));
        $filesystem->dumpFile($path.'/extend.php', '<?php return [];');
        $filesystem->dumpFile($path.'/importmap/lock.json', json_encode($lock, \JSON_THROW_ON_ERROR));

        foreach (['crelt.js', '@acme/menu.js'] as $file) {
            $filesystem->dumpFile($path.'/importmap/'.$file, self::CONTENT);
        }
    }
}
