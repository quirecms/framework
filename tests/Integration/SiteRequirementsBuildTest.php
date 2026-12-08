<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\SiteKernel;
use PHPUnit\Framework\TestCase;
use Quire\Extension\SiteRequirements;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A site's "extra.quire.requires": the build includes them, and fails, naming them, when it can't.
 */
final class SiteRequirementsBuildTest extends TestCase
{
    private const string USES_A_FILE_FIELD = <<<'PHP'
        <?php

        use Quire\Extend;

        return [
            new Extend\ContentType('report')
                ->label('Report', 'Reports')
                ->field('pdf', 'quire-media.file', options: ['accept' => ['pdf']]),
        ];
        PHP;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/quire-site-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->dir);
    }

    public function testASiteCanUseWhatItRequires(): void
    {
        $this->site(['quire-media'], self::USES_A_FILE_FIELD);
        $kernel = new SiteKernel($this->dir, ['quire-admin', 'quire-media']);
        $kernel->boot();

        self::assertSame(['quire-admin', 'quire-media'], $kernel->getContainer()->getParameter(SiteRequirements::PARAMETER));
        $kernel->shutdown();
    }

    public function testPinnedTheListMustIncludeThem(): void
    {
        $this->site(['quire-media', 'quire-seo'], '<?php return [];');

        // quire-media needs quire-admin, so the site does too.
        $this->expectExceptionMessageIsOrContains('The site requires "quire-admin", "quire-media", "quire-seo" ("extra.quire.requires" in its composer.json), but the pinned extensions ("quire.extensions.enabled" in config/packages/quire.yaml) don\'t include them.');
        new SiteKernel($this->dir, [])->boot();
    }

    public function testARequirementThatIsntInstalledStopsTheBuild(): void
    {
        $this->site(['acme-nowhere'], '<?php return [];');

        $this->expectExceptionMessageIsOrContains('The site requires "acme-nowhere" ("extra.quire.requires" in its composer.json, or an extension it lists requires it), but it isn\'t installed.');
        new SiteKernel($this->dir, ['acme-nowhere'])->boot();
    }

    public function testAnUnknownTypeNamesTheExtensionThatProvidesIt(): void
    {
        $this->site([], self::USES_A_FILE_FIELD);

        $this->expectExceptionMessageIsOrContains('Unknown type "quire-media.file": the extension "quire-media" provides it, and it isn\'t running. Add "quire-media" to the site\'s requirements ("extra.quire.requires" in the site\'s composer.json)');
        new SiteKernel($this->dir, [])->boot();
    }

    /**
     * @param list<string> $requires
     */
    private function site(array $requires, string $extend): void
    {
        file_put_contents($this->dir.'/composer.json', json_encode(['name' => 'acme/site', 'extra' => ['quire' => ['requires' => $requires]]], \JSON_THROW_ON_ERROR));
        file_put_contents($this->dir.'/extend.php', $extend);
    }
}
