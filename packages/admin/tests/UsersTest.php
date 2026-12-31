<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use Quire\Content\Command\CreateContent;
use Quire\Content\ContentRepository;
use Quire\Content\ContentWriter;
use Quire\Testing\AdminTestCase;
use Quire\User\CreateUser;
use Quire\User\Invitations;
use Quire\User\User;
use Quire\User\UserRepository;
use Quire\User\UserWriter;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\Mime\Email;

/**
 * Users in the admin: finding, adding (invited by email), changing, suspending and deleting them.
 */
final class UsersTest extends AdminTestCase
{
    private User $admin;

    public function testOnlyThoseAllowedManageUsers(): void
    {
        $this->signIn('editor');

        foreach (['/admin/users', '/admin/users/new', '/admin/roles', '/admin/access'] as $page) {
            $this->client->request('GET', $page);
            self::assertResponseStatusCodeSame(403, $page);
        }
    }

    public function testThePeoplePagesShareTheirHead(): void
    {
        $this->signIn('admin');
        foreach (['/admin/users' => 'Everyone', '/admin/users/new' => 'Everyone', '/admin/users/invite' => 'Everyone', '/admin/roles' => 'Roles', '/admin/roles/editor' => 'Roles', '/admin/access' => 'Check access'] as $page => $current) {
            $crawler = $this->client->request('GET', $page);
            self::assertResponseIsSuccessful($page);
            self::assertSame('/admin/users' === $page ? [] : ['People'], $crawler->filter('.q-page-head__eyebrow')->each(static fn (Crawler $p): string => $p->text()), $page);
            self::assertSame(['Everyone', 'Roles', 'Check access'], $crawler->filter('nav.q-tabs a')->each(static fn (Crawler $a): string => $a->text()), $page);
            self::assertSame($current, $crawler->filter('nav.q-tabs a[aria-current=page]')->text(), $page);

            self::assertCount(1, $crawler->filter('nav.q-tabs'), $page.': one way between them');
            self::assertLessThanOrEqual(1, $crawler->filter('main .q-btn:not(.q-btn--ghost):not(.q-btn--text)')->count(), $page.': one main action');
        }
    }

    public function testPeopleByRoleAndStatusWithTheNextStep(): void
    {
        $this->admin = $this->signIn('admin');
        $this->user('Grace Hopper', ['editor']);
        $suspended = $this->user('Alan Turing', ['member']);
        $this->service(UserWriter::class)->suspend($suspended->id);
        $lin = $this->user('Lin Tao', ['editor']);
        $this->service(Invitations::class)->invite($lin);

        $crawler = $this->client->request('GET', '/admin/users');
        self::assertSame(['Admin', 'Alan Turing', 'Grace Hopper', 'Lin Tao'], $this->names($crawler));
        self::assertSelectorTextSame('h1', 'People 4');
        self::assertSame(['Any role', 'Member 1', 'Editor 2', 'Admin 1'], $this->filter($crawler, 'role'));
        self::assertSame(['Any status', 'Active 2', 'Invited, not joined 1', 'Suspended 1'], $this->filter($crawler, 'status'));
        self::assertSame('ascending', $crawler->filter('th[aria-sort]')->attr('aria-sort'));

        // Each one's status, and the one thing to do about it.
        $rows = $crawler->filter('tbody tr')->each(static fn (Crawler $tr): array => [$tr->filter('th a')->text(), $tr->filter('.people-roles')->text(), $tr->filter('.people-state')->text(), $tr->filter('.people-next')->text()]);
        self::assertSame(['Admin', 'Admin', 'Active new', ''], $rows[0]);
        self::assertSame(['Alan Turing', 'Member', 'Suspended', 'Let in again (Alan Turing)'], $rows[1]);
        self::assertSame(['Lin Tao', 'Editor', 'Invited just now', 'Send again (Lin Tao)'], $rows[3]);
        self::assertSame('—', $crawler->filter('tbody tr')->eq(3)->filter('.people-seen')->text());

        self::assertSame(['Grace Hopper'], $this->names($this->client->request('GET', '/admin/users?q=hopp')));
        self::assertSame(['Grace Hopper', 'Lin Tao'], $this->names($this->client->request('GET', '/admin/users?role=editor')));
        self::assertSame(['Lin Tao'], $this->names($this->client->request('GET', '/admin/users?status=invited')));
        self::assertSelectorTextSame('h1', 'People 4', 'Everyone, whatever the filters.');
        self::assertSame(['Admin', 'Grace Hopper'], $this->names($this->client->request('GET', '/admin/users?status=active')));
        self::assertSame(['Alan Turing'], $this->names($this->client->request('GET', '/admin/users?status=suspended')));
        self::assertSame(['Lin Tao', 'Grace Hopper', 'Alan Turing', 'Admin'], $this->names($this->client->request('GET', '/admin/users?sort=-name')));

        // Both at once, each kept by the other and by the search
        $crawler = $this->client->request('GET', '/admin/users?role=editor&status=active&sort=-login');
        self::assertSame(['Grace Hopper'], $this->names($crawler));
        self::assertSame('/admin/users?role=editor&status=invited&sort=-login', $crawler->filter('[data-people-filter=status] a')->eq(2)->attr('href'));
        self::assertSame(['editor', 'active', '-login'], $crawler->filter('.content-search input[type=hidden]')->each(static fn (Crawler $input): ?string => $input->attr('value')));
        $crawler = $this->client->request('GET', '/admin/users?role=member&status=invited');
        self::assertSame('Nothing matches. Clear the filters', $crawler->filter('.q-empty')->text());
        self::assertSame(['Admin', 'Alan Turing', 'Grace Hopper', 'Lin Tao'], $this->names($this->client->click($crawler->selectLink('Clear the filters')->link())));
        self::assertCount(4, $this->names($this->client->request('GET', '/admin/users?role=nobody&status=gone')), 'What isn\'t a filter filters nothing.');

        // From a role's page, those who have it
        $crawler = $this->client->request('GET', '/admin/roles/editor');
        self::assertSame(['Grace Hopper', 'Lin Tao'], $this->names($this->client->click($crawler->selectLink('2 users')->link())));

        // Letting someone in again, from the list, back to it.
        $crawler = $this->client->request('GET', '/admin/users?status=suspended');
        $this->client->submit($crawler->selectButton('Let in again (Alan Turing)')->form());
        self::assertResponseRedirects('/admin/users?status=suspended', 303);
        self::assertTrue($this->service(UserRepository::class)->find($suspended->id)?->isActive());
    }

    public function testMorePeopleCome(): void
    {
        $this->admin = $this->signIn('admin');

        for ($i = 10; $i < 62; ++$i) {
            $this->user('Person '.$i, ['member']);
        }

        $crawler = $this->client->request('GET', '/admin/users?role=member');
        self::assertCount(50, $this->names($crawler));
        self::assertStringStartsWith('Showing 1–50 of 52', $crawler->filter('#content-showing')->text());
        $more = $crawler->selectLink('Show more')->link()->getUri();

        $this->client->request('GET', $more, server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);
        self::assertResponseHeaderSame('Content-Type', 'text/vnd.turbo-stream.html; charset=UTF-8');
        $stream = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Person 61', $stream);
        self::assertStringNotContainsString('Person 59', $stream);
        self::assertStringContainsString('2 more rows: 52 of 52 shown.', $stream);

        // Without JavaScript, a page of its own
        self::assertSame(['Person 60', 'Person 61'], $this->names($this->client->request('GET', $more)));
    }

    public function testInvitingManyPeopleAtOnce(): void
    {
        $this->admin = $this->signIn('admin');
        $this->user('Grace Hopper', ['editor']);
        $crawler = $this->client->click($this->client->request('GET', '/admin/users')->selectLink('Invite people')->link());

        self::assertSame('As Editor, they can write, edit, review, publish, and delete Posts and Pages. Also: Use the admin interface.', $crawler->filter('#invite-role option[value=editor]')->attr('data-sentence'));
        self::assertSame('As Admin, they can do everything except use protected permissions.', $crawler->filter('#invite-role option[value=admin]')->attr('data-sentence'));
        self::assertSame('member', $crawler->filter('#invite-role option[selected]')->attr('value'));
        self::assertSelectorTextSame('#invite-sentence', (string) $crawler->filter('#invite-role option[selected]')->attr('data-sentence'), 'Said for the role chosen.');

        // A wrong address: nobody is invited, and what was typed stays
        $typed = "ana@example.org, ben@example.org\nnot-an-email grace.hopper@example.com";
        $crawler = $this->client->submit($crawler->filter('.invite-form')->form(['emails' => $typed, 'role' => 'editor']));
        self::assertResponseStatusCodeSame(422);
        self::assertEmailCount(0);
        self::assertNull($this->service(UserRepository::class)->findByEmail('ana@example.org'));
        self::assertSame('“not-an-email” isn\'t an email address.', $crawler->filter('#invite-emails-error')->text());
        self::assertSame($typed, $crawler->filter('#invite-emails')->getNode(0)?->textContent);
        self::assertNotNull($crawler->filter('#invite-emails')->attr('autofocus'));
        self::assertSame('editor', $crawler->filter('#invite-role option[selected]')->attr('value'));

        $crawler = $this->client->submit($crawler->filter('.invite-form')->form(['emails' => 'x, y@']));
        self::assertSame('These aren\'t email addresses: “x”, “y@”.', $crawler->filter('#invite-emails-error')->text());
        $crawler = $this->client->submit($crawler->filter('.invite-form')->form(['emails' => ' ']));
        self::assertSame('Enter the emails of the people to invite.', $crawler->filter('#invite-emails-error')->text());

        $this->client->submit($crawler->filter('.invite-form')->form(['emails' => str_replace('not-an-email ', '', $typed), 'role' => 'editor']));
        self::assertResponseRedirects('/admin/users?status=invited', 303);
        self::assertEmailCount(3, message: 'Grace is a user already: they\'re invited again.');
        $ana = $this->service(UserRepository::class)->findByEmail('ana@example.org');
        self::assertInstanceOf(User::class, $ana);
        self::assertSame(['editor'], $ana->roles);
        self::assertSame('ana', $ana->displayName);
        $this->assertAudited('user.invited', $ana->id);

        $this->client->followRedirect();
        self::assertSelectorTextContains('.q-notice--success', 'Invited 3 people by email');
    }

    public function testInvitingWritesOnceAndOnlyToThoseWhoDontSignInYet(): void
    {
        $this->admin = $this->signIn('admin');
        $grace = $this->user('Grace Hopper', ['editor']);
        $this->service(UserWriter::class)->changePassword($grace->id, 'correct horse battery');
        $crawler = $this->client->request('GET', '/admin/users/invite');

        $this->client->submit($crawler->filter('.invite-form')->form(['emails' => 'ana@example.org Ana@Example.org, '.$grace->email]));
        self::assertEmailCount(1);
        self::assertResponseRedirects('/admin/users?status=invited', 303);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Grace Hopper has an account already, so nothing was sent to them.', $crawler->filter('main')->text());
        self::assertSame(['ana'], $this->names($crawler), 'Grace is still active, not invited.');

        $this->client->submit($this->client->request('GET', '/admin/users/invite')->filter('.invite-form')->form(['emails' => (string) $grace->email]));
        self::assertEmailCount(1, message: 'None since.');
        self::assertResponseRedirects('/admin/users', 303);
    }

    public function testANameWithAnApostropheIsEscapedOnce(): void
    {
        $this->admin = $this->signIn('admin');
        $user = $this->user('Ann O\'Brien', ['member']);

        foreach (['' => 'Ann O\'Brien', '/delete' => 'Delete Ann O\'Brien?'] as $page => $title) {
            $this->client->request('GET', '/admin/users/'.$user->id.$page);
            self::assertSelectorTextSame('h1', $title);
        }
    }

    public function testAddingSomeoneWithoutAnEmailStartsWithoutAnInvitation(): void
    {
        $this->admin = $this->signIn('admin');
        self::assertCount(1, $this->client->request('GET', '/admin/users/new')->filter('#password-invite[checked]'));

        $crawler = $this->client->click($this->client->request('GET', '/admin/users/invite')->selectLink('Add someone without an email')->link());
        self::assertCount(1, $crawler->filter('#password-none[checked]'));
        self::assertCount(0, $crawler->filter('#password-invite[checked]'));
        $this->client->submit($crawler->selectButton('Add the user')->form(['display_name' => 'Noor', 'username' => 'noor']));
        self::assertResponseRedirects();
        self::assertNull($this->service(UserRepository::class)->findByUsername('noor')?->email);
    }

    public function testNewUsersAreInvitedToChooseTheirPassword(): void
    {
        $this->admin = $this->signIn('admin');
        $crawler = $this->client->request('GET', '/admin/users/new');
        self::assertSame('invite', $crawler->filter('input[name=password_mode]:checked')->attr('value'), 'Inviting is the default.');

        $this->client->submit($this->roles($crawler->selectButton('Add the user')->form(['display_name' => 'Grace Hopper', 'email' => 'grace@example.com']), ['editor']));
        self::assertEmailCount(1);
        $grace = $this->service(UserRepository::class)->findByEmail('grace@example.com');
        self::assertInstanceOf(User::class, $grace);
        self::assertResponseRedirects('/admin/users/'.$grace->id, 303);
        self::assertSame(['editor'], $grace->roles);
        self::assertNull($grace->passwordHash);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertStringContainsString('Admin invited you to', (string) $email->getTextBody());

        $this->client->followRedirect();
        $notices = $this->client->getCrawler()->filter('.q-notice--success')->each(static fn (Crawler $notice): string => $notice->text());
        self::assertContains('Added Grace Hopper.', $notices, 'Among the notices: '.implode(' | ', $notices));
    }

    public function testMistakesAreShownWithTheForm(): void
    {
        $this->admin = $this->signIn('admin');
        $this->user('Grace Hopper', []);
        $crawler = $this->client->request('GET', '/admin/users/new');

        $crawler = $this->client->submit($crawler->selectButton('Add the user')->form(['display_name' => 'Grace Two', 'email' => 'grace.hopper@example.com', 'password_mode' => 'none']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Grace Two', $crawler->filter('#display_name')->attr('value'), 'What was entered stays.');
        self::assertSame('Another user has this email.', $crawler->filter('#email-error')->text());
        self::assertSame('#email', $crawler->filter('.q-error-summary a')->attr('href'));

        $crawler = $this->client->submit($crawler->selectButton('Add the user')->form(['email' => '', 'password_mode' => 'invite']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('An invitation goes to the user\'s email, so enter one.', $crawler->filter('#email-error')->text());
    }

    public function testUsersAreChanged(): void
    {
        $this->admin = $this->signIn('admin');
        $grace = $this->user('Grace Hopper', ['member']);
        $crawler = $this->client->request('GET', '/admin/users/'.$grace->id);

        self::assertCount(0, $crawler->filter('#password'), 'Nobody sets another person\'s password.');
        self::assertSame('Can write, edit, review, publish, and delete Posts and Pages. Also: Use the admin interface.', $crawler->filter('#role-editor-gives')->text());
        self::assertSame('Sees what everyone sees.', $crawler->filter('#role-member-gives')->text());
        self::assertSame('Can do everything except use protected permissions.', $crawler->filter('#role-admin-gives')->text());
        self::assertSame($grace->createdAt->format('j F Y'), $crawler->filter('.person-facts dd')->first()->text());
        self::assertSame('Member · Active · never signed in', $crawler->filter('.person-head__facts')->text());
        self::assertCount(0, $crawler->filter('.person-protected'), 'None to show, and none this admin may give.');
        $this->client->submit($this->roles($crawler->selectButton('Save')->form(['display_name' => 'Grace B. Hopper', 'username' => 'amazing-grace']), ['editor']));
        self::assertResponseRedirects('/admin/users/'.$grace->id, 303);

        $grace = $this->reload($grace);
        self::assertSame('Grace B. Hopper', $grace->displayName);
        self::assertSame('amazing-grace', $grace->username);
        self::assertSame(['editor'], $grace->roles);

        // A password sent anyway is refused
        $this->client->request('POST', '/admin/users/'.$grace->id, ['_token' => $crawler->selectButton('Save')->form()->getValues()['_token'], 'display_name' => 'Grace B. Hopper', 'email' => 'grace@example.com', 'username' => 'amazing-grace', 'roles' => ['editor'], 'password' => 'a new horse battery']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame($this->reload($grace)->passwordHash, $grace->passwordHash);
    }

    public function testUsersAreSuspendedButNotOneself(): void
    {
        $this->admin = $this->signIn('admin');
        $grace = $this->user('Grace Hopper', ['editor']);
        $crawler = $this->client->request('GET', '/admin/users/'.$grace->id);

        $this->client->submit($crawler->selectButton('Suspend')->form());
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextSame('.q-notice--success', 'Grace Hopper is suspended: they can\'t sign in.');
        self::assertFalse($this->reload($grace)->isActive());
        $this->client->submit($crawler->selectButton('Let in again')->form());
        self::assertTrue($this->reload($grace)->isActive());

        $crawler = $this->client->request('GET', '/admin/users/'.$this->admin->id);
        self::assertCount(0, $crawler->filter('button:contains("Suspend"), a:contains("Delete")'), 'Not for oneself.');
        $this->client->request('GET', '/admin/users/'.$this->admin->id.'/delete');
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheLastAdminKeepsTheRole(): void
    {
        $this->admin = $this->signIn('admin');

        // The only admin gives up the role.
        $crawler = $this->client->request('GET', '/admin/users/'.$this->admin->id);
        $crawler = $this->client->submit($this->roles($crawler->selectButton('Save')->form(), ['editor']));

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('You can\'t take the admin role from the last active admin', $crawler->filter('#roles-error')->text());
        self::assertContains('admin', $this->reload($this->admin)->roles);
    }

    public function testDeletingHandsTheContentOn(): void
    {
        $this->admin = $this->signIn('admin');
        $grace = $this->user('Grace Hopper', ['editor']);
        $ada = $this->user('Ada Lovelace', ['editor']);
        $post = $this->service(ContentWriter::class)->create(new CreateContent('post', 'Compilers', authorId: $grace->id));

        $crawler = $this->client->request('GET', '/admin/users/'.$grace->id.'/delete');
        self::assertSelectorTextSame('label[for=reassign]', 'Who gets their 1 item?');
        $this->client->submit($crawler->selectButton('Delete Grace Hopper')->form(['reassign' => $ada->id]));

        self::assertResponseRedirects('/admin/users', 303);
        self::assertNull($this->service(UserRepository::class)->find($grace->id));
        self::assertSame($ada->id, $this->service(ContentRepository::class)->get($post->id)->authorId);
    }

    /**
     * @param list<string> $roles
     */
    private function user(string $name, array $roles): User
    {
        return $this->service(UserWriter::class)->create(new CreateUser($name, strtolower(str_replace(' ', '.', $name)).'@example.com', roles: $roles));
    }

    /**
     * @param list<string> $roles Exactly these ticked
     */
    private function roles(Form $form, array $roles): Form
    {
        $fields = $form['roles'];
        \assert(\is_array($fields));

        foreach ($fields as $field) {
            \assert($field instanceof ChoiceFormField);
            \in_array($field->availableOptionValues()[0], $roles, true) ? $field->tick() : $field->untick();
        }

        return $form;
    }

    private function reload(User $user): User
    {
        return $this->service(UserRepository::class)->find($user->id) ?? throw new \LogicException('Gone.');
    }

    /**
     * @return list<string> The filter's choices, with how many each has
     */
    private function filter(Crawler $crawler, string $id): array
    {
        return $crawler->filter('[data-people-filter='.$id.'] li a')->each(static fn (Crawler $a): string => $a->text());
    }

    /**
     * @return list<string>
     */
    private function names(Crawler $crawler): array
    {
        return $crawler->filter('tbody th a')->each(static fn (Crawler $a): string => $a->text());
    }
}
