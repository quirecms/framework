<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Quire\Admin\Audit\AuditEntries;
use Quire\Audit\AuditEntry;
use Quire\Audit\AuditLog;
use Quire\Permission\Internal\PersonalRoles;
use Quire\Permission\Permissions;
use Quire\Permission\SiteRoles;
use Quire\PersonalData\Internal\PersonalDataRequests;
use Quire\Testing\AdminTestCase;
use Quire\User\AccountSettings;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The activity says permissions, roles, fields, statuses and values by name: their IDs, and JSON, are developer
 * details.
 */
final class PlainNamesTest extends AdminTestCase
{
    private const string GONE = '01981c7a-0000-7000-8000-0000000000ff';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->connection()->executeStatement('DELETE FROM quire.audit_entry');
    }

    /**
     * @param array<string, mixed>  $details
     * @param array<string, string> $said    By the detail's name; those not named are developer details
     */
    #[DataProvider('details')]
    public function testADetailIsSaidByName(string $action, string $subjectType, string $subject, array $details, array $said): void
    {
        $this->signIn('admin');
        $presented = $this->service(AuditEntries::class)->present([$this->record($action, $subjectType, $subject, $details)], 'UTC')[0]['details'];
        $shown = array_filter($presented, static fn (array $detail): bool => !$detail['technical']);

        self::assertSame($said, array_column($shown, 'value', 'name'));
    }

    /**
     * @return iterable<string, array{string, string, string, array<string, mixed>, array<string, string>}>
     */
    public static function details(): iterable
    {
        yield 'permissions' => ['role.abilities_changed', 'role', 'editor', ['granted' => ['content.post.view'], 'revoked' => ['content.page.publish', 'acme.gone', 'acme.gone_too']], ['granted' => 'View (Posts)', 'revoked' => 'Publish (Pages), 2 permissions this site no longer has']];
        yield 'a protected one' => ['role.strict_granted', 'role', 'editor', ['ability' => 'quire.personal_data.manage', 'reaches' => 2, 'mapped' => true], ['mapped' => 'Yes', 'reaches' => '2']];
        yield 'roles' => ['user.roles_changed', 'user', self::GONE, ['added' => ['editor', 'gone'], 'removed' => ['admin']], ['added' => 'Editor, 1 role this site no longer has', 'removed' => 'Admin']];
        yield 'a person’s profile' => ['user.updated', 'user', self::GONE, ['changed' => ['display_name', 'email', 'attributes']], ['changed' => 'Name, Email, Other details']];
        yield 'an item’s fields' => ['content.updated', 'content', self::GONE, ['type' => 'post', 'changed' => ['title', 'body', 'fields.gone']], ['changed' => 'Title, Text, 1 field this site no longer has']];
        yield 'an item’s address' => ['content.updated', 'content', self::GONE, ['type' => 'post', 'changed' => ['slug', 'has_page'], 'from' => ['slug' => 'old', 'has_page' => true], 'to' => ['slug' => 'new', 'has_page' => false]], ['changed' => 'Address, Has its own page', 'from' => 'old, Yes', 'to' => 'new, No']];
        yield 'a status' => ['content.transitioned', 'content', self::GONE, ['type' => 'post', 'from' => 'draft', 'to' => 'published'], ['from' => 'Draft', 'to' => 'Published']];
        yield 'a setting that’s on or off' => ['setting.changed', 'setting', AccountSettings::REGISTRATION, ['from' => false, 'to' => true], ['from' => 'off', 'to' => 'on']];
        yield 'an empty one' => ['setting.changed', 'setting', 'site.title', ['from' => '', 'to' => 'News'], ['from' => 'not set', 'to' => 'News']];
        yield 'a choice that’s gone' => ['setting.changed', 'setting', 'site.homepage', ['from' => 'edition', 'to' => 'gone'], []];
        yield 'a setting that’s gone' => ['setting.changed', 'setting', 'acme.gone', ['from' => 'a', 'to' => 'b'], []];
        yield 'a page that a setting names' => ['setting.changed', 'setting', 'site.homepage_page', ['from' => null, 'to' => self::GONE], []];
        yield 'a menu' => ['navigation.published', 'menu', 'main', ['from' => null, 'to' => ['v' => 1, 'items' => [['id' => self::GONE]]]], []];
        yield 'a theme' => ['theme.changed', 'theme', 'acme-gone', ['from' => null, 'to' => 'acme-gone'], []];
        yield 'an item it was copied from, gone' => ['content.duplicated', 'content', self::GONE, ['type' => 'post', 'from' => self::GONE], []];
        yield 'HTML and braces in a value' => ['setting.changed', 'setting', 'site.title', ['from' => '{a}', 'to' => '<b>x</b>'], ['from' => '{a}', 'to' => '<b>x</b>']];
    }

    /**
     * @param array<string, mixed> $details
     */
    #[DataProvider('sentences')]
    public function testASentenceNamesNothingByItsId(string $said, string $action, string $subjectType, string $subject, array $details): void
    {
        $this->signIn('admin');
        self::assertSame($said, $this->service(AuditEntries::class)->summary($this->record($action, $subjectType, $subject, $details)));
    }

    /**
     * @return iterable<string, array{string, string, string, string, array<string, mixed>}>
     */
    public static function sentences(): iterable
    {
        yield 'a protected permission' => ['Gave Editor a protected permission: Personal data', 'role.strict_granted', 'role', 'editor', ['ability' => 'quire.personal_data.manage']];
        yield 'one that’s gone' => ['Gave Editor a protected permission this site no longer has', 'role.strict_granted', 'role', 'editor', ['ability' => 'acme.gone']];
        yield 'taken, and gone' => ['Took a protected permission this site no longer has from Editor', 'role.strict_revoked', 'role', 'editor', ['ability' => 'acme.gone']];
        yield 'a setting that’s gone' => ['Changed a setting this site no longer has', 'setting.changed', 'setting', 'acme.gone', []];
        yield 'an extension that’s gone' => ['Switched off an extension this site no longer has', 'extension.disabled', 'extension', 'acme-gone', []];
        yield 'an extension' => ['Switched on Admin', 'extension.enabled', 'extension', 'quire-admin', []];
        yield 'a menu the theme doesn’t draw' => ['Published a menu', 'navigation.published', 'menu', 'acme-gone', []];
    }

    public function testAPermissionOfOnePersonsOwn(): void
    {
        $this->signIn('admin');
        $kim = $this->createUser('Kim Ono', ['editor']);
        $roles = $this->service(PersonalRoles::class);
        $entries = $this->service(AuditEntries::class);
        $log = $this->service(AuditLog::class);

        $roles->give($kim, PersonalDataRequests::ABILITY);
        $given = array_values(array_filter($log->recordedNow(), static fn (AuditEntry $entry): bool => str_contains($entry->action, 'strict')));
        // The role is gone with the last person who has it
        $roles->takeBack($kim, PersonalDataRequests::ABILITY);
        $taken = array_values(array_filter(\array_slice($log->recordedNow(), \count($given)), static fn (AuditEntry $entry): bool => str_contains($entry->action, 'strict') && !\in_array($entry, $given, true)));

        self::assertEqualsCanonicalizing(['Set up “Personal data” to be given person by person', 'Gave Kim Ono “Personal data”'], array_map($entries->summary(...), $given));
        self::assertEqualsCanonicalizing(['Took “Personal data” from whoever still had it personally', 'Took “Personal data” from Kim Ono'], array_map($entries->summary(...), $taken));

        $setUp = array_first(array_filter($given, static fn (AuditEntry $entry): bool => 'role.strict_granted' === $entry->action));
        self::assertNotNull($setUp);
        self::assertSame(0, $setUp->details['reaches']);
        self::assertNotContains('reaches', array_column($entries->present([$setUp], 'UTC')[0]['details'], 'name'), 'Nobody has it yet: who gets it is the next entry.');

        foreach ($entries->present([...$given, ...$taken], 'UTC') as $shown) {
            self::assertSame([], array_values(array_diff(array_column(array_filter($shown['details'], static fn (array $detail): bool => !$detail['technical']), 'name'), ['reaches'])), 'Named once, in the sentence.');
        }
    }

    public function testARoleWithMoreThanOnePermissionKeepsItsSentence(): void
    {
        $this->signIn('admin');
        $entry = $this->record('user.strict_roles_changed', 'user', self::GONE, ['added' => ['admin'], 'removed' => [], 'abilities' => [PersonalDataRequests::ABILITY]]);

        self::assertSame('Changed the roles with protected permissions of Kim', $this->service(AuditEntries::class)->summary($entry));
    }

    public function testSearchingFindsAnActionByItsOtherSentences(): void
    {
        $this->signIn('admin');
        $this->record('role.strict_granted', 'role', 'editor', ['ability' => 'acme.gone']);

        $crawler = $this->client->request('GET', '/admin/audit?who=everything&q=no+longer+has');
        self::assertStringContainsString('Gave Editor a protected permission this site no longer has', $crawler->filter('.activity-card')->text());
    }

    public function testWhatWasRecordedShowsAlsoWhenTheOldValueWasEmpty(): void
    {
        $this->showDeveloperDetails($this->signIn('admin'));
        $this->record('setting.changed', 'setting', AccountSettings::REGISTRATION, ['from' => '', 'to' => true]);
        $this->connection()->executeStatement('UPDATE quire.audit_entry SET correlation_id = gen_random_uuid()');

        $crawler = $this->client->request('GET', '/admin/audit?who=everything&area=setting.');
        self::assertStringContainsString('→ true', $crawler->filter('.activity-card__change')->text());
    }

    public function testARolesOwnNameIsShownAsText(): void
    {
        $this->signIn('admin');
        $this->service(SiteRoles::class)->create('helpers', '<b>{count} helpers</b>');
        $this->record('user.roles_changed', 'user', self::GONE, ['added' => ['helpers'], 'removed' => []]);
        $this->connection()->executeStatement('UPDATE quire.audit_entry SET correlation_id = gen_random_uuid()');

        $card = $this->client->request('GET', '/admin/audit?area=user.')->filter('.activity-card__details')->first();
        self::assertSame('<b>{count} helpers</b>', $card->filter('dd')->text());
    }

    public function testACopyNamesItsOriginalOnlyToWhoMayOpenIt(): void
    {
        $original = $this->content('post', 'Not for everyone')->create();
        $this->service(Permissions::class)->grant('member', ['quire.admin.access', AuditLog::ABILITY]);

        foreach (['admin' => ['Not for everyone'], 'member' => []] as $role => $titles) {
            $this->signIn($role);
            $this->connection()->executeStatement('DELETE FROM quire.audit_entry');
            $this->record('content.duplicated', 'content', self::GONE, ['type' => 'post', 'from' => $original->id]);
            $crawler = $this->client->request('GET', '/admin/audit?who=everything&area=content.');
            self::assertResponseIsSuccessful();
            self::assertSame($titles, $crawler->filter('.activity-card__details dd')->each(static fn (Crawler $detail): string => $detail->text()), $role);
            self::assertStringNotContainsString($original->id, $crawler->filter('main')->text(), $role);
        }
    }

    public function testDeveloperDetailsShowWhatWasRecordedToo(): void
    {
        $this->showDeveloperDetails($this->signIn('admin'));
        $this->record('role.abilities_changed', 'role', 'editor', ['granted' => ['content.post.view'], 'revoked' => []]);
        $this->record('content.transitioned', 'content', self::GONE, ['type' => 'post', 'transition' => 'publish', 'from' => 'draft', 'to' => 'published']);
        $this->connection()->executeStatement('UPDATE quire.audit_entry SET correlation_id = gen_random_uuid()');

        $crawler = $this->client->request('GET', '/admin/audit?who=everything');
        self::assertSame('View (Posts) content.post.view', $crawler->filter('.activity-card__details dd')->text());
        self::assertStringEndsWith('Published draft → published', $crawler->filter('.activity-card__change')->text());
    }

    #[DataProvider('languages')]
    public function testNoPageShowsAnIdOrJson(string $language): void
    {
        $this->signIn('admin');

        foreach ([...iterator_to_array(self::details(), false), ...array_map(static fn (array $sentence): array => \array_slice($sentence, 1), iterator_to_array(self::sentences(), false))] as [$action, $subjectType, $subject, $details]) {
            $this->record($action, $subjectType, $subject, $details);
        }

        $this->connection()->executeStatement('UPDATE quire.audit_entry SET correlation_id = gen_random_uuid()');
        $this->client->submit($this->client->request('GET', '/admin/preferences')->filter('form.prefs')->form(['language' => $language]));

        foreach (['/admin/audit?who=everything' => '.activity', '/admin' => '.home__aside'] as $page => $part) {
            $text = $this->client->request('GET', $page)->filter($part)->text();
            self::assertResponseIsSuccessful();
            self::assertDoesNotMatchRegularExpression('/[0-9a-f]{8}-[0-9a-f]{4}-|\{"|\["|\b(?:quire|content|acme)[.-][a-z]|\bfields\.|display_name|has_page|homepage_page/', $text, $page);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function languages(): iterable
    {
        foreach (['en', 'de', 'mk'] as $language) {
            yield $language => [$language];
        }
    }

    /**
     * Recorded with its ID as its label, as when nothing else was known.
     *
     * @param array<string, mixed> $details
     */
    private function record(string $action, string $subjectType, string $subject, array $details): AuditEntry
    {
        return $this->service(AuditLog::class)->record($action, $subjectType, $subject, \in_array($subjectType, ['content', 'user'], true) ? 'Kim' : $subject, $details) ?? self::fail('Not recorded.');
    }
}
