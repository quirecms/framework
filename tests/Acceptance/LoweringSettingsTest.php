<?php

declare(strict_types=1);

namespace App\Tests\Acceptance;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Quire\Admin\Site\SettingsForm;
use Quire\Forms\FormsSettings;
use Quire\Mail\Internal\Transports;
use Quire\Settings\SettingDefinition;
use Quire\Settings\SettingsSchema;
use Quire\Testing\AdminTestCase;
use Quire\Translation\Labels;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A setting that keeps less than before deletes something for good, so every way to it in the admin asks first
 * and says what. And what such settings say, for each number in each language.
 */
final class LoweringSettingsTest extends AdminTestCase
{
    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-forms', 'quire-privacy'];

    private const string KEPT = 'quire.audit.retention_days';

    private const string VERSIONS = 'quire.content.revisions_keep';

    public function testThePageAsksBeforeItKeepsLess(): void
    {
        $this->signIn('admin');
        $question = $this->submit(self::KEPT, '30');
        self::assertResponseStatusCodeSame(422);
        self::assertResponseHeaderSame('Quire-Dialog', 'lowering');
        self::assertSelectorTextSame('#protected-title', 'Keep less, and delete the rest?');
        self::assertSelectorTextContains('#protected-text', 'Now: for 365 days');
        self::assertSelectorTextContains('#protected-text', 'Then: for 30 days');
        self::assertSelectorTextSame('#protected-text .q-notice', 'Entries older than 30 days are deleted at the next daily clean-up and can\'t be brought back. Entries about giving or taking away protected permissions are always kept.');
        self::assertSame('/admin/settings#value-quire-audit-retention_days', $question->selectLink('Cancel')->attr('href'));
        self::assertSame(365, $this->settings()->get(self::KEPT), 'Not yet.');

        $this->client->submit($question->filter('[data-dialog]')->selectButton('Save and delete')->form());
        self::assertResponseRedirects('/admin/settings#value-quire-audit-retention_days', 303);
        self::assertSame(30, $this->settings()->get(self::KEPT));

        // Keeping more deletes nothing, and 0 is the most there is
        foreach (['60', '0'] as $more) {
            $this->submit(self::KEPT, $more);
            self::assertResponseRedirects('/admin/settings#value-quire-audit-retention_days', 303);
        }

        // So any number is less than 0
        $this->submit(self::KEPT, '9000');
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#protected-text', 'Now: forever');
        self::assertSame(0, $this->settings()->get(self::KEPT));
    }

    public function testItAsksAgainWhenEitherValueIsAnotherByThen(): void
    {
        $this->signIn('admin');
        $question = $this->submit(self::KEPT, '30');
        $form = $question->filter('[data-dialog]')->selectButton('Save and delete')->form();

        // Someone else changed it meanwhile
        $this->settings()->set(self::KEPT, 700);
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#protected-text', 'Now: for 700 days');

        // Confirmed for 30, sent with 20
        $values = $this->client->getCrawler()->filter('[data-dialog]')->selectButton('Save and delete')->form()->getPhpValues();
        $values['settings'] = [self::KEPT => '20'];
        $this->client->request('POST', '/admin/settings/users', $values);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#protected-text', 'Then: for 20 days');
        self::assertSame(700, $this->settings()->get(self::KEPT));
    }

    public function testTheOtherSettingsOfTheFormAreSaved(): void
    {
        $this->signIn('admin');
        $page = $this->client->request('GET', '/admin/settings/content');
        $question = $this->client->submit($page->selectButton('Save settings')->form(['settings[quire.content.per_page]' => '12', 'settings['.self::VERSIONS.']' => '1']));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#protected-text', '1 other setting is saved already.');
        self::assertSelectorTextContains('#protected-text', 'Then: only its latest version');
        self::assertSame([12, 50], [$this->settings()->get('quire.content.per_page'), $this->settings()->get(self::VERSIONS)]);

        $this->client->submit($question->filter('[data-dialog]')->selectButton('Save and delete')->form());
        self::assertSame(1, $this->settings()->get(self::VERSIONS));
    }

    public function testItRepeatsOnlyWhatItAsksAbout(): void
    {
        $this->signIn('admin');
        $page = $this->client->request('GET', '/admin/settings/content');
        $question = $this->client->submit($page->selectButton('Save settings')->form(['settings[quire.content.per_page]' => '12', 'settings['.self::VERSIONS.']' => '5']));

        // Someone else changes another setting of the form while the question is open
        $this->settings()->set('quire.content.per_page', 33);
        $this->client->submit($question->filter('[data-dialog]')->selectButton('Save and delete')->form());
        self::assertResponseRedirects('/admin/settings/content', 303);
        self::assertSame([33, 5], [$this->settings()->get('quire.content.per_page'), $this->settings()->get(self::VERSIONS)]);
    }

    public function testItNeverRepeatsASecretOfTheSameForm(): void
    {
        $this->settings()->set(self::VERSIONS, 0);
        $this->signIn('admin');
        $token = $this->client->request('GET', '/admin/settings/content')->filter('form[action="/admin/settings/content"] input[name=_token]')->attr('value');

        foreach ([[], ['default' => self::VERSIONS]] as $button) {
            $this->client->request('POST', '/admin/settings/content', ['_token' => $token, 'settings' => [self::VERSIONS => '50', 'acme.api_key' => 'sk-typed-just-now'], ...$button]);
            self::assertResponseStatusCodeSame(422);
            self::assertResponseHeaderSame('Quire-Dialog', 'lowering');
            self::assertStringNotContainsString('sk-typed-just-now', (string) $this->client->getResponse()->getContent());
        }
    }

    public function testBackToTheDefaultAsks(): void
    {
        $this->settings()->set(self::VERSIONS, 0);
        $this->settings()->set('site.title', 'Tournament News');
        $this->signIn('admin');

        $page = $this->client->request('GET', '/admin/settings');
        $this->client->submit($page->filter('#edit-setting-quire-content-revisions_keep')->selectButton('Back to the default (its last 50 versions)')->form());
        self::assertResponseStatusCodeSame(422);

        // All of them at once: none changes before the answer
        $question = $this->client->submit($page->selectButton('Back to the defaults…')->form());
        self::assertResponseStatusCodeSame(422);
        self::assertSame([0, 'Tournament News'], [$this->settings()->get(self::VERSIONS), $this->settings()->get('site.title')]);
        $this->client->submit($question->filter('[data-dialog]')->selectButton('Save and delete')->form());
        self::assertResponseRedirects('/admin/settings', 303);
        self::assertSame([50, 'Quire'], [$this->settings()->get(self::VERSIONS), $this->settings()->get('site.title')]);
    }

    public function testTheIntentBarAsks(): void
    {
        $this->signIn('admin');
        $plan = $this->client->request('GET', '/admin/find?q='.rawurlencode('set keep the audit log to 10'));
        self::assertSame(['Keep the audit log: for 365 days → for 10 days.', 'Entries older than 10 days are deleted at the next daily clean-up and can\'t be brought back. Entries about giving or taking away protected permissions are always kept.'], $plan->filter('.intent-steps li')->each(static fn (Crawler $step): string => $step->text()), 'What goes for good, before anything is done.');
        $question = $this->client->submit($plan->selectButton('Do it')->form());
        self::assertResponseStatusCodeSame(422);
        self::assertSame(365, $this->settings()->get(self::KEPT));

        $this->client->submit($question->filter('[data-dialog]')->selectButton('Save and delete')->form());
        self::assertResponseStatusCodeSame(303);
        self::assertSame(10, $this->settings()->get(self::KEPT));
    }

    public function testUndoingThatItKeepsMoreAsks(): void
    {
        $this->signIn('admin');
        $this->submit(self::KEPT, '500');
        self::assertSame(500, $this->settings()->get(self::KEPT));

        $undo = $this->client->request('GET', '/admin/audit')->filter('.activity-card')->first()->selectButton('Undo')->form();
        $question = $this->client->submit($undo);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#protected-text', 'Then: for 365 days');
        self::assertSame(500, $this->settings()->get(self::KEPT));

        $this->client->submit($question->filter('[data-dialog]')->selectButton('Save and delete')->form());
        self::assertResponseRedirects('/admin/audit', 303);
        self::assertSame(365, $this->settings()->get(self::KEPT));

        // Undoing that it keeps less deletes nothing
        $this->client->submit($this->client->request('GET', '/admin/audit')->filter('.activity-card')->first()->selectButton('Undo')->form());
        self::assertResponseRedirects('/admin/audit', 303);
        self::assertSame(500, $this->settings()->get(self::KEPT));
    }

    public function testAnImportSaysItBesideTheChange(): void
    {
        $this->signIn('admin');
        $token = (string) $this->client->request('GET', '/admin/settings')->filter('.settings-move__import input[name=_token]')->attr('value');
        $plan = $this->client->request('POST', '/admin/settings/import', ['_token' => $token, 'content' => "quire.jobs.failed_retention_days: 1\nquire.content.revisions_keep: 80\n"]);

        self::assertSame(['Jobs that failed more than 1 day ago are deleted at the next daily clean-up. They can\'t be retried after that, and e-mails among them will never be sent.'], $plan->filter('tbody .q-notice')->each(static fn (Crawler $notice): string => $notice->text()));
    }

    public function testWhatCantBeSetIsRefusedInTheAdminsWords(): void
    {
        $this->signIn('admin');
        $this->submit(self::VERSIONS, '-1');
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.q-error', 'Must be a whole number, 0 or more. 0 keeps everything.');

        $this->submit('quire-privacy.log_months', '61', '/admin/privacy');
        self::assertSelectorTextContains('.q-error', 'Must be from 1 to 60.');

        $this->submit('quire.mail.from', 'News');
        self::assertSelectorTextContains('.q-error', 'Enter an e-mail address, with a name if you like');
    }

    public function testTheFormsPageSaysWhoReallyGetsTheMessages(): void
    {
        self::getContainer()->set(Transports::class, new Transports(['smtp://mail.example.com']));
        $this->signIn('admin');
        $said = fn (): string => $this->client->request('GET', '/admin/forms')->filter('.settings-card .settings-doc__text')->text();
        self::assertStringStartsWith('New messages are e-mailed to the site\'s admins', $said());
        self::assertStringNotContainsString('not set', $said());
        self::assertStringNotContainsString('still kept', $said());

        $this->settings()->set(FormsSettings::NOTIFY_TO, "office@example.com\ncup@example.com");
        self::assertStringContainsString('office@example.com, cup@example.com', $said());

        // Nobody to send to: no address set, and no admin with one
        $this->settings()->set(FormsSettings::NOTIFY_TO, '');
        $this->service(Connection::class)->executeStatement('UPDATE quire.app_user SET email = NULL');
        self::assertStringContainsString('e-mailed to no one', $said());
        self::assertStringEndsWith('. They\'re still kept here, under Forms.', $said());
    }

    public function testTheFormsPageSaysWhenTheSiteSendsNoEmail(): void
    {
        self::getContainer()->set(Transports::class, new Transports());
        $this->signIn('admin');
        $card = $this->client->request('GET', '/admin/forms')->filter('.settings-card .settings-doc__text')->text();
        self::assertStringStartsWith('This site can\'t send e-mail, so new messages are only kept here. Once it can, they go to the site\'s admins', $card);
    }

    #[DataProvider('sentences')]
    public function testEveryNumberReadsAsASentence(string $locale, string $key, int $value, string $expected): void
    {
        $this->settings()->set($key, $value);
        $translator = self::getContainer()->get('translator');
        $translator->setLocale($locale);

        $sentences = array_column($this->service(SettingsForm::class)->all(), null, 'anchor');
        $sentence = $sentences['value-'.str_replace('.', '-', $key)];
        self::assertSame($expected, $sentence['before'].'['.$sentence['shown'].']'.$sentence['close'].$sentence['after']);
    }

    /**
     * @return iterable<string, array{string, string, int, string}>
     */
    public static function sentences(): iterable
    {
        $sentences = [
            'en' => [
                self::VERSIONS => [0 => 'Each item keeps [all its versions].', 1 => 'Each item keeps [only its latest version].', 50 => 'Each item keeps [its last 50 versions].'],
                self::KEPT => [0 => 'Who did what is kept [forever].', 1 => 'Who did what is kept [for 1 day].', 29 => 'Who did what is kept [for 29 days].', 365 => 'Who did what is kept [for 365 days].'],
                'quire.storage.gc_grace_days' => [1 => 'Stored files nothing uses any more are kept [for at least 1 day].', 2 => 'Stored files nothing uses any more are kept [for at least 2 days].'],
            ],
            'de' => [
                self::VERSIONS => [0 => 'Jeder Eintrag behält [alle seine Versionen].', 1 => 'Jeder Eintrag behält [nur seine neueste Version].', 50 => 'Jeder Eintrag behält [seine letzten 50 Versionen].'],
                self::KEPT => [0 => 'Wer was getan hat, wird [für immer] behalten.', 1 => 'Wer was getan hat, wird [1 Tag] behalten.', 29 => 'Wer was getan hat, wird [29 Tage] behalten.', 365 => 'Wer was getan hat, wird [365 Tage] behalten.'],
            ],
            'mk' => [
                self::VERSIONS => [0 => 'Секоја ставка ги чува [сите свои верзии].', 1 => 'Секоја ставка ја чува [само својата последна верзија].', 21 => 'Секоја ставка ги чува [своите последни 21 верзии].', 50 => 'Секоја ставка ги чува [своите последни 50 верзии].'],
                self::KEPT => [0 => 'Кој што направил се чува [засекогаш].', 1 => 'Кој што направил се чува [1 ден].', 29 => 'Кој што направил се чува [29 дена].', 365 => 'Кој што направил се чува [365 дена].'],
            ],
        ];

        foreach ($sentences as $locale => $settings) {
            foreach ($settings as $key => $values) {
                foreach ($values as $value => $expected) {
                    yield $locale.' '.$key.' '.$value => [$locale, $key, $value, $expected];
                }
            }
        }
    }

    public function testEveryWholeSentenceMarksItsValueInEveryLanguage(): void
    {
        $translator = self::getContainer()->get('translator');
        $sentences = 0;

        foreach ($this->service(SettingsSchema::class)->all() as $definition) {
            foreach (array_filter([$definition->phrase, $definition->unlimited], static fn (?string $sentence): bool => null !== $sentence && str_contains($sentence, '[')) as $sentence) {
                foreach (['en', 'de', 'mk'] as $locale) {
                    foreach ([1, 2, 21] as $value) {
                        $said = $translator->trans($sentence, ['value' => $value], $this->domain($definition), $locale);
                        self::assertMatchesRegularExpression('/^[^\[\]]*\[[^\[\]]+\][^\[\]]*$/u', $said, $definition->key.' '.$locale);
                        ++$sentences;
                    }
                }
            }
        }

        self::assertGreaterThan(50, $sentences);
    }

    private function domain(SettingDefinition $definition): string
    {
        return Labels::domainOf($definition->owner);
    }

    /**
     * Gives the setting the value with the small form of its page.
     */
    private function submit(string $key, string $value, string $page = '/admin/settings'): Crawler
    {
        $form = $this->client->request('GET', $page)->filter('#edit-setting-'.str_replace('.', '-', $key))->selectButton('Save')->form();
        $form['settings['.$key.']'] = $value;

        return $this->client->submit($form);
    }
}
