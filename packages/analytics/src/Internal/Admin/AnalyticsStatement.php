<?php

declare(strict_types=1);

namespace Quire\Analytics\Internal\Admin;

use Quire\Admin\Site\SiteStatement;
use Quire\Admin\Site\SiteStatementsInterface;
use Quire\Analytics\Internal\Ga4Switch;
use Quire\Privacy\TestMode;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Whether visits are counted, as it's decided on the site.
 *
 * @internal
 */
final readonly class AnalyticsStatement implements SiteStatementsInterface
{
    public function __construct(
        private Ga4Switch $switch,
        private TestMode $test,
        private TranslatorInterface $translator,
    ) {
    }

    public function statements(): iterable
    {
        [$tone, $text, $detail] = match (true) {
            !$this->switch->enabled() => [SiteStatement::OFF, 'Visits **aren\'t counted**: Google Analytics is off.', 'It\'s on once it has a measurement ID.'],
            $this->test->isOn() => [SiteStatement::ATTENTION, '**Nothing is counted here**: this isn\'t the site\'s own address, or it\'s a test site.', 'On the site itself, Google Analytics counts visitors who allow it.'],
            default => [SiteStatement::OK, 'Google Analytics counts **visitors who allow it**.', null],
        };

        yield new SiteStatement('quire-analytics.ga4', $tone, $this->translator->trans($text, [], 'quire-analytics'), null === $detail ? null : $this->translator->trans($detail, [], 'quire-analytics'));
    }
}
