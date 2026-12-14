<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal\Admin;

use Quire\Admin\Site\SiteStatement;
use Quire\Admin\Site\SiteStatementsInterface;
use Quire\Permission\StrictGrants;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * That nobody can manage the newsletter: its permission is protected, so it comes with no role.
 *
 * @internal
 */
final readonly class ManagersStatement implements SiteStatementsInterface
{
    public function __construct(
        private StrictGrants $grants,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
    ) {
    }

    public function statements(): iterable
    {
        $reach = $this->grants->reach(NewsletterController::ABILITY);

        // People of the host application may have it: they aren't known here
        if ($reach['people'] > 0 || $reach['mapped']) {
            return;
        }

        yield new SiteStatement('quire-newsletter.managers', SiteStatement::LOCKED, $this->trans('**Nobody can manage the newsletter yet.**'), $this->trans('It\'s a protected permission: even admins need it given to them.'), [
            'label' => $this->trans('See how to get it'),
            'url' => $this->urls->generate(NewsletterController::ROUTE),
        ]);
    }

    private function trans(string $text): string
    {
        return $this->translator->trans($text, [], 'quire-newsletter');
    }
}
