<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Quire\Content\Internal\AtomFeed;
use Quire\Content\Permalink\Permalinks;
use Quire\Media\FileField;
use Quire\Storage\ObjectStore;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;
use Quire\User\Role;

/**
 * What a listing's Atom feed leaves out for whom: items a visibility rule hides, and withheld files.
 */
final class AtomFeedVisibilityTest extends ExtensionTestCase
{
    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-media', 'quire-fixture-pages', 'quire-fixture-media'];

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    /**
     * A listing everyone may read, with an item a visibility rule hides from guests: a member's feed has
     * it, privately, and the anonymous request after it doesn't, so no shared cache can pass it on.
     */
    public function testAnItemHiddenFromGuestsStaysOutOfTheirFeedAfterAMemberRead(): void
    {
        $this->content('notice', 'Open day')->fields(['audience' => 'everyone'])->published()->create();
        $this->content('notice', 'Members meeting')->fields(['audience' => 'members'])->published()->create();
        $url = $this->service(Permalinks::class)->listingPath('notice').'/feed.atom';

        $this->signIn($this->createUser('Mia', [Role::MEMBER]));
        self::assertSame(['Members meeting', 'Open day'], $this->sorted($this->texts($this->feed($url), '//a:entry/a:title')));
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('private'));
        self::assertFalse($this->client->getResponse()->headers->hasCacheControlDirective('public'));
        $memberEtag = (string) $this->client->getResponse()->getEtag();

        // A feed reader: no session, no cookie.
        $this->signOut();
        $this->client->getCookieJar()->clear();
        self::assertSame(['Open day'], $this->texts($this->feed($url), '//a:entry/a:title'));
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('public'));
        self::assertNotSame($memberEtag, $this->client->getResponse()->getEtag(), 'The member\'s version never validates for a guest.');
        $this->client->request('GET', $url, server: ['HTTP_IF_NONE_MATCH' => $memberEtag]);
        self::assertResponseIsSuccessful('Not 304: the guest gets their own feed.');
        self::assertStringNotContainsString('Members meeting', (string) $this->client->getResponse()->getContent());
    }

    /**
     * A withheld file reaches visitors only the way an extension delivers it: never through a feed,
     * not even as a link in the full text.
     */
    public function testAWithheldFileNeverAppearsInAFeed(): void
    {
        $this->setSetting(AtomFeed::FULL_TEXT_SETTING, true);
        $object = $this->service(ObjectStore::class)->store(FileField::PRIVATE_DISK, '%PDF-1.4 withheld');
        $item = $this->content('publication', 'Gated report')
            ->body('Read the *report*.')
            ->fields(['pdf' => ['id' => $object->id, 'name' => 'report.pdf', 'type' => 'application/pdf', 'size' => $object->size], 'gated' => true])
            ->published()
            ->create();

        $this->feed($this->service(Permalinks::class)->listingPath('publication').'/feed.atom');
        $xml = (string) $this->client->getResponse()->getContent();

        self::assertStringContainsString('Gated report', $xml);
        self::assertStringContainsString('&lt;em&gt;report&lt;/em&gt;', $xml, 'The full text is there.');
        self::assertStringNotContainsString('report.pdf', $xml);
        self::assertStringNotContainsString($object->id, $xml);
        self::assertStringNotContainsString('/_quire/files/'.$item->id, $xml);
    }

    private function feed(string $url): \DOMXPath
    {
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful($url);
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML((string) $this->client->getResponse()->getContent(), \LIBXML_NONET), 'Well-formed XML.');
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('a', 'http://www.w3.org/2005/Atom');

        return $xpath;
    }

    /**
     * @param list<string> $texts
     *
     * @return list<string>
     */
    private function sorted(array $texts): array
    {
        sort($texts);

        return $texts;
    }

    /**
     * @return list<string>
     */
    private function texts(\DOMXPath $xpath, string $query): array
    {
        $texts = [];
        $nodes = $xpath->query($query);
        self::assertNotFalse($nodes, $query);

        foreach ($nodes as $node) {
            $texts[] = $node instanceof \DOMNode ? $node->textContent : (string) $node->nodeValue;
        }

        return $texts;
    }
}
