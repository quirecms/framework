<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Admin;

use Quire\Media\FileField;
use Quire\Media\Internal\Library\BrowseRule;
use Quire\Media\Internal\Library\LibraryFilter;
use Quire\Media\Internal\Library\LibraryList;
use Quire\Permission\Access;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The library's files that match a search in the editor's file field, of the kinds the field takes. Whether
 * the field may have the one that's chosen is checked when it's saved.
 *
 * @internal
 */
final readonly class ChoicesController
{
    public const string ROUTE = 'quire_media_library_choices';

    public function __construct(
        private LibraryList $list,
        private Cards $cards,
        private Access $access,
        private TranslatorInterface $translator,
        private Environment $twig,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $this->access->require(BrowseRule::ABILITY, $this->translator->trans('The library is for those who may edit content.', [], 'quire-media'));
        $kinds = array_intersect_key(FileField::TYPES, array_flip(explode(',', $request->query->getString('kinds'))));
        $page = $this->list->page(LibraryFilter::All, trim($request->query->getString('q')), types: array_keys(array_merge(...array_values($kinds))), perPage: FileWidget::OFFERED);

        return new Response($this->twig->render('@quire_media/admin/_choices.html.twig', [
            'cards' => $this->cards->of($page->files, counted: false),
            'total' => $page->total,
        ]), headers: ['Cache-Control' => 'private, no-store']);
    }
}
