<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Quire\Content\Content;
use Quire\Content\ManagedContent;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;

/**
 * The admin shows a managed type's items read-only: as they are, with where they come from, and never more
 * than the editor would show (fields an extension's widget shows, such as files, are left out).
 */
final class ManagedContentViewTest extends ExtensionTestCase
{
    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-fixture-managed', 'quire-fixture-hello'];

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    public function testTheAdminShowsAnItemAsItIsWithWhereItComesFrom(): void
    {
        $doc = $this->synced(fn (): Content => $this->content('synced_doc', 'Install')->body('Run the installer.')->fields(['version' => '1.0', 'html_url' => 'https://example.org/docs/install', 'shade' => '#123456'])->published()->create());
        $this->signIn('admin');

        $list = $this->client->request('GET', '/admin/content/synced_doc');
        self::assertSame('/admin/content/synced_doc/'.$doc->id, $list->filter('.content-list__title')->attr('href'), 'Its row opens it.');
        self::assertSame('From Upstream', $list->filter('th[scope=row] .q-tag')->first()->text(), 'Said in words, not by color.');

        $page = $this->client->request('GET', '/admin/content/synced_doc/'.$doc->id);
        self::assertResponseIsSuccessful();
        self::assertSame('Install', $page->filter('main h1')->text());
        self::assertStringContainsString('This item comes from Upstream and is updated from there. Change it on Upstream.', $page->filter('.content-view__source')->text());
        $link = $page->filter('.content-view__source a');
        self::assertSame(['https://example.org/docs/install', 'noopener noreferrer', 'Open on Upstream ↗'], [$link->attr('href'), $link->attr('rel'), $link->text()]);
        self::assertCount(0, $page->filter('main form, main input, main textarea, main select, main button[type=submit]'), 'Values as text: nothing to fill in or save.');
        self::assertContains('1.0', $page->filter('.content-view__value')->each(static fn ($dd): string => $dd->text()));
        self::assertSame('Run the installer.', $page->filter('.content-view__body')->text());
        self::assertStringNotContainsString('#123456', $page->text(), 'A field an extension\'s widget shows (files, which may be private or withheld) is left out: never more than the editor would show.');
        self::assertStringNotContainsString('Shade', $page->text());

        $this->client->request('POST', '/admin/content/synced_doc/'.$doc->id, ['title' => 'Mine']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('Install', $this->title($doc->id), 'Still nobody changes it here.');
    }

    public function testListsAreShownToo(): void
    {
        $doc = $this->synced(fn (): Content => $this->content('synced_doc', 'Release')->fields(['platforms' => ['linux/amd64', 'linux/arm64', 8], 'files' => [['name' => 'install.sh', 'size' => 1200]]])->create());
        $this->signIn('admin');

        $values = $this->client->request('GET', '/admin/content/synced_doc/'.$doc->id)->filter('.content-view__value')->each(static fn ($dd): string => $dd->text());
        self::assertResponseIsSuccessful();
        self::assertContains('linux/amd64, linux/arm64, 8', $values);
        self::assertContains('[ { "name": "install.sh", "size": 1200 } ]', $values);
    }

    public function testOnlyAWebAddressIsLinked(): void
    {
        $this->signIn('admin');

        foreach (['javascript:alert(1)', 'data:text/html,hi', '//example.org/x', null] as $address) {
            $doc = $this->synced(fn (): Content => $this->content('synced_doc', 'Doc '.bin2hex(random_bytes(3)))->fields(['html_url' => $address])->create());
            $page = $this->client->request('GET', '/admin/content/synced_doc/'.$doc->id);

            self::assertResponseIsSuccessful();
            self::assertCount(0, $page->filter('.content-view__source a'), \sprintf('"%s" isn\'t linked.', $address ?? 'none'));
            self::assertStringContainsString('comes from Upstream', $page->filter('.content-view__source')->text(), 'The banner stays.');
        }
    }

    /**
     * @template T
     *
     * @param \Closure(): T $writes
     *
     * @return T
     */
    private function synced(\Closure $writes): mixed
    {
        return $this->service(ManagedContent::class)->write('quire-fixture-managed', $writes);
    }

    private function title(string $id): mixed
    {
        return $this->connection()->fetchOne('SELECT title FROM quire.content WHERE id = ?', [$id]);
    }
}
