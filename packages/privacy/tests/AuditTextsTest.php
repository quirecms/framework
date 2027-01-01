<?php

declare(strict_types=1);

namespace Quire\Privacy\Tests;

use Quire\Admin\Audit\AuditEntries;
use Quire\Audit\AuditLog;
use Quire\Testing\AdminTestCase;

/**
 * An extension describes its own actions in the activity log with its own texts: "audit.<action>" in its
 * domain (its ID), never in the admin's, which only the admin's package writes. An action named after an
 * extension that isn't installed is described from the admin's texts, as core's are.
 */
final class AuditTextsTest extends AdminTestCase
{
    #[\Override]
    protected static array $extensions = ['quire-admin', 'quire-privacy'];

    public function testAnExtensionsActionsAreDescribedInItsOwnTexts(): void
    {
        $translator = self::getContainer()->get('translator');
        $texts = $translator->getCatalogue('en');
        $texts->set('audit.quire-privacy.policy_checked', 'Checked the policy of {subject}', 'quire-privacy+intl-icu');
        $texts->set('audit.quire-privacy.policy_checked', 'From the admin’s texts', 'quire-admin+intl-icu');
        $texts->set('audit.acme-shop.order_refunded', 'Refunded {subject}', 'quire-admin+intl-icu');

        $log = $this->service(AuditLog::class);
        $entries = $this->service(AuditEntries::class);
        $own = $log->record('quire-privacy.policy_checked', 'page', 'privacy', 'Privacy');
        $other = $log->record('acme-shop.order_refunded', 'acme-shop.order', '7', 'Order 7');
        self::assertNotNull($own);
        self::assertNotNull($other);

        self::assertSame('Checked the policy of Privacy', $entries->summary($own));
        self::assertSame('Refunded Order 7', $entries->summary($other), 'acme-shop isn\'t installed: the admin\'s texts.');
    }

    public function testAnActionWithoutATextSaysWhichExtensionItIsFrom(): void
    {
        $entry = $this->service(AuditLog::class)->record('quire-privacy.policy_moved', 'page', 'privacy', 'Privacy', ['on' => 'x']);
        self::assertNotNull($entry);

        $summary = $this->service(AuditEntries::class)->summary($entry);
        self::assertStringStartsWith('Changed something in ', $summary);
        self::assertStringNotContainsString('quire-privacy', $summary, 'Its title, not its ID.');
    }

    public function testAnExtensionNamesItsOwnDetails(): void
    {
        $texts = self::getContainer()->get('translator')->getCatalogue('en');
        $texts->set('audit.quire-privacy.policy_checked', 'Checked the policy of {subject}', 'quire-privacy+intl-icu');
        $texts->set('audit.detail.pages', 'Pages checked', 'quire-privacy+intl-icu');
        $entry = $this->service(AuditLog::class)->record('quire-privacy.policy_checked', 'page', 'privacy', 'Privacy', ['pages' => 3, 'reason' => 'yearly', 'run' => 'x7']);
        self::assertNotNull($entry);

        $named = [];

        foreach ($this->service(AuditEntries::class)->present([$entry], 'UTC')[0]['details'] as $detail) {
            $named[$detail['label']] = $detail['technical'];
        }

        ksort($named);
        self::assertSame(['Pages checked' => false, 'Reason' => false, 'run' => true], $named, 'Named in its own texts or as core\'s are, everyone sees it; named nowhere, it\'s a developer detail.');
    }

    public function testAnExtensionsDetailsMeanWhatItSays(): void
    {
        $texts = self::getContainer()->get('translator')->getCatalogue('en');
        $texts->set('audit.quire-privacy.policy_signed', 'Signed {document} with {ability}', 'quire-privacy+intl-icu');
        $log = $this->service(AuditLog::class);
        $entries = $this->service(AuditEntries::class);

        // Names core's entries use too, for a person, an item and a role
        foreach (['quire-privacy.policy_signed', 'acme-gone.policy_signed'] as $action) {
            foreach (['user', 'content', 'role'] as $subjectType) {
                $entry = $log->record($action, $subjectType, 'kim', 'Kim', ['document' => 'Contract.pdf', 'ability' => 'ink', 'granted' => 5, 'added' => ['vip'], 'changed' => ['terms'], 'roles' => 'two']);
                self::assertNotNull($entry);
                $shown = array_column($entries->present([$entry], 'UTC')[0]['details'], 'value', 'name');

                self::assertSame('5', $shown['granted'] ?? null, $action);
                self::assertSame('vip', $shown['added'] ?? null, $action);
                self::assertSame('terms', $shown['changed'] ?? null, $action);
                self::assertSame('ink', $shown['ability'] ?? null, $action);

                if (str_starts_with($action, 'quire-')) {
                    self::assertSame('Signed Contract.pdf with ink', $entries->summary($entry));
                }
            }
        }
    }
}
