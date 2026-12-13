<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use Quire\Extend\Routes;
use Quire\Permission\Delegation;
use Quire\Permission\Permissions;
use Quire\Permission\StrictGrants;
use Quire\Routing\ExtensionRouteLoader;
use Quire\Testing\AdminTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\RouterInterface;

/**
 * A refusal says what it takes and who can give it: never "something went wrong, try again", which can't
 * help.
 */
final class RefusalTest extends AdminTestCase
{
    public function testARefusalNamesWhatItTakesAndWhoCanGiveIt(): void
    {
        $this->signIn('editor');
        $page = $this->client->request('GET', '/admin/settings');

        self::assertResponseStatusCodeSame(403);
        self::assertSame('You don\'t have permission for this', $page->filter('.refused h1')->text());
        self::assertSame([
            'Changing the site\'s settings takes the right to do so.',
            'It needs “Change the site\'s settings”. Someone with the role Admin can give it to you.',
        ], \array_slice($this->paragraphs($page), 0, 2));
        self::assertSame('/admin', $page->selectLink('Go to the admin home')->attr('href'));
        self::assertStringNotContainsStringIgnoringCase('try again', $page->filter('main')->text());
    }

    public function testAStrictAbilityIsGivenOnTheCommandLine(): void
    {
        $this->signIn('editor');
        $page = $this->client->request('GET', '/admin/personal-data');

        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString('Nobody in the admin yet: whoever runs the site gives it on the command line.', $page->filter('.refused')->text(), 'No role gives it.');
    }

    public function testAMemberIsToldTheAdminIsntForThem(): void
    {
        $this->signIn('member');
        $page = $this->client->request('GET', '/admin/');

        self::assertResponseStatusCodeSame(403);
        self::assertSame('Your account doesn\'t use the admin', $page->filter('.refused h1')->text());
        self::assertSame('/', $page->selectLink('Go to the site')->attr('href'));
        self::assertCount(0, $page->filter('.q-rail, .q-topbar'), 'None of the admin\'s ways around: they all refuse.');
        self::assertStringNotContainsStringIgnoringCase('try again', $page->filter('main')->text());
    }

    public function testARequestForJsonGetsTheAbilities(): void
    {
        $this->signIn('editor');
        $this->client->request('GET', '/admin/settings', server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame(['status' => 403, 'abilities' => ['quire.settings.manage']], json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR));
    }

    public function testAGuestIsStillSentToSignIn(): void
    {
        $this->client->request('GET', '/admin/settings');

        self::assertResponseRedirects('http://localhost/login');
    }

    /**
     * Every page of the admin that refuses a member or an editor says so, and how to get it where it can.
     */
    public function testNoRefusalInTheAdminSaysTryAgain(): void
    {
        $paths = $this->adminPages();
        self::assertGreaterThan(20, \count($paths), 'The router\'s admin pages, not a list kept by hand.');

        foreach (['member', 'editor'] as $who) {
            $this->signIn($who);
            $refused = 0;

            foreach ($paths as $path) {
                $page = $this->client->request('GET', $path);

                if (403 !== $this->client->getResponse()->getStatusCode()) {
                    continue;
                }

                ++$refused;
                self::assertCount(1, $page->filter('.refused h1'), \sprintf('%s, as %s: the admin\'s refusal page.', $path, $who));
                self::assertStringNotContainsStringIgnoringCase('try again', $page->filter('main')->text(), \sprintf('%s, as %s.', $path, $who));
                self::assertGreaterThan(0, $page->filter('.refused a.q-btn')->count(), \sprintf('%s, as %s: a way on.', $path, $who));
            }

            self::assertGreaterThan(0, $refused, \sprintf('Some pages refuse a %s.', $who));
        }
    }

    public function testTheRolesThatCanGiveAnAbility(): void
    {
        $delegation = $this->service(Delegation::class);

        self::assertSame(['admin'], $delegation->giversOf('quire.settings.manage'));
        self::assertSame(['admin'], $delegation->giversOf('content.post.edit_any'), 'Editors have it but can\'t give roles.');
        self::assertSame([], $delegation->giversOf('quire.personal_data.manage'), 'Protected: nobody gives them out yet.');
        self::assertSame([], $delegation->giversOf('acme.unknown'));

        $this->service(Permissions::class)->grant('editor', ['quire.users.manage']);
        self::assertSame(['editor', 'admin'], $delegation->giversOf('content.post.edit_any'), 'Editors who may give roles now can.');
        self::assertSame(['admin'], $delegation->giversOf('quire.settings.manage'), 'Not what they don\'t hold themselves.');

        $this->service(Permissions::class)->grant('editor', [StrictGrants::ABILITY]);
        self::assertSame(['editor'], $delegation->giversOf('quire.personal_data.manage'), 'Without holding it.');
    }

    /**
     * @return list<string>
     */
    private function paragraphs(Crawler $page): array
    {
        return $page->filter('.refused p')->each(static fn (Crawler $p): string => trim((string) preg_replace('/\s+/', ' ', $p->text())));
    }

    /**
     * The admin's pages a GET opens, from the router: those whose only parameter is a content type get "post".
     *
     * @return list<string>
     */
    private function adminPages(): array
    {
        $paths = [];

        foreach ($this->service(RouterInterface::class)->getRouteCollection() as $route) {
            if (Routes::ADMIN !== $route->getDefault(ExtensionRouteLoader::GROUP) || ([] !== $route->getMethods() && !\in_array('GET', $route->getMethods(), true))) {
                continue;
            }

            $path = str_replace('{type}', 'post', $route->getPath());

            if (!str_contains($path, '{')) {
                $paths[] = $path;
            }
        }

        return $paths;
    }
}
