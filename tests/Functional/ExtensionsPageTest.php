<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Doctrine\DBAL\Connection;
use Quire\Admin\Preferences\AdminPreferences;
use Quire\User\CreateUser;
use Quire\User\Preference\UserPreferences;
use Quire\User\UserWriter;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * What the extensions page says each enabled extension adds, for the fixture extensions.
 */
final class ExtensionsPageTest extends WebTestCase
{
    public function testItCountsGroupsAnExtensionShowsOnlyForSomeKindsOfAnotherOwnersType(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $connection = self::getContainer()->get(Connection::class);
        $connection->beginTransaction();

        try {
            $user = self::getContainer()->get(UserWriter::class)->create(new CreateUser('Admin', 'admin@example.com', password: 'correct-horse-42', roles: ['admin']));
            self::getContainer()->get(UserPreferences::class)->set($user, AdminPreferences::HOOD, true);
            $client->request('GET', '/login');
            $client->submitForm('Sign in', ['_username' => 'admin', '_password' => 'correct-horse-42']);

            $crawler = $client->request('GET', '/admin/extensions');
            self::assertResponseIsSuccessful();
            $hello = $crawler->filter('.extension-card')->reduce(static fn (Crawler $card): bool => str_contains($card->text(), 'quire-fixture-hello'));

            // Its group "Cheerful" decides which fields of core's posts are required: shown, though it adds no type of its own for it
            self::assertStringContainsString('1 group of fields shown by kind', $hello->filter('.extension-card__adds')->text());
        } finally {
            $connection->rollBack();
        }
    }
}
