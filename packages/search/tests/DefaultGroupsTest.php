<?php

declare(strict_types=1);

namespace Quire\Search\Tests;

use Quire\Content\Type\ContentTypeRegistry;
use Quire\Search\Extend\Search;
use Quire\Search\Internal\SearchGroups;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A site that declares no groups gets one per searchable content type; declared groups keep only
 * searchable types, and the report names the rest.
 */
final class DefaultGroupsTest extends ExtensionTestCase
{
    #[\Override]
    protected static array $extensions = ['quire-search'];

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    public function testEachSearchableTypeIsAGroup(): void
    {
        $this->content('post', 'Plum post')->body('plum')->published(new \DateTimeImmutable('2020-01-01'))->create();
        $this->content('page', 'Plum page')->body('plum')->published(new \DateTimeImmutable('2020-01-01'))->create();

        $page = $this->client->request('GET', '/search', ['q' => 'plum']);

        self::assertSame(['All (2)', 'Posts (1)', 'Pages (1)'], $page->filter('nav.quire-search__filters a')->each(static fn (Crawler $link): string => $link->text()));
        self::assertSame('/search?type=post', $this->service(\Twig\Environment::class)->createTemplate("{{ quire_search_url('post') }}")->render());
    }

    public function testDeclaredGroupsKeepOnlySearchableTypes(): void
    {
        $groups = new SearchGroups($this->service(ContentTypeRegistry::class), new ContainerBag(new Container(new ParameterBag([Search::PARAMETER => [
            ['id' => 'mixed', 'label' => 'Mixed', 'types' => ['post', 'missing'], 'where' => [], 'owner' => 'site'],
            ['id' => 'gone', 'label' => 'Gone', 'types' => ['missing'], 'where' => [], 'owner' => 'site'],
        ]]))));

        self::assertSame(['mixed'], array_keys($groups->all()));
        self::assertSame(['post'], $groups->all()['mixed']['types']);
        self::assertSame([
            'The search group "mixed" names the content type "missing", which the site doesn\'t have.',
            'The search group "gone" names the content type "missing", which the site doesn\'t have.',
        ], $groups->problems());
    }
}
