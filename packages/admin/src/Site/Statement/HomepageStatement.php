<?php

declare(strict_types=1);

namespace Quire\Admin\Site\Statement;

use Quire\Admin\Site\SettingHomes;
use Quire\Admin\Site\SiteStatement;
use Quire\Admin\Site\SiteStatementsInterface;
use Quire\Content\Permalink\Internal\Homepage;
use Quire\Content\Permalink\Internal\HomepageTarget;
use Quire\Settings\Settings;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Whether the homepage shows what it's set to. Nothing to say while it does.
 *
 * @internal
 */
final readonly class HomepageStatement implements SiteStatementsInterface
{
    public function __construct(
        private Homepage $homepage,
        private Settings $settings,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
    ) {
    }

    public function statements(): iterable
    {
        $target = $this->homepage->target();

        if (null !== $target->problem) {
            yield $this->attention(match ($target->problem) {
                HomepageTarget::NO_LIST => '**Visitors don\'t see your homepage:** the kind of content it lists isn\'t there.',
                HomepageTarget::NO_ADDRESS => '**Visitors don\'t see your homepage:** it\'s an edition, and the whole list has no address.',
                HomepageTarget::NO_PAGE => '**Visitors don\'t see your homepage:** the page it shows isn\'t published.',
                HomepageTarget::NO_ROUTE => '**Visitors don\'t see your homepage:** the extension\'s page it shows isn\'t there.',
            }, null);
        } elseif ('edition' === $this->settings->getString('site.homepage') && 'edition' !== $target->kind) {
            yield $this->attention('**The homepage is a plain list:** the theme in use draws no edition.', 'It\'s set to be an edition of the newest content.');
        }
    }

    private function attention(string $text, ?string $detail): SiteStatement
    {
        return new SiteStatement('quire-admin.homepage', SiteStatement::ATTENTION, $this->translator->trans($text, [], 'quire-admin'), null === $detail ? null : $this->translator->trans($detail, [], 'quire-admin'), [
            'label' => $this->translator->trans('Change it', [], 'quire-admin'),
            'url' => $this->urls->generate('quire_admin_settings', ['_fragment' => SettingHomes::anchor('site.homepage')]),
        ]);
    }
}
