<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Quire\Admin\Security\OwnRolesChanged;
use Quire\Audit\AuditLog;
use Quire\Audit\AuditQuery;
use Quire\Mail\Internal\Transports;
use Quire\Permission\Internal\PersonalRoles;
use Quire\Permission\Permissions;
use Quire\Permission\SiteRoles;
use Quire\Permission\StrictGrants;
use Quire\Settings\Settings;
use Quire\Testing\AdminTestCase;
use Quire\User\CreateUser;
use Quire\User\Mail\MailSetup;
use Quire\User\Mail\UserMailer;
use Quire\User\UpdateUser;
use Quire\User\User;
use Quire\User\UserRepository;
use Quire\User\UserWriter;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * Giving out protected permissions in the admin: what a refused page says, the form, its result, and taking
 * it back.
 */
final class ProtectedPermissionsTest extends AdminTestCase
{
    private const string STRICT = 'quire.personal_data.manage';

    private const string PAGE = '/admin/roles/protected/'.self::STRICT;

    private const string LABEL = 'Personal data';

    private const string DESCRIPTION = 'Answer requests for a person\'s data: export and erase it';

    protected function setUp(): void
    {
        parent::setUp();
        $this->client->disableReboot();
        // A site that sends emails; the test's own transport gets them
        self::getContainer()->set(MailSetup::class, new MailSetup($this->service(UserMailer::class), new Transports(['smtp://smtp.example.com:587'])));
        $this->service(Settings::class)->set(StrictGrants::CONTACT, 'security@example.org');
    }

    public function testTheRefusedPageSaysWhyItsProtectedAndWhoCanGiveIt(): void
    {
        $this->giver('Mira');
        $this->signIn($this->person('Ana', ['editor']));
        $page = $this->client->request('GET', '/admin/personal-data');

        self::assertResponseStatusCodeSame(403);
        self::assertSame('You don\'t have “'.self::LABEL.'” yet', $page->filter('.refused h1')->text());
        self::assertStringContainsString(self::DESCRIPTION.'It\'s a protected permission: even admins need it given to them. It lets someone download everything the site keeps about a person, and erase it for good.', $page->filter('.refused')->text());
        self::assertSame(['No one', 'Mira'], $page->filter('.protected__facts dd')->each(static fn (Crawler $dd): string => $dd->text()));
        self::assertCount(0, $page->selectLink('Give it…'), 'Only for those who may.');

        $this->client->request('GET', self::PAGE.'/give');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', self::PAGE);
        self::assertResponseStatusCodeSame(403);
    }

    public function testGivingItToOneselfAndGoingBackToThePageThatNeedsIt(): void
    {
        $mira = $this->signIn($this->giver('Mira')->username);
        $this->showDeveloperDetails($mira);
        $page = $this->client->request('GET', '/admin/personal-data');
        self::assertResponseStatusCodeSame(403);

        $form = $this->client->click($page->selectLink('Give it…')->link());
        self::assertResponseIsSuccessful();
        self::assertCount(0, $form->filter('input[name=to]:checked, input[name=to][checked]'), 'Nobody is chosen beforehand.');
        self::assertStringContainsString('security@example.org gets an email now.', $form->filter('.protected__form')->text());
        self::assertStringContainsString(self::DESCRIPTION, $form->filter('.protected__form')->text(), 'In full where it\'s given.');

        $this->send($form, ['to' => 'me', 'password' => self::PASSWORD]);
        self::assertEmailCount(1);
        $done = $this->client->followRedirect();

        self::assertSame('Done: you have “'.self::LABEL.'” now', $done->filter('#protected-done')->text());
        self::assertSame(self::LABEL, $done->filter('.q-page-head h1')->text(), 'Escaped once.');
        self::assertSame('Roles', $done->filter('.q-tabs [aria-current], .section-switch [aria-current]')->first()->text());
        self::assertSame('bin/console quire:permissions:give mira '.self::STRICT, trim($done->filter('.q-command__text')->text()));
        self::assertStringContainsString('This gave it to nobody else. An email about it went to security@example.org.', $done->filter('.protected__done')->text());
        self::assertCount(2, $this->entries('user.strict_roles_changed', $mira->id), 'With the right to give them out, given before.');
        $this->client->click($done->selectLink('Go back to the page')->link());
        self::assertResponseIsSuccessful();

        // And back
        $take = $this->client->click($done->filter('.protected__card')->selectLink('Take it back… (Mira)')->link());
        $this->send($take, ['password' => self::PASSWORD]);
        $done = $this->client->followRedirect();
        self::assertSame('Done: you don\'t have “'.self::LABEL.'” any more', $done->filter('#protected-done')->text());
        $this->client->request('GET', '/admin/personal-data');
        self::assertResponseStatusCodeSame(403, 'From the next request on.');
    }

    public function testGivingItToAnotherPersonAndToARole(): void
    {
        $this->service(SiteRoles::class)->create('desk', 'Front desk');
        $ana = $this->person('Ana', ['desk']);
        $this->signIn($this->giver('Mira'));

        $this->send($this->client->request('GET', self::PAGE.'/give'), ['to' => 'person', 'person' => $ana->username, 'shown' => $ana->id, 'password' => self::PASSWORD]);
        $done = $this->client->followRedirect();
        self::assertSame('Done: Ana has “'.self::LABEL.'” now', $done->filter('#protected-done')->text());
        self::assertStringContainsString('This gave it to nobody else. Ana signs in again on their next click.', $done->filter('.protected__done')->text());

        $form = $this->client->request('GET', self::PAGE.'/give');
        $offered = $form->filter('select[name=role] option')->each(static fn (Crawler $option): string => (string) $option->attr('value'));
        self::assertContains('desk', $offered);
        self::assertSame([], array_values(array_intersect(['guest', 'member', ...$this->ownRoles()], $offered)));
        $this->send($form, ['to' => 'role', 'role' => 'desk', 'password' => self::PASSWORD]);
        $done = $this->client->followRedirect();
        self::assertSame('Done: everyone with the role Front desk has “'.self::LABEL.'” now', $done->filter('#protected-done')->text());
        self::assertStringContainsString('It reaches 1 person today, and anyone given the role later.', $done->filter('.protected__done')->text());
        self::assertSame(['Ana', 'Everyone with the role Front desk: 1 person today'], $done->filter('.protected__facts li')->each(static fn (Crawler $li): string => trim(explode(' Take it back', $li->text())[0])));

        // Still so, or it isn't said
        $this->service(Permissions::class)->revoke('desk', [self::STRICT]);
        $again = $this->client->request('GET', self::PAGE.'?done=given&role=desk');
        self::assertCount(0, $again->filter('#protected-done'));
    }

    /**
     * @param array<string, string> $values
     */
    #[DataProvider('mistakes')]
    public function testAMistakeKeepsTheFormAndSaysWhereItIs(array $values, string $field, string $message): void
    {
        $this->person('Kim', ['member']);
        $suspended = $this->person('Sam', ['member']);
        $this->service(UserWriter::class)->suspend($suspended->id);
        $this->signIn($this->giver('Mira'));

        $page = $this->send($this->client->request('GET', self::PAGE.'/give'), $values);

        self::assertResponseStatusCodeSame(422);
        $invalid = $page->filter('[aria-invalid=true]');
        self::assertContains($message, $page->filter('.q-error')->each(static fn (Crawler $error): string => $error->text()));
        self::assertContains($field, $invalid->each(static fn (Crawler $node): string => $node->attr('name') ?? $node->nodeName()));
        self::assertCount(1, $page->filter('[autofocus]'), 'The focus goes to the first problem.');
        self::assertCount(0, $page->filter('input[type=password][value]'));
        self::assertSame([], $this->service(Permissions::class)->rolesWith(self::STRICT));
        self::assertEmailCount(0);
    }

    /**
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function mistakes(): iterable
    {
        yield 'nobody chosen' => [['password' => self::PASSWORD], 'fieldset', 'Choose who gets it.'];
        yield 'no person' => [['to' => 'person', 'password' => self::PASSWORD], 'person', 'Choose the person.'];
        yield 'an unknown person' => [['to' => 'person', 'person' => 'nobody', 'password' => self::PASSWORD], 'person', 'No user with the username or email “nobody”.'];
        yield 'someone suspended' => [['to' => 'person', 'person' => 'sam', 'password' => self::PASSWORD], 'person', 'Sam is suspended, so they can\'t be given it.'];
        yield 'no role' => [['to' => 'role', 'password' => self::PASSWORD], 'role', 'Choose the role.'];
        yield 'everyone' => [['to' => 'role', 'role' => 'guest', 'password' => self::PASSWORD], 'role', 'Choose the role.'];
        yield 'no password' => [['to' => 'me'], 'password', 'Enter your password.'];
        yield 'a wrong password, right after signing in' => [['to' => 'me', 'password' => 'another horse'], 'password', 'That isn\'t your password, or there were too many tries: wait a few minutes.'];
    }

    public function testItsGivenOnlyToAPersonWhoWasShown(): void
    {
        $ana = $this->person('Ana', ['editor']);
        $other = $this->person('Ana2', ['editor']);
        $this->signIn($this->giver('Mira')->username);
        $values = ['to' => 'person', 'person' => 'ana2', 'password' => self::PASSWORD];

        // Nobody shown yet, e.g. without JavaScript, or someone else since the name was changed
        $page = $this->client->request('GET', self::PAGE.'/give');

        foreach (['', $ana->id] as $shown) {
            $page = $this->send($page, [...$values, 'shown' => $shown]);
            self::assertResponseStatusCodeSame(422);
            self::assertSame('Ana2 · ana2', $page->filter('#protected-shown')->text());
            self::assertSame(['Check that this is the right person, then enter your password.'], $page->filter('.q-error')->each(static fn (Crawler $error): string => $error->text()));
            self::assertSame(['password'], $page->filter('[autofocus]')->each(static fn (Crawler $field): string => (string) $field->attr('name')));
            self::assertSame([], $this->service(Permissions::class)->rolesWith(self::STRICT));
            self::assertEmailCount(0);
        }

        // Sent again as it came back
        $this->send($page, $values);
        self::assertResponseStatusCodeSame(303);
        self::assertTrue($this->service(Permissions::class)->allows($this->reload($other)->roles, self::STRICT));
        self::assertFalse($this->service(Permissions::class)->allows($this->reload($ana)->roles, self::STRICT));
    }

    public function testAUsernameThatMovedToSomeoneElseMeanwhileIsShownAgain(): void
    {
        $ana = $this->person('Ana', ['editor']);
        $this->signIn($this->giver('Mira')->username);
        $values = ['to' => 'person', 'person' => 'ana', 'shown' => $ana->id, 'password' => self::PASSWORD];
        $this->service(UserWriter::class)->update(new UpdateUser($ana->id)->username('ana-old'));
        $new = $this->service(UserWriter::class)->create(new CreateUser('Ana Berg', 'berg@example.com', username: 'ana', password: self::PASSWORD, roles: ['member']));

        $page = $this->send($this->client->request('GET', self::PAGE.'/give'), $values);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Ana Berg · ana', $page->filter('#protected-shown')->text());
        self::assertSame($new->id, $page->filter('input[name=shown]')->attr('value'));
        self::assertSame([], $this->service(Permissions::class)->rolesWith(self::STRICT));
    }

    public function testAPasswordSentBeforeThePersonWasShownIsntCounted(): void
    {
        $ana = $this->person('Ana', ['editor']);
        $this->signIn($this->giver('Mira')->username);

        foreach (range(1, 6) as $_) {
            $this->send($this->client->request('GET', self::PAGE.'/give'), ['to' => 'person', 'person' => 'ana', 'password' => 'not it']);
            self::assertResponseStatusCodeSame(422);
        }

        $this->send($this->client->request('GET', self::PAGE.'/give'), ['to' => 'person', 'person' => 'ana', 'shown' => $ana->id, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(303);
    }

    public function testWhoAUsernameBelongsToIsShownToThoseWhoGiveItOnly(): void
    {
        $ana = $this->person('Ana', ['editor']);
        $sam = $this->person('Sam', ['editor']);
        $this->service(UserWriter::class)->suspend($sam->id);
        $this->signIn($this->giver('Mira')->username);
        $find = function (string $person): string {
            $this->client->request('POST', self::PAGE.'/person', ['_token' => $this->csrfToken('quire_admin_protected'), 'person' => $person]);

            return (string) $this->client->getResponse()->getContent();
        };

        foreach (['ana', ' ana@example.com '] as $person) {
            self::assertJsonStringEqualsJsonString((string) json_encode(['person' => ['id' => $ana->id, 'name' => 'Ana', 'username' => 'ana']]), $find($person), 'Not the email.');
        }

        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        foreach (['', 'an', 'nobody', 'sam'] as $person) {
            self::assertSame('{"person":null}', $find($person), $person);
        }

        $this->client->request('POST', self::PAGE.'/person', ['person' => 'ana']);
        self::assertResponseStatusCodeSame(403, 'Without the token.');
        $this->client->request('GET', self::PAGE.'/person', ['person' => 'ana']);
        self::assertResponseStatusCodeSame(404, 'An email in an address ends up in logs.');

        $this->signIn($ana);
        $find('mira');
        self::assertResponseStatusCodeSame(403, 'Without the right.');
    }

    public function testWithoutASecurityContactItSaysWhoCanSetOne(): void
    {
        $this->service(Settings::class)->restoreDefault(StrictGrants::CONTACT);
        $this->signIn($this->giver('Mira'));

        foreach (['/admin/personal-data', self::PAGE, self::PAGE.'/give'] as $path) {
            $page = $this->client->request('GET', $path);
            self::assertStringContainsString('Protected permissions can\'t be given here yet. Each time one is given, an email goes to a security contact, so nobody can give themselves access in silence. None is set. Whoever runs the site sets the contact on the command line', $page->filter('main')->text(), $path);
            self::assertCount(0, $page->filter('a:contains("Give it…"), button:contains("Give it")'), $path);
        }

        // Sent anyway
        $this->client->request('POST', self::PAGE.'/give', ['_token' => $this->csrfToken('quire_admin_protected'), 'to' => 'me', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->service(Permissions::class)->rolesWith(self::STRICT));
    }

    public function testOnlyWrongPasswordsAreLimited(): void
    {
        $ana = $this->person('Ana', ['editor']);
        $this->signIn($this->giver('Mira')->username);

        foreach (range(1, 4) as $_) {
            $this->send($this->client->request('GET', self::PAGE.'/give'), ['to' => 'person', 'person' => $ana->username, 'shown' => $ana->id, 'password' => self::PASSWORD]);
            self::assertResponseStatusCodeSame(303);
            $this->send($this->client->request('GET', self::PAGE.'/take-back?user='.$ana->id), ['password' => self::PASSWORD]);
            self::assertResponseStatusCodeSame(303);
        }

        foreach (['not it', 'not it', 'not it', 'not it', 'not it', self::PASSWORD] as $password) {
            $this->send($this->client->request('GET', self::PAGE.'/give'), ['to' => 'person', 'person' => $ana->username, 'shown' => $ana->id, 'password' => $password]);
            self::assertResponseStatusCodeSame(422);
        }

        self::assertFalse($this->service(Permissions::class)->allows($this->reload($ana)->roles, self::STRICT));
    }

    public function testWhoIsSuspendedShowsOnlyToThoseWhoManagePeople(): void
    {
        $sam = $this->person('Sam', ['editor']);
        $this->service(PersonalRoles::class)->give($sam, self::STRICT);
        $this->service(UserWriter::class)->suspend($sam->id);
        $holders = fn (): string => $this->client->request('GET', '/admin/personal-data')->filter('.protected__facts dd')->first()->text();

        $this->signIn($this->person('Ana', ['editor']));
        self::assertSame('Sam', $holders());
        $this->signIn($this->person('Mia', ['admin']));
        self::assertSame('Sam suspended', $holders());
    }

    public function testNamesWithAnApostropheAreEscapedOnce(): void
    {
        $this->signIn('admin');
        $person = $this->service(UserWriter::class)->create(new CreateUser('Ana O\'Neil', 'ana@example.com', username: 'ana', roles: ['member']));
        $this->service(SiteRoles::class)->create('desk', 'The site\'s desk');

        foreach (['/admin/users/'.$person->id => 'Ana O\'Neil', '/admin/roles/desk' => 'The site\'s desk', '/admin/roles/desk/delete' => 'Delete the role “The site\'s desk”?'] as $path => $title) {
            self::assertSame($title, $this->client->request('GET', $path)->filter('.q-page-head h1')->text(), $path);
        }

        $review = $this->client->request('POST', '/admin/roles/desk/review', ['_token' => $this->csrfToken('quire_admin_roles'), 'abilities' => ['quire.audit.view']]);
        self::assertResponseIsSuccessful();
        self::assertSame('Change what “The site\'s desk” may do?', $review->filter('.q-page-head h1')->text());
    }

    public function testWithoutAPasswordItSaysWhoCanGiveIt(): void
    {
        $sso = $this->service(UserWriter::class)->create(new CreateUser('Sam', 'sam@example.com', username: 'sam', roles: ['admin']));
        $this->service(PersonalRoles::class)->give($sso, StrictGrants::ABILITY);
        $this->signIn($this->reload($sso));

        foreach ([self::PAGE, self::PAGE.'/give'] as $path) {
            $page = $this->client->request('GET', $path);
            self::assertStringContainsString('You can\'t give protected permissions here. Giving one takes your password at that moment, and you sign in without one.', $page->filter('main')->text(), $path);
            self::assertCount(0, $page->filter('a:contains("Give it…"), button:contains("Give it")'), $path);
        }
    }

    public function testARoleWithOneIsGivenAndTakenOnThePersonsPage(): void
    {
        $this->service(SiteRoles::class)->create('secretary', 'Secretary');
        $this->service(Permissions::class)->grant('secretary', [self::STRICT]);
        $ana = $this->person('Ana', ['member']);
        $this->signIn($this->giver('Mira'));

        $page = $this->client->request('GET', '/admin/users/'.$ana->id);
        $form = $this->client->click($page->selectLink('Give it… (Secretary)')->link());
        self::assertSame('Give Ana the role “Secretary”', $form->filter('h2#protected-title')->text());
        $this->send($form, ['password' => 'another horse']);
        self::assertResponseStatusCodeSame(422);
        self::assertFalse($this->reload($ana)->hasRole('secretary'));
        $this->send($this->client->getCrawler(), ['password' => self::PASSWORD]);
        self::assertEmailCount(1);
        $page = $this->client->followRedirect();
        self::assertSelectorTextContains('.q-notice--success', 'Done: Ana has the role “Secretary” now. An email about it went to security@example.org.');
        self::assertTrue($this->reload($ana)->hasRole('secretary'));

        $this->send($this->client->click($page->selectLink('Take it back… (Secretary)')->link()), ['password' => self::PASSWORD]);
        $this->client->followRedirect();
        self::assertFalse($this->reload($ana)->hasRole('secretary'));

        // An admin who may not give them out
        $this->signIn($this->person('Noor', ['admin']));
        self::assertCount(0, $this->client->request('GET', '/admin/users/'.$ana->id)->selectLink('Give it… (Secretary)'));
        $this->client->request('GET', '/admin/users/'.$ana->id.'/roles/secretary/give');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/users/'.$ana->id.'/roles/secretary/give', ['_token' => $this->csrfToken('quire_admin_protected'), 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testOneIsGivenAndTakenBackOnThePersonsPage(): void
    {
        $ana = $this->person('Ana', ['member']);
        $this->signIn($this->giver('Mira'));

        // Nobody has it yet, so there's no role for it either
        $page = $this->client->request('GET', '/admin/users/'.$ana->id);
        self::assertStringContainsString(self::DESCRIPTION, $page->filter('.person-protected')->text());
        $form = $this->client->click($page->selectLink('Give it… ('.self::LABEL.')')->link());
        self::assertSame('Give Ana “'.self::LABEL.'”', $form->filter('h2#protected-title')->text());
        self::assertStringContainsString(self::DESCRIPTION, $form->filter('.protected__form')->text());
        $this->send($form, ['password' => 'another horse']);
        self::assertResponseStatusCodeSame(422);
        self::assertNotContains(self::STRICT, $this->protectedOf($ana));
        $this->send($this->client->getCrawler(), ['password' => self::PASSWORD]);
        self::assertResponseRedirects('/admin/users/'.$ana->id, 303);
        self::assertEmailCount(1);
        self::assertContains(self::STRICT, $this->protectedOf($ana));
        $page = $this->client->followRedirect();
        self::assertSelectorTextSame('.q-notice--success', 'Done: Ana has “'.self::LABEL.'” now. An email about it went to security@example.org.');

        // It's no role of theirs: neither at the top, nor among those to tick, nor a filter of the list
        self::assertStringStartsWith('Member ·', $page->filter('.person-head__facts')->text());
        self::assertSame(['Member', 'Editor', 'Admin'], $page->filter('.person-roles label')->each(static fn (Crawler $label): string => $label->text()));
        $list = $this->client->request('GET', '/admin/users?role=:protected');
        self::assertSame(['Ana', 'Mira'], $list->filter('tbody th a')->each(static fn (Crawler $a): string => $a->text()));
        self::assertSame('Member 1 protected', $list->filter('tbody tr')->first()->filter('.people-roles')->text());

        $this->send($this->client->click($this->client->request('GET', '/admin/users/'.$ana->id)->selectLink('Take it back… ('.self::LABEL.')')->link()), ['password' => self::PASSWORD]);
        $this->client->followRedirect();
        self::assertSelectorTextSame('.q-notice--success', 'Done: Ana doesn\'t have “'.self::LABEL.'” any more.');
        self::assertSame(['member'], $this->reload($ana)->roles);

        // Through a role: said, and taken from the role, not here
        $this->service(Permissions::class)->grant('member', [self::STRICT]);
        $page = $this->client->request('GET', '/admin/users/'.$ana->id);
        self::assertStringContainsString('From the role Member', $page->filter('.person-protected')->text());
        self::assertCount(0, $page->filter('.person-protected')->selectLink('Take it back… ('.self::LABEL.')'));

        // Someone who may not give them out sees which they have, and changes none
        $this->signIn($this->person('Noor', ['admin']));
        $this->client->request('GET', '/admin/users/'.$ana->id);
        self::assertSelectorCount(1, '.person-protected__row');
        self::assertSelectorCount(0, '.person-protected a');
        $path = '/admin/users/'.$ana->id.'/roles/quire-personal_data-manage/give';
        $this->client->request('POST', $path, ['_token' => $this->csrfToken('quire_admin_protected'), 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testWhoeverStillHasItThroughARoleIsSaidSo(): void
    {
        $ana = $this->person('Ana', ['member']);
        $ben = $this->person('Ben', ['member']);
        $this->signIn($this->giver('Mira'));

        foreach ([$ana, $ben] as $person) {
            $this->send($this->client->click($this->client->request('GET', '/admin/users/'.$person->id)->selectLink('Give it… ('.self::LABEL.')')->link()), ['password' => self::PASSWORD]);
        }

        $this->service(Permissions::class)->grant('member', [self::STRICT]);

        $form = $this->client->click($this->client->request('GET', '/admin/users/'.$ana->id)->selectLink('Take it back… ('.self::LABEL.')')->link());
        self::assertStringContainsString('Ana still has it through the role Member.', $form->filter('.protected__form')->text());
        $this->send($form, ['password' => self::PASSWORD]);
        $this->client->followRedirect();
        self::assertSelectorTextSame('.q-notice--success', 'Done: taken back. Ana still has “'.self::LABEL.'” through the role Member.');

        // The same on the permission's own page
        $form = $this->client->click($this->client->request('GET', self::PAGE)->selectLink('Take it back… (Ben)')->link());
        self::assertStringContainsString('Ben still has it through the role Member.', $form->filter('.protected__form')->text());
        self::assertStringNotContainsString('loses it at once', $form->filter('.protected__form')->text());
        $this->send($form, ['password' => self::PASSWORD]);
        $done = $this->client->followRedirect();
        self::assertSame('Done: “'.self::LABEL.'” was taken back', $done->filter('#protected-done')->text());
        self::assertStringContainsString('Ben still has it through the role Member.', $done->filter('.protected__done')->text());
    }

    public function testAdminsAreSaidToHaveWhatTheyWereGiven(): void
    {
        $ana = $this->person('Ana', ['member']);
        $this->signIn($this->giver('Mira'));
        self::assertSame('Can do everything except use protected permissions.', $this->client->request('GET', '/admin/users/'.$ana->id)->filter('#role-admin-gives')->text());

        $this->service(Permissions::class)->grant('admin', [self::STRICT]);
        self::assertSame('Can do everything except use protected permissions. Also: Personal data.', $this->client->request('GET', '/admin/users/'.$ana->id)->filter('#role-admin-gives')->text());
        self::assertStringEndsWith('Also: Personal data.', (string) $this->client->request('GET', '/admin/users/invite')->filter('#invite-role option[value=admin]')->attr('data-sentence'));
        self::assertStringContainsString('everything except protected permissions, plus Personal data', $this->client->request('GET', '/admin/roles')->filter('.roles-table')->text());

        $access = $this->client->request('GET', '/admin/access?user=mira&ability='.self::STRICT)->filter('main')->text();
        self::assertStringContainsString('Mira has: Personal data', $access);
        self::assertStringContainsString('Who has: Personal data', $access);
    }

    /**
     * The role made for giving one person a permission can be changed by the site: then it's a role like the
     * others, and the permission's row on a person's page doesn't give or take it.
     *
     * @param list<string> $gives
     * @param list<string> $via
     */
    #[TestWith([[self::STRICT, 'quire.audit.view'], ['From the role Data and more']])]
    #[TestWith([['quire.audit.view'], []])]
    public function testARoleTheSiteChangedIsntThePermissionItself(array $gives, array $via): void
    {
        $ana = $this->person('Ana', ['member']);
        $this->service(SiteRoles::class)->create('quire-personal_data-manage', 'Data and more');
        $this->service(Permissions::class)->grant('quire-personal_data-manage', $gives);
        $this->signIn($this->giver('Mira'));

        $row = static fn (Crawler $page): Crawler => $page->filter('.person-protected__row')->reduce(static fn (Crawler $row): bool => str_contains($row->text(), self::LABEL));
        self::assertCount(0, $row($this->client->request('GET', '/admin/users/'.$ana->id))->filter('a'), 'Not given there.');

        $this->service(UserWriter::class)->changeRoles($ana->id, ['quire-personal_data-manage'], []);
        $page = $row($this->client->request('GET', '/admin/users/'.$ana->id));
        self::assertCount(0, $page->filter('a'), 'Nor taken back.');

        foreach ($via as $said) {
            self::assertStringContainsString($said, $page->text());
        }
    }

    public function testOnesStoredUnderACutOffNameReadByTheShortOne(): void
    {
        $ana = $this->person('Ana', ['member']);
        // As versions before the short names stored it
        $this->service(SiteRoles::class)->create('quire-personal_data-manage', 'Answer requests for a person\'s data: export and …');
        $this->service(Permissions::class)->grant('quire-personal_data-manage', [self::STRICT]);
        $this->service(UserWriter::class)->changeRoles($ana->id, ['quire-personal_data-manage'], []);
        $this->signIn($this->giver('Mira'));

        foreach (['/admin/users', '/admin/users/'.$ana->id, '/admin/roles', '/admin/roles/quire-personal_data-manage', '/admin/access?ability='.self::STRICT] as $path) {
            self::assertStringNotContainsString('export and …', $this->client->request('GET', $path)->filter('main')->text(), $path);
        }

        self::assertStringContainsString('Given to 1 person', $this->client->request('GET', '/admin/roles')->filter('.person-protected')->text());
        self::assertCount(0, $this->client->request('GET', '/admin/roles')->filter('.roles-table a[href$="quire-personal_data-manage"]'), 'Not among the roles.');
    }

    /**
     * @return list<string>
     */
    private function protectedOf(User $user): array
    {
        return array_merge(...array_map($this->service(Permissions::class)->strictAbilitiesOf(...), $this->reload($user)->roles));
    }

    public function testARolesPageLinksToIt(): void
    {
        $this->signIn($this->giver('Mira'));
        $page = $this->client->request('GET', '/admin/roles/editor');
        self::assertNotNull($page->filter('#ability-quire-personal_data-manage')->attr('disabled'));
        $form = $this->client->click($page->selectLink('Give it… ('.self::LABEL.')')->link());
        self::assertSame('editor', $form->filter('select[name=role] option[selected]')->attr('value'));
        self::assertCount(0, $form->filter('input[name=to][checked]'), 'The role is filled in, but not chosen.');

        $this->service(Permissions::class)->grant('editor', [self::STRICT]);
        $take = $this->client->click($this->client->request('GET', '/admin/roles/editor')->selectLink('Take it back… ('.self::LABEL.')')->link());
        $this->send($take, ['password' => self::PASSWORD]);
        $done = $this->client->followRedirect();
        self::assertSame('Done: the role Editor doesn\'t give “'.self::LABEL.'” any more', $done->filter('#protected-done')->text());

        self::assertCount(0, $this->client->request('GET', '/admin/roles/guest')->filter('.ability__give'), 'Never to everyone.');
        $this->signIn($this->person('Noor', ['admin']));
        self::assertCount(0, $this->client->request('GET', '/admin/roles/editor')->filter('.ability__give'));
    }

    public function testTheLastOneWhoGivesThemOutKeepsThat(): void
    {
        $mira = $this->signIn($this->giver('Mira')->username);
        $path = '/admin/roles/protected/'.StrictGrants::ABILITY;
        $page = $this->send($this->client->request('GET', $path.'/take-back?user='.$mira->id), ['password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Nobody could give out protected permissions any more.', $page->filter('.q-notice--error')->text());

        // With another one they may, and can't open its page any more
        $this->giver('Ana');
        $this->send($this->client->request('GET', $path.'/take-back?user='.$mira->id), ['password' => self::PASSWORD]);
        self::assertResponseRedirects('/admin');
        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(403);
    }

    public function testOnlyTheSessionThatGaveItStaysSignedIn(): void
    {
        $mira = $this->signIn($this->giver('Mira')->username);
        $id = $this->sessionId();
        $elsewhere = $this->client->getCookieJar()->all();
        $this->signIn($mira->username);
        $here = $this->sessionId();
        self::assertNotSame($id, $here);

        // Refused: nothing about the session changes
        $this->send($this->client->request('GET', self::PAGE.'/give'), ['to' => 'me', 'password' => 'not it']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame($here, $this->sessionId());

        $this->send($this->client->request('GET', self::PAGE.'/give'), ['to' => 'me', 'password' => self::PASSWORD]);
        self::assertNotSame($here, $this->sessionId());
        $this->client->request('GET', '/admin/personal-data');
        self::assertResponseIsSuccessful();

        $this->client->getCookieJar()->clear();

        foreach ($elsewhere as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }

        $this->client->request('GET', '/admin');
        self::assertResponseRedirects('http://localhost/login');
    }

    #[DataProvider('signIns')]
    public function testTheKindOfSignInStays(string $kind, string $stateless, bool $renewed): void
    {
        $mira = $this->person('Mira', ['admin']);
        $token = match ($kind) {
            RememberMeToken::class => new RememberMeToken($mira, 'main'),
            SwitchUserToken::class => new SwitchUserToken($mira, 'main', $mira->getRoles(), new UsernamePasswordToken($mira, 'main', $mira->getRoles())),
            UsernamePasswordToken::class => new UsernamePasswordToken($mira, 'main', $mira->getRoles()),
            default => new PostAuthenticationToken($mira, 'main', $mira->getRoles()),
        };
        $token->setAttribute('from', 'there');
        $tokens = new TokenStorage();
        $tokens->setToken($token);
        $request = Request::create('/admin');
        $request->attributes->set('_stateless', 'route' === $stateless);
        $storage = new class extends MockArraySessionStorage {
            public bool $deleted = false;

            #[\Override]
            public function regenerate(bool $destroy = false, ?int $lifetime = null): bool
            {
                $this->deleted = $destroy;

                return parent::regenerate($destroy, $lifetime);
            }
        };
        $request->setSession($session = new Session($storage));
        $security = self::createStub(Security::class);
        $security->method('getFirewallConfig')->willReturn(new FirewallConfig('main', 'checker', stateless: 'firewall' === $stateless));
        $session->start();
        $id = $session->getId();
        $this->service(PersonalRoles::class)->give($mira, self::STRICT);

        new OwnRolesChanged($tokens, $this->service(UserRepository::class), $security)->staySignedIn($request);

        $now = $tokens->getToken();
        self::assertNotNull($now);
        self::assertSame($kind, $now::class);
        self::assertSame('there', $now->getAttribute('from'));
        self::assertSame($renewed, $now !== $token);
        self::assertSame($renewed, $id !== $session->getId());
        self::assertSame($renewed, $storage->deleted, 'The old session is deleted.');
        self::assertSame($renewed ? $this->reload($mira)->getRoles() : $mira->getRoles(), $now->getRoleNames());
    }

    /**
     * @return iterable<string, array{class-string, string, bool}>
     */
    public static function signIns(): iterable
    {
        yield 'the form' => [UsernamePasswordToken::class, '', true];
        yield 'a link or single sign-on' => [PostAuthenticationToken::class, '', true];
        yield 'a remembered device' => [RememberMeToken::class, '', true];
        yield 'as someone else' => [SwitchUserToken::class, '', false];
        yield 'a stateless route' => [UsernamePasswordToken::class, 'route', false];
        yield 'a stateless firewall' => [UsernamePasswordToken::class, 'firewall', false];
    }

    public function testWhoGivesItOutStillCantManageWhoHasMoreThanThey(): void
    {
        $ana = $this->person('Ana', ['editor']);
        $this->signIn($this->giver('Mira')->username);
        $this->send($this->client->request('GET', self::PAGE.'/give'), ['to' => 'person', 'person' => $ana->username, 'shown' => $ana->id, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(303);

        $this->client->request('POST', '/admin/users/'.$ana->id.'/suspend', ['_token' => $this->csrfToken('quire_admin_user')]);
        self::assertTrue($this->reload($ana)->isActive());
        $this->client->request('POST', '/_quire/view-as', ['_token' => $this->csrfToken('quire_view_as'), 'user' => $ana->id]);
        self::assertResponseStatusCodeSame(403);
        $page = $this->client->request('GET', '/admin/users/'.$ana->id);
        self::assertCount(0, $page->filter('button[name], form[action$="/suspend"] button'), 'Nothing to save or suspend.');
    }

    private function sessionId(): string
    {
        return $this->client->getCookieJar()->get('MOCKSESSID')?->getValue() ?? self::fail('No session.');
    }

    public function testWhatIsntThereOrIsntSafe(): void
    {
        $this->signIn($this->giver('Mira'));

        foreach (['/admin/roles/protected/quire.settings.manage', '/admin/roles/protected/acme.unknown/give'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(404, $path);
        }

        $this->client->request('GET', self::PAGE.'/take-back?role=editor');
        self::assertResponseRedirects(self::PAGE);
        $this->client->request('POST', self::PAGE.'/give', ['to' => 'me', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(403, 'Without the form\'s token.');

        foreach (['https://evil.example/', '//evil.example/admin/', '/admin/\\evil.example', '/elsewhere'] as $back) {
            $form = $this->client->request('GET', self::PAGE.'/give?back='.rawurlencode($back));
            self::assertCount(0, $form->filter('.protected__form input[name=back]'), $back);
        }
    }

    private function giver(string $name): User
    {
        $user = $this->person($name, ['admin']);
        $this->service(PersonalRoles::class)->give($user, StrictGrants::ABILITY);

        return $this->reload($user);
    }

    /**
     * @param list<string> $roles
     */
    private function person(string $name, array $roles): User
    {
        return $this->service(UserWriter::class)->create(new CreateUser($name, strtolower($name).'@example.com', username: strtolower($name), password: self::PASSWORD, roles: $roles));
    }

    private function reload(User $user): User
    {
        return $this->service(UserRepository::class)->find($user->id) ?? self::fail('Gone.');
    }

    /**
     * @return list<string>
     */
    private function ownRoles(): array
    {
        return array_map($this->service(PersonalRoles::class)->nameFor(...), [StrictGrants::ABILITY, self::STRICT]);
    }

    /**
     * @param array<string, string> $values
     */
    private function send(Crawler $page, array $values): Crawler
    {
        $form = $page->filter('.protected__form form');
        $hidden = [];

        foreach ($form->filter('input[type=hidden]')->each(static fn (Crawler $input): array => [(string) $input->attr('name'), (string) $input->attr('value')]) as [$name, $value]) {
            $hidden[$name] = $value;
        }

        return $this->client->request('POST', (string) $form->attr('action'), [...$hidden, ...$values]);
    }

    /**
     * @return list<string>
     */
    private function entries(string $action, string $subject): array
    {
        return array_values(array_filter(array_map(static fn (\Quire\Audit\AuditEntry $entry): string => $entry->action, $this->service(AuditLog::class)->find(new AuditQuery(subjectId: $subject))->entries), static fn (string $name): bool => $name === $action));
    }
}
