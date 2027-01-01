<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use Quire\Admin\Permission\AccessReasons;
use Quire\Extension\InstalledExtensions;
use Quire\Permission\AccessCause;
use Quire\Permission\AccessCauseKind;
use Quire\Permission\AccessExplanation;
use Quire\Permission\Internal\AccessLock;
use Quire\Permission\Permissions;
use Quire\Settings\Settings;
use Quire\Testing\AdminTestCase;
use Quire\Translation\Labels;
use Quire\User\CreateUser;
use Quire\User\UserRepository;
use Quire\User\UserWriter;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Roles in the admin: a page per role, a review before saving, roles of the site's own, and
 * checking access.
 */
final class RolesTest extends AdminTestCase
{
    public function testTheOverviewShowsEachRole(): void
    {
        $this->signIn();
        $this->user('Grace', ['editor']);
        $this->service(Permissions::class)->grant('member', ['content.post.create']);

        $crawler = $this->client->request('GET', '/admin/roles');

        $rows = $crawler->filter('tbody tr')->each(static fn (Crawler $row): string => trim((string) preg_replace('/\s+/', ' ', $row->text())));
        self::assertSame([
            'Everyone everyone 2 of 28 Quire',
            'Member 1 change from the defaults No users 1 of 28 Quire',
            'Editor 1 user 15 of 28 Quire',
            'Admin 1 user everything except protected permissions Quire',
        ], $rows);
    }

    public function testARoleIsChangedAfterAReview(): void
    {
        $this->signIn();
        $this->user('Mia', ['member']);
        $crawler = $this->client->request('GET', '/admin/roles/member');

        self::assertSelectorTextContains('main p.q-meta', '1 user');
        self::assertCount(2, $crawler->filter('.ability-grid tbody tr'), 'Posts and pages.');
        self::assertSame('everyone may', $crawler->filter('#ability-content-post-view ~ .ability__everyone')->text());

        $crawler = $this->client->submit($this->tick($crawler->selectButton('Review the changes')->form(), ['content.post.create']));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Change what “Member” may do?');
        self::assertSelectorTextContains('main', 'This applies to the 1 user with this role.');
        self::assertSame(['Create (Posts)'], $crawler->filter('.review-list__added')->each(static fn (Crawler $li): string => $li->text()));
        self::assertSelectorTextContains('.q-notice--warning', 'Some of what they may do is done in the admin, but they can\'t open it: Create (Posts).');
        self::assertSame([], $this->service(Permissions::class)->abilitiesOf('member'), 'Nothing saved yet.');

        $this->client->submit($crawler->selectButton('Save')->form());
        self::assertResponseRedirects('/admin/roles/member', 303);
        self::assertSame(['content.post.create'], $this->service(Permissions::class)->abilitiesOf('member'));

        $crawler = $this->client->followRedirect();
        self::assertSame('changed: by default it hasn\'t this', $crawler->filter('#ability-content-post-create-state')->text());

        // Back to the defaults, reviewed the same way.
        $crawler = $this->client->submit($crawler->selectButton('Back to the defaults')->form());
        self::assertSame(['Create (Posts)'], $crawler->filter('.review-list__removed')->each(static fn (Crawler $li): string => $li->text()));
        $this->client->submit($crawler->selectButton('Save')->form());
        self::assertSame([], $this->service(Permissions::class)->abilitiesOf('member'));
    }

    public function testGrantsToEveryoneAndSiteManagementAreFlagged(): void
    {
        $this->signIn();
        $crawler = $this->client->request('GET', '/admin/roles/guest');
        self::assertSelectorTextContains('main p.q-meta', 'Everyone, including visitors who aren\'t signed in.');

        $crawler = $this->client->submit($this->tick($crawler->selectButton('Review the changes')->form(), ['content.post.view', 'content.page.view', 'quire.settings.manage']));
        self::assertSelectorTextContains('main', 'This applies to everyone, including visitors who aren\'t signed in.');
        self::assertSame('for everyone', $crawler->filter('.review-list__added .q-tag--warn')->text());
    }

    public function testGivingAContentTypesViewAbilitySaysHowManyPublishedItemsBecomeVisible(): void
    {
        $this->signIn();
        $this->content('post', 'Spring draw')->published()->create();
        $this->content('post', 'Autumn draw')->published()->create();
        $this->content('post', 'Winter draw')->create();
        $crawler = $this->client->request('GET', '/admin/roles/member');
        $form = $this->tick($crawler->selectButton('Review the changes')->form(), ['content.post.view', 'content.page.view']);

        // Not without a fresh confirmation that it's them
        $this->confirmedAgo(null);
        $this->client->submit($form);
        self::assertResponseRedirects();
        self::assertStringStartsWith('/admin/confirm', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame([], $this->service(Permissions::class)->abilitiesOf('member'));

        $this->confirmedAgo(0);
        $crawler = $this->client->submit($form);
        self::assertSame(['View (Posts) 2 published items become visible', 'View (Pages) no published item yet'], $crawler->filter('.review-list__added')->each(static fn (Crawler $li): string => $li->text()), 'Drafts aren\'t counted.');
    }

    public function testSavingWhatSomeoneChangedMeanwhileIsRefused(): void
    {
        $this->signIn();
        $crawler = $this->client->request('GET', '/admin/roles/member');
        $crawler = $this->client->submit($this->tick($crawler->selectButton('Review the changes')->form(), ['content.post.create']));

        $this->service(Permissions::class)->grant('member', ['content.page.create']);
        $this->client->submit($crawler->selectButton('Save')->form());
        $this->client->followRedirect();

        self::assertSelectorTextContains('.q-notice--error', 'Someone changed this role while you reviewed it.');
        self::assertSame(['content.page.create'], $this->service(Permissions::class)->abilitiesOf('member'));
    }

    public function testARefusedPageSaysSo(): void
    {
        $this->signIn();
        $crawler = $this->client->request('GET', '/admin/roles/member');
        self::assertCount(1, $crawler->filter('#quire-unsaved'));
        self::assertCount(0, $crawler->filter('#quire-unsaved[data-refused]'));

        $crawler = $this->client->request('GET', '/admin/users/new');
        $crawler = $this->client->submit($crawler->filter('main form.settings-form')->form(['email' => 'not an address']));
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $crawler->filter('#quire-unsaved[data-refused]'), 'Scripts can\'t read the status in every browser.');
    }

    public function testAdminsOnlyGetStrictAbilities(): void
    {
        $this->signIn();
        $crawler = $this->client->request('GET', '/admin/roles/admin');

        self::assertSelectorTextContains('.q-notice--warning', 'Admins may do everything, except use protected permissions');
        self::assertSame(['quire.permissions.grant_strict', 'quire.personal_data.manage'], $crawler->filter('input[name="abilities[]"]')->each(static fn (Crawler $input): string => (string) $input->attr('value')), 'Only strict abilities can be granted to admins.');
        self::assertCount(2, $crawler->filter('input[name="abilities[]"][disabled]'), 'Not here.');
        self::assertStringContainsString('Protected: only someone who gives out protected permissions can change this.', $crawler->filter('#ability-quire-personal_data-manage-locked')->text());
    }

    public function testTheSiteAddsRenamesAndDeletesRoles(): void
    {
        $this->signIn();
        $crawler = $this->client->request('GET', '/admin/roles');

        $this->client->submit($crawler->selectButton('Add the role')->form(['label' => 'Translator', 'name' => 'translator', 'from' => 'editor']));
        self::assertResponseRedirects('/admin/roles/translator', 303);
        $permissions = $this->service(Permissions::class);
        self::assertSame($permissions->abilitiesOf('editor'), $permissions->abilitiesOf('translator'));

        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('main p.q-meta', 'added on this site');
        $this->client->submit($crawler->selectButton('Rename')->form(['label' => 'Übersetzer']));
        self::assertSame('Übersetzer', $this->service(Permissions::class)->roles()['translator']);

        $user = $this->user('Ana', ['translator']);
        $crawler = $this->client->request('GET', '/admin/roles/translator/delete');
        self::assertSelectorTextContains('main', '1 user has it and will lose it');
        $this->client->submit($crawler->selectButton('Delete the role')->form());
        self::assertResponseRedirects('/admin/roles', 303);
        self::assertFalse($this->service(Permissions::class)->hasRole('translator'));
        self::assertSame([], $this->service(UserRepository::class)->find($user->id)?->roles);

        $crawler = $this->client->request('GET', '/admin/roles');
        $this->client->submit($crawler->selectButton('Add the role')->form(['label' => 'Editors', 'name' => 'editor']));
        $this->client->followRedirect();
        self::assertSelectorTextSame('.q-notice--error', 'There\'s a role "editor" already.');
        $this->client->request('GET', '/admin/roles/editor/delete');
        self::assertSelectorTextContains('.q-notice--error', 'Only roles added on this site can be deleted');
    }

    public function testAccessIsExplained(): void
    {
        $this->signIn();
        $this->user('Grace', ['editor']);

        $crawler = $this->client->request('GET', '/admin/access?user=grace&ability=quire.settings.manage');
        self::assertSame('No Grace may not: Change the site\'s settings', $crawler->filter('.access-result h2')->text());
        self::assertSame(['Their role Editor doesn’t give it.'], $crawler->filter('.access-result li')->each(static fn (Crawler $li): string => $li->text()));
        self::assertSame(['Admin 1 person'], $crawler->filter('.q-card')->last()->filter('.q-list li')->each(static fn (Crawler $li): string => $li->text()));

        $crawler = $this->client->request('GET', '/admin/access?user=grace&ability=content.post.publish');
        self::assertSame('Yes Grace may: Publish (Posts)', $crawler->filter('.access-result h2')->text());

        $this->client->request('GET', '/admin/access?user=nobody&ability=content.post.publish');
        self::assertSelectorTextSame('.q-notice--error', 'Nobody with the username or email “nobody”.');
        self::assertSelectorNotExists('.access-result');
    }

    public function testOnlyCoresPermissionsOutsideContentAreNeverAboutAnItem(): void
    {
        $ability = ['label' => 'Answer reviews', 'group' => null, 'roles' => [], 'strict' => false];
        $permissions = new Permissions($this->service(Settings::class), ['roles' => [], 'rules' => [], 'abilities' => [
            'quire.settings.manage' => [...$ability, 'owner' => 'core'],
            'content.post.publish' => [...$ability, 'owner' => 'core'],
            'acme-reviews.answer' => [...$ability, 'owner' => 'acme-reviews'],
        ]], $this->service(AccessLock::class));
        $reasons = new AccessReasons($permissions, $this->service(InstalledExtensions::class), $this->service(Labels::class), $this->service(TranslatorInterface::class));
        $explanation = new AccessExplanation(true, [], causes: [new AccessCause(AccessCauseKind::Personal), new AccessCause(AccessCauseKind::PerItem)]);
        $said = static fn (string $ability): array => array_column($reasons->of($explanation, $ability), 'text');

        self::assertSame(['It was given to them personally.'], $said('quire.settings.manage'));

        foreach (['content.post.publish', 'acme-reviews.answer'] as $ability) {
            self::assertSame(['It was given to them personally.', 'For a particular item, an extension may decide differently.'], $said($ability), $ability);
        }
    }

    /**
     * @param list<string> $abilities Ticked, besides those that already are
     */
    private function tick(Form $form, array $abilities): Form
    {
        $fields = $form['abilities'];
        \assert(\is_array($fields));

        foreach ($fields as $field) {
            \assert($field instanceof ChoiceFormField);

            if (\in_array($field->availableOptionValues()[0], $abilities, true)) {
                $field->tick();
            }
        }

        return $form;
    }

    /**
     * @param list<string> $roles
     */
    private function user(string $name, array $roles): \Quire\User\User
    {
        return $this->service(UserWriter::class)->create(new CreateUser($name, strtolower($name).'@example.com', roles: $roles));
    }
}
