<?php

declare(strict_types=1);

namespace Quire\Forms\Tests;

use Psr\Clock\ClockInterface;
use Quire\Admin\Controller\SchemaController;
use Quire\Admin\Security\ConfirmGuard;
use Quire\Audit\AuditLog;
use Quire\Extend\SchemaKinds;
use Quire\Extension\Boot\OfflineBoot;
use Quire\Extension\Rebuild\AppRebuilderInterface;
use Quire\Extension\State\ExtensionStateStoreInterface;
use Quire\Forms\Internal\Admin\FormBuilderController;
use Quire\Forms\Internal\Forms;
use Quire\Forms\Internal\Submissions;
use Quire\Permission\Permissions;
use Quire\Schema\Internal\SchemaRevisions;
use Quire\Testing\ExtensionTestCase;
use Quire\Testing\TestInstallation;
use Quire\User\CurrentUser;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The form builder: for those who may change the schema, on the content type editor's field cards, with
 * what each field's values are, what they're for, how long they're kept and which one is the subject.
 * Read-only while the site is pinned (as tests run); otherwise each change is a revision.
 */
final class FormBuilderTest extends ExtensionTestCase
{
    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-fixture-pages', 'quire-forms', 'quire-fixture-forms'];

    /** @var list<string> Rebuilds asked for */
    private array $rebuilds = [];

    #[\Override]
    protected static function installedJson(): string
    {
        return TestInstallation::projectDir().'/tests/Fixtures/installed.json';
    }

    public function testOnlyThoseWhoMayChangeTheSchemaBuildForms(): void
    {
        $this->signIn('editor');
        $page = $this->client->request('GET', '/admin/forms/build/new');
        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString('Making and changing forms takes the right to change the schema.', $page->filter('.refused')->text());
        self::assertStringContainsString('It needs “', $page->filter('.refused')->text(), 'What it takes, by name.');

        $this->signIn('admin');
        $this->confirmedAgo(0);
        $crawler = $this->client->request('GET', '/admin/forms/build/new');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('pinned', $crawler->filter('.q-notice--warning')->text(), 'Read-only while pinned.');
        self::assertCount(1, $crawler->filter('fieldset[disabled]'));

        // A form of the site's code isn't changed here
        $this->client->request('GET', '/admin/forms/build/contact');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAFormIsMadeWithWhatItsFieldsKeepThenAFieldRenamedKeepingItsId(): void
    {
        $this->unpinned();
        $this->signIn('admin');
        $this->confirmedAgo(0);

        $crawler = $this->client->request('GET', '/admin/forms');
        self::assertCount(1, $crawler->filter('a[href="/admin/forms/build/new"]'));

        $this->client->request('POST', '/admin/forms/build/new', $this->enquiry());
        self::assertResponseRedirects('/admin/forms');
        self::assertCount(1, $this->rebuilds);
        $document = $this->document();
        self::assertSame(['form', 'enquiry', 'Enquiry', ['office@example.test', 'sales@example.test'], 'Thanks!', true], [$document['kind'], $document['name'], $document['label'], $document['notify'], $document['confirmation'], $document['acknowledge']]);
        $fields = $document['fields'];
        self::assertSame(['email', 'message', 'budget'], array_column($fields, 'name'), 'In the order given.');
        self::assertEquals(['category' => 'contact', 'retention_days' => 365, 'purpose' => 'To answer you'], $fields[0]['privacy'], 'In any order: JSONB orders keys.');
        self::assertTrue($fields[0]['subject'] ?? false);
        self::assertArrayNotHasKey('subject', $fields[1]);
        self::assertEquals(['category' => 'none', 'retention_days' => 90], $fields[2]['privacy'], 'Not personal: no purpose needed.');
        $email = $fields[0]['id'];

        // Not built in tests (the rebuild only records), so it's listed as made here, to change
        $crawler = $this->client->request('GET', '/admin/forms');
        self::assertCount(1, $crawler->filter('a[href="/admin/forms/build/enquiry"]'));

        $crawler = $this->client->request('GET', '/admin/forms/build/enquiry');
        self::assertResponseIsSuccessful();
        self::assertSame('0', $crawler->filter('input[name="subject"]:checked')->attr('value'), 'The subject as saved.');
        self::assertSame('none', $crawler->filter('select[name="fields[2][category]"] option[selected]')->attr('value'));
        $form = $crawler->filter('form.schema-form')->form();
        $form['fields[0][name]'] = 'address';
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/forms');

        $fields = $this->document()['fields'];
        self::assertSame([$email, 'address', ['email'], true], [$fields[0]['id'], $fields[0]['name'], $fields[0]['formerly'] ?? null, $fields[0]['subject'] ?? null], 'Renamed, not replaced, and still the subject.');
        self::assertAudited(SchemaRevisions::AUDIT_ACTION);
    }

    public function testAFormIsCheckedAsUntrustedInput(): void
    {
        $this->unpinned();
        $this->signIn('admin');
        $this->confirmedAgo(0);

        // Personal fields, but no subject; and an address that isn't one
        $post = $this->enquiry();
        unset($post['subject']);
        $post['notify'] = 'office@example.test not-an-address';
        $crawler = $this->client->request('POST', '/admin/forms/build/new', $post);
        self::assertResponseStatusCodeSame(422);
        $errors = $crawler->filter('.q-error-summary')->text();
        self::assertStringContainsString('exactly one email field as its subject', $errors);
        self::assertStringContainsString('"notify"', $errors);
        self::assertSame([], $this->rebuilds);
        self::assertSame('Enquiry', $crawler->filter('#form-label')->attr('value'), 'What was typed is kept.');

        // A personal field must say what it's for, and keeps its values 1 to 3650 days
        $post = $this->enquiry();
        $post['fields'][1]['purpose'] = '';
        $post['fields'][2]['retention_days'] = '0';
        $crawler = $this->client->request('POST', '/admin/forms/build/new', $post);
        self::assertResponseStatusCodeSame(422);
        $errors = $crawler->filter('.q-error-summary')->text();
        self::assertStringContainsString('says what its values are for', $errors);
        self::assertStringContainsString('keeps its values from 1 to 3650 days', $errors);

        // The subject is an email field
        $post = $this->enquiry();
        $post['subject'] = '1';
        $this->client->request('POST', '/admin/forms/build/new', $post);
        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->rebuilds);

        // A forged token changes nothing
        $post = $this->enquiry();
        $post['_token'] = 'forged';
        $this->client->request('POST', '/admin/forms/build/new', $post);
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->rebuilds);
    }

    public function testWhoGetsSubmissionsByMailIsChangedOnlyByThoseWhoMaySeeThem(): void
    {
        $this->unpinned();
        $this->signIn('admin');
        $this->confirmedAgo(0);
        $this->client->request('POST', '/admin/forms/build/new', $this->enquiry());
        self::assertCount(1, $this->rebuilds);

        // Someone who may change the schema but not see submissions
        $this->service(Permissions::class)->grant('editor', [SchemaController::ABILITY]);
        $this->signIn('editor');
        $this->confirmedAgo(0);
        $crawler = $this->client->request('GET', '/admin/forms/build/enquiry');
        self::assertNotNull($crawler->filter('#form-notify')->attr('readonly'), 'Read-only for them.');

        $form = $crawler->filter('form.schema-form')->form();
        $form['notify'] = "office@example.test\nsales@example.test\nme@example.test";
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('takes the right to see submissions', $this->client->getCrawler()->filter('.q-error-summary')->text());
        self::assertSame(['office@example.test', 'sales@example.test'], $this->document()['notify']);
        self::assertSame(['rebuild'], $this->rebuilds(), 'Nothing rebuilt for the refused change.');

        // The rest of the form they may change
        $crawler = $this->client->request('GET', '/admin/forms/build/enquiry');
        $form = $crawler->filter('form.schema-form')->form();
        $form['label'] = 'Enquiries';
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/forms');
        self::assertSame('Enquiries', $this->document()['label']);
    }

    public function testChangesAskTheAdminToConfirmItsThemFirst(): void
    {
        $this->unpinned();
        $this->signIn('admin');
        $this->confirmedAgo(null);

        $this->client->request('POST', '/admin/forms/build/new', $this->enquiry());
        self::assertResponseRedirects();
        self::assertStringStartsWith('/admin/confirm', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame([], $this->rebuilds);
    }

    public function testARetiredFieldsValuesAreRemovedFromItsSubmissionsOnceTheAdminTypesItsName(): void
    {
        $this->unpinned();
        $this->signIn('admin');
        $this->confirmedAgo(0);
        $this->client->request('POST', '/admin/forms/build/new', $this->enquiry());
        $crawler = $this->client->request('GET', '/admin/forms/build/enquiry');
        $form = $crawler->filter('form.schema-form')->form();
        $retired = $form['fields[2][retired]'];
        \assert($retired instanceof ChoiceFormField);
        $retired->tick();
        $this->client->submit($form);
        $document = $this->document();
        [$message, $budget] = [$document['fields'][1]['id'] ?? null, $document['fields'][2]['id'] ?? null];
        \assert(\is_string($message) && \is_string($budget));
        // A submission sent before it was retired, as the built form would have stored it
        $id = $this->service(Submissions::class)->store(Forms::definition(['name' => 'enquiry', 'label' => 'Enquiry', 'owner' => 'x', 'document' => $document['id'], 'fields' => array_map(static fn (array $field): array => array_diff_key($field, ['retired' => true]), $document['fields'])]), [$message => 'Hello', $budget => 5000], null);

        $crawler = $this->client->request('GET', '/admin/forms/build/enquiry');
        $purge = \sprintf('/admin/forms/build/enquiry/fields/%s/purge', $budget);
        self::assertCount(1, $crawler->filter(\sprintf('a[href="%s"]', $purge)));

        $crawler = $this->client->request('GET', $purge);
        self::assertStringContainsString('1 submission of “Enquiry” holds a value of it.', $crawler->filter('.q-notice--warning')->text(), 'What it deletes.');

        $this->client->submit($crawler->filter('form.settings-form')->form(['confirm' => 'message']));
        self::assertResponseStatusCodeSame(422);

        // Without a fresh confirmation that it's them, the right name removes nothing
        $crawler = $this->client->request('GET', $purge);
        $form = $crawler->filter('form.settings-form')->form(['confirm' => 'budget']);
        $revisions = $this->connection()->fetchOne('SELECT count(*) FROM quire.schema_revision');
        $this->confirmedAgo(null);
        $this->client->submit($form);
        self::assertResponseRedirects();
        self::assertStringStartsWith('/admin/confirm', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertEquals($revisions, $this->connection()->fetchOne('SELECT count(*) FROM quire.schema_revision'), 'No revision recorded.');
        $this->runJobs();
        self::assertEquals([$message => 'Hello', $budget => 5000], $this->service(Submissions::class)->find($id)['values'] ?? null, 'Both kept, in any order.');
        $this->confirmedAgo(0);

        $crawler = $this->client->request('GET', $purge);
        $this->client->submit($crawler->filter('form.settings-form')->form(['confirm' => 'budget']));
        self::assertResponseRedirects('/admin/forms');
        self::assertAudited(SchemaRevisions::PURGE_AUDIT_ACTION);

        $this->runJobs();
        self::assertSame([$message => 'Hello'], $this->service(Submissions::class)->find($id)['values'] ?? null);

        // A field in use can't be purged
        $this->client->request('GET', \sprintf('/admin/forms/build/enquiry/fields/%s/purge', $message));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.q-notice--error', 'Only a retired field');
    }

    /**
     * @internal Called by the fake rebuilder
     */
    public function rebuilt(): void
    {
        $this->rebuilds[] = 'rebuild';
    }

    /**
     * The rebuilds asked for so far, read fresh (the fake rebuilder adds to them).
     *
     * @return list<string>
     */
    private function rebuilds(): array
    {
        return $this->rebuilds;
    }

    /**
     * The builder as on a site that isn't pinned, with a rebuilder that only records.
     */
    private function unpinned(): void
    {
        $test = $this;
        $rebuilder = new readonly class($test) implements AppRebuilderInterface {
            public function __construct(private FormBuilderTest $test)
            {
            }

            public function rebuild(bool $migrate, \Closure $output): void
            {
                $this->test->rebuilt();
            }
        };
        $container = self::getContainer();
        $revisions = new SchemaRevisions($this->connection(), $this->service(ClockInterface::class), $this->service(OfflineBoot::class), $this->service(ExtensionStateStoreInterface::class), $rebuilder, $this->service(AuditLog::class), $this->service(MessageBusInterface::class), kinds: $container->getParameter(SchemaKinds::PARAMETER));
        $container->set(SchemaRevisions::class, $revisions);
        $container->set(FormBuilderController::class, new FormBuilderController(
            $revisions,
            $this->service(Submissions::class),
            $this->service(CurrentUser::class),
            $this->service(Security::class),
            $this->service(UrlGeneratorInterface::class),
            $this->service(CsrfTokenManagerInterface::class),
            $this->service(TranslatorInterface::class),
            $this->service(Environment::class),
            $this->service(ConfirmGuard::class),
            pinned: false,
        ));
    }

    /**
     * @return array{_token: string, base: string, name: string, label: string, notify: string, confirmation: string, acknowledge: string, subject: string, fields: list<array<string, string>>} The builder's values for a new enquiry form
     */
    private function enquiry(): array
    {
        return [
            '_token' => $this->csrfToken(FormBuilderController::CSRF_TOKEN),
            'base' => '',
            'name' => 'enquiry',
            'label' => 'Enquiry',
            'notify' => "office@example.test\nsales@example.test",
            'confirmation' => 'Thanks!',
            'acknowledge' => '1',
            'subject' => '0',
            'fields' => [
                ['name' => 'email', 'label' => 'Your email', 'type' => 'quire-forms.email', 'order' => '1', 'required' => '1', 'category' => 'contact', 'purpose' => 'To answer you', 'retention_days' => '365'],
                ['name' => 'message', 'label' => 'Message', 'type' => 'text', 'order' => '2', 'category' => 'identity', 'purpose' => 'To answer you', 'retention_days' => '30'],
                ['name' => 'budget', 'label' => 'Budget', 'type' => 'int', 'order' => '3', 'category' => 'none', 'purpose' => '', 'retention_days' => '90'],
                ['name' => '', 'label' => '', 'type' => 'string', 'order' => '4', 'category' => 'contact', 'purpose' => '', 'retention_days' => '30'],
            ],
        ];
    }

    /**
     * The admin's only form document.
     *
     * @return array{id: string, kind: string, name: string, label: string, notify: list<string>, confirmation: ?string, acknowledge: bool, fields: list<array<string, mixed>>}
     */
    private function document(): array
    {
        $json = $this->connection()->fetchOne("SELECT d FROM quire.schema_head h JOIN quire.schema_revision r ON r.id = h.revision_id, jsonb_array_elements(r.documents) d WHERE d ->> 'kind' = 'form'");
        \assert(\is_string($json));
        /** @var array{id: string, kind: string, name: string, label: string, notify: list<string>, confirmation: ?string, acknowledge: bool, fields: list<array<string, mixed>>} $document */
        $document = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);

        return $document;
    }
}
