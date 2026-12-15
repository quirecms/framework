<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Doctrine\DBAL\Connection;
use Quire\Content\Command\CreateContent;
use Quire\Content\ContentWriter;
use Quire\Content\Status;
use Quire\Permission\Permissions;
use Quire\User\CreateUser;
use Quire\User\UserWriter;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The search the admin's pickers ask, as a relation's or the homepage's: what it lists is what the reader may
 * see in the admin, never more, and only what's published when it's asked for that.
 */
final class ContentSearchTest extends WebTestCase
{
    private KernelBrowser $client;
    private Connection $connection;
    private string $editor;
    private string $kim;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        $users = self::getContainer()->get(UserWriter::class);
        $this->editor = $users->create(new CreateUser('Editor', 'editor@example.com', password: 'correct-horse-42', roles: ['editor']))->id;
        $this->kim = $users->create(new CreateUser('Kim Ono', 'kim@example.com', password: 'correct-horse-42', roles: ['editor']))->id;

        $writer = self::getContainer()->get(ContentWriter::class);
        $venues = $writer->create(new CreateContent('page', 'Venues', authorId: $this->kim));
        $writer->transition($venues->id, $venues->version, Status::PUBLISH);
        $writer->create(new CreateContent('page', 'Venue changes', authorId: $this->kim));
        $writer->create(new CreateContent('page', 'Venue map', authorId: $this->editor));
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    public function testAnEditorFindsEveryItemOfATypeTheyMayEdit(): void
    {
        self::assertSame(['Venue changes (Page, Draft)', 'Venue map (Page, Draft)', 'Venues (Page)'], $this->found('types=page&q=venue'));
    }

    public function testPublishedOnlyListsNoDraftEvenToWhoMayEditThem(): void
    {
        self::assertSame(['Venues (Page)'], $this->found('types=page&q=venue&published=1'));
    }

    public function testWhoMayEditOnlyTheirOwnItemsNeverFindsAnothersDraft(): void
    {
        self::getContainer()->get(Permissions::class)->revoke('editor', ['content.page.edit_any']);

        self::assertSame(['Venue map (Page, Draft)'], $this->found('types=page&q=venue'));
    }

    public function testWhoMayEditNoneFindsOnlyWhatVisitorsSee(): void
    {
        self::getContainer()->get(Permissions::class)->revoke('editor', ['content.page.edit_any', 'content.page.edit_own', 'content.page.view_drafts']);

        self::assertSame(['Venues (Page)'], $this->found('types=page&q=venue'));
    }

    public function testSomeoneWithoutTheAdminFindsNothing(): void
    {
        self::getContainer()->get(UserWriter::class)->create(new CreateUser('Member', 'member@example.com', password: 'correct-horse-42', roles: ['member']));
        $this->signIn('member');

        $this->client->request('GET', '/admin/content-search?types=page&q=venue');

        self::assertNotSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString('Venue', (string) $this->client->getResponse()->getContent());
    }

    /**
     * @return list<string> The labels found, sorted
     */
    private function found(string $query): array
    {
        $this->signIn('editor');
        $this->client->request('GET', '/admin/content-search?'.$query);
        self::assertResponseIsSuccessful();
        $labels = array_column((array) json_decode((string) $this->client->getResponse()->getContent(), true), 'label');
        sort($labels);

        return array_values(array_filter($labels, is_string(...)));
    }

    private function signIn(string $username): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['_username' => $username, '_password' => 'correct-horse-42']);
    }
}
