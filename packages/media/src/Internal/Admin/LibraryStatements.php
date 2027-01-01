<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Admin;

use Quire\Admin\Site\SiteStatement;
use Quire\Admin\Site\SiteStatementsInterface;
use Quire\Media\Internal\Library\LibraryFilter;
use Quire\Media\Internal\Library\LibraryList;
use Quire\Media\MediaSettings;
use Quire\Settings\Settings;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What's in the library, on the page with Media's settings.
 *
 * @internal
 */
final readonly class LibraryStatements implements SiteStatementsInterface
{
    public function __construct(
        private LibraryList $list,
        private Settings $settings,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
    ) {
    }

    public function statements(): iterable
    {
        ['all' => $all, 'trash' => $trash] = $this->list->counts();

        yield new SiteStatement('quire-media.library', SiteStatement::OK, $this->trans('The library has **{count, plural, =0 {no files} one {# file} other {# files}}**.', ['count' => $all]), action: [
            'label' => $this->trans('Open the library'),
            'url' => $this->urls->generate(LibraryController::ROUTE),
        ]);

        if ($trash > 0) {
            yield new SiteStatement('quire-media.trash', SiteStatement::OK, $this->trans('**{count, plural, one {# file} other {# files}}** in the trash. Each is deleted for good {days, plural, one {# day} other {# days}} after it was put there.', ['count' => $trash, 'days' => $this->settings->getInt(MediaSettings::TRASH_DAYS)]), action: [
                'label' => $this->trans('See the trash'),
                'url' => $this->urls->generate(LibraryController::ROUTE, ['show' => LibraryFilter::Trash->value]),
            ]);
        }
    }

    /**
     * @param array<string, int> $parameters
     */
    private function trans(string $text, array $parameters = []): string
    {
        return $this->translator->trans($text, $parameters, 'quire-media');
    }
}
