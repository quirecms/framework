<?php

declare(strict_types=1);

namespace Quire\Search\Tests;

use PHPUnit\Framework\TestCase;
use Quire\Extend\ExtenderContext;
use Quire\Extend\ExtenderException;
use Quire\Search\Extend\Search;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Declaring search groups: what's kept, and what's refused.
 */
final class SearchExtenderTest extends TestCase
{
    private ContainerBuilder $container;

    #[\Override]
    protected function setUp(): void
    {
        $this->container = new ContainerBuilder();
    }

    public function testGroupsAreKeptInOrderWithTheirOwner(): void
    {
        $this->apply(new Search()->group('docs', 'Docs', types: ['doc'], where: ['fields.latest' => true])->group('research', 'Research', types: ['paper', 'case_study']));

        self::assertSame([
            ['id' => 'docs', 'label' => 'Docs', 'types' => ['doc'], 'where' => ['fields.latest' => true], 'owner' => 'acme'],
            ['id' => 'research', 'label' => 'Research', 'types' => ['paper', 'case_study'], 'where' => [], 'owner' => 'acme'],
        ], $this->container->getParameter(Search::PARAMETER));
    }

    public function testGroupsThatCantWorkAreRefused(): void
    {
        $cases = [
            'isn\'t "all"' => new Search()->group('all', 'All', types: ['post']),
            'starts with a lowercase letter' => new Search()->group('Docs', 'Docs', types: ['post']),
            'needs a label' => new Search()->group('docs', ' ', types: ['post']),
            'names one or more content types' => new Search()->group('docs', 'Docs', types: []),
            'filters by "fields.<name>" or "locale"' => new Search()->group('docs', 'Docs', types: ['post'], where: ['title' => 'x']),
            'compares fields with a string' => new Search()->group('docs', 'Docs', types: ['post'], where: ['fields.tags' => ['a']]),
            'at most 8' => array_reduce(range(1, 9), static fn (Search $search, int $n): Search => $search->group('g'.$n, 'G', types: ['post']), new Search()),
        ];

        foreach ($cases as $message => $search) {
            $this->container = new ContainerBuilder();

            try {
                $this->apply($search);
                self::fail('Refused: '.$message);
            } catch (ExtenderException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }

        $this->container = new ContainerBuilder();
        $this->apply(new Search()->group('docs', 'Docs', types: ['doc']));

        try {
            $this->apply(new Search()->group('docs', 'Other docs', types: ['doc']));
            self::fail('A second "docs" is refused.');
        } catch (ExtenderException $e) {
            self::assertStringContainsString('already declared by "acme"', $e->getMessage());
        }
    }

    private function apply(Search $search): void
    {
        $search->extend(new ExtenderContext('acme', __DIR__, $this->container, ['acme']));
    }
}
