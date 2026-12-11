<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Quire\Permission\Delegation;
use Quire\Permission\Permissions;
use Quire\Permission\SiteRoles;
use Quire\Testing\AdminTestCase;
use Quire\Testing\TestInstallation;
use Quire\User\User;
use Quire\User\UserRepository;

/**
 * A role confers what it really allows: writing a managed type's items is refused to everyone, so it's
 * no part of any role, and an admin still gives Editor and Admin while a managed type exists.
 */
final class ManagedContentRolesTest extends AdminTestCase
{
    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-fixture-managed'];

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    public function testTheOnlyAdminGivesEditorAndAdmin(): void
    {
        $admin = $this->signIn($this->createUser('Ada', ['admin'], username: 'ada'));
        $kim = $this->createUser('Kim', username: 'kim');

        self::assertSame([], $this->service(Delegation::class)->rolesBeyond($admin, ['editor', 'admin']));

        $crawler = $this->client->request('GET', '/admin/users/'.$kim->id);
        self::assertNull($crawler->filter('#role-editor')->attr('disabled'), 'Editor is theirs to give.');
        self::assertNull($crawler->filter('#role-admin')->attr('disabled'), 'So is Admin.');

        $form = $crawler->selectButton('Save')->form();
        $this->client->request('POST', '/admin/users/'.$kim->id, ['_token' => $form->getValues()['_token'], 'display_name' => 'Kim', 'email' => (string) $kim->email, 'username' => $kim->username, 'roles' => ['editor', 'admin']]);

        self::assertResponseRedirects();
        self::assertEqualsCanonicalizing(['editor', 'admin'], $this->reload($kim)->roles);
    }

    public function testARoleStillConfersWhatTheRuleRefusesOnlySometimes(): void
    {
        // The managed rule refuses writing synced docs to everyone, and nothing about posts.
        $this->service(SiteRoles::class)->create('hr', 'Hr');
        $this->service(Permissions::class)->grant('hr', ['quire.admin.access', 'quire.users.manage']);
        $hr = $this->createUser('Hr', ['hr'], username: 'hr');

        $beyond = $this->service(Delegation::class)->rolesBeyond($hr, ['editor'])['editor'] ?? [];

        self::assertContains('content.post.edit_any', $beyond, 'Editing any post is part of Editor.');
        self::assertContains('content.synced_doc.view_drafts', $beyond, 'Seeing synced drafts is, as nothing refuses it.');
        self::assertSame([], array_values(array_intersect($beyond, ['content.synced_doc.create', 'content.synced_doc.edit_any', 'content.synced_doc.publish', 'content.synced_doc.delete'])), 'Writing synced docs is part of no role.');
    }

    private function reload(User $user): User
    {
        return $this->service(UserRepository::class)->find($user->id) ?? throw new \LogicException('Gone.');
    }
}
