<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Admin;

use Quire\Action\Actions;
use Quire\Action\Exception\ActionDeniedException;
use Quire\Audit\AuditEntry;
use Quire\Audit\AuditLog;
use Quire\Content\File\FileUse;
use Quire\Content\File\ReplacedFile;
use Quire\Media\Internal\Action\ActionRefusedException;
use Quire\Media\Internal\Library\AddedImages;
use Quire\Media\Internal\Library\AltTexts;
use Quire\Media\Internal\Library\BrowseRule;
use Quire\Media\Internal\Library\ExistingImages;
use Quire\Media\Internal\Library\Library;
use Quire\Media\Internal\Library\LibraryFile;
use Quire\Media\Internal\Library\LibraryFiles;
use Quire\Media\Internal\Library\LibraryFilter;
use Quire\Media\Internal\Library\LibraryList;
use Quire\Media\Internal\Library\Usage;
use Quire\Media\Internal\UploadLimit;
use Quire\Media\Internal\UploadRefusedException;
use Quire\Media\Internal\Uploads;
use Quire\Media\MediaSettings;
use Quire\Permission\Access;
use Quire\Settings\Settings;
use Quire\User\CurrentUser;
use Quire\User\UserRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Media: the library's files, one of them with its details beside the others. Choosing a file is a link and
 * every change a form post, so all of it works without a script. What a file's deletion or replacement would
 * do comes from the content at that moment, and the actions decide again when it's done.
 *
 * @internal
 */
final readonly class LibraryController
{
    public const string ROUTE = 'quire_media_library';

    public const string CSRF_TOKEN = 'quire_media_library';

    /** The most files of one form; PHP may take fewer */
    private const int FILES = 20;

    public function __construct(
        private LibraryList $list,
        private LibraryFiles $files,
        private Library $library,
        private ExistingImages $existing,
        private Usage $usage,
        private AltTexts $altTexts,
        private Cards $cards,
        private Uploads $uploads,
        private UploadLimit $limit,
        private Actions $actions,
        private AuditLog $log,
        private Access $access,
        private Security $security,
        private CurrentUser $users,
        private UserRepository $people,
        private Settings $settings,
        private CsrfTokenManagerInterface $csrf,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private Environment $twig,
    ) {
    }

    public function index(Request $request): Response
    {
        $this->assertMayBrowse();
        $manages = $this->manages();
        $filter = LibraryFilter::tryFrom($request->query->getString('show')) ?? LibraryFilter::All;

        if (LibraryFilter::Trash === $filter && !$manages) {
            $filter = LibraryFilter::All;
        }

        $search = trim($request->query->getString('q'));
        $page = $this->list->page($filter, $search, $request->query->getInt('page', 1));
        // A file that the filter hides isn't shown beside it, so nothing is ever done to a hidden file
        $chosen = $page->files[$request->query->getString('file')] ?? array_first($page->files);
        $asks = $manages && $chosen instanceof LibraryFile && $request->query->getString('file') === $chosen->id ? $request->query->getString('ask') : '';

        $cards = $this->cards->of($page->files);
        // Whether the person may edit each of the items is asked, so only where Media opens
        $opens = [] === $request->query->all();

        return new Response($this->twig->render('@quire_media/admin/library.html.twig', [
            'state' => $this->state($filter, $search, $page->page),
            'filters' => array_filter(LibraryFilter::cases(), static fn (LibraryFilter $case): bool => $manages || LibraryFilter::Trash !== $case),
            'counts' => $this->list->counts(),
            'page' => $page,
            'cards' => $cards,
            'chosen' => $chosen instanceof LibraryFile ? $this->details($chosen, $cards[$chosen->id]) : null,
            'asks_deletion' => 'delete' === $asks,
            'asks_clearing' => $manages && $request->query->getBoolean('clear'),
            'manages' => $manages,
            'at_once' => self::atOnce(),
            'existing' => $manages && $opens ? $this->existing->count() : 0,
            'limit' => intdiv($this->uploads->libraryLimit(), 1_048_576),
            'trash_days' => $this->settings->getInt(MediaSettings::TRASH_DAYS),
        ]));
    }

    /**
     * Takes files into the library itself. Each is stored on its own, so one that's refused doesn't lose the others.
     */
    public function upload(Request $request): RedirectResponse
    {
        $this->assertMayBrowse();

        if (0 === $request->request->count() && 0 === $request->files->count() && $request->server->getInt('CONTENT_LENGTH') > 0) {
            $this->flash($request, 'error', $this->trans('The files were larger than the server accepts ({size}), so none was uploaded. Choose smaller files, or fewer at a time.', ['size' => \ini_get('post_max_size')]));

            return $this->to(LibraryFilter::All);
        }

        $this->assertToken($request);
        $sent = array_values(array_filter($request->files->all('files'), static fn (mixed $file): bool => $file instanceof UploadedFile && \UPLOAD_ERR_NO_FILE !== $file->getError()));

        if ([] === $sent) {
            $this->flash($request, 'error', $this->trans('Choose a file first.'));

            return $this->to(LibraryFilter::All);
        }

        $userId = $this->users->get()?->id;
        $shown = null;
        $new = [];

        // PHP drops what's beyond its own limit without a trace, so this is all that's known here
        if (\count($sent) >= self::atOnce()) {
            $this->flash($request, 'warning', $this->trans('{count} files are taken at a time. If you chose more, upload the others now.', ['count' => self::atOnce()]));
        }

        foreach (\array_slice($sent, 0, self::atOnce()) as $file) {
            if (!$this->limit->accepts($userId)) {
                $this->flash($request, 'error', $this->trans('You\'ve uploaded many files in the last hour. Try again later.'));

                break;
            }

            try {
                ['file' => $added, 'new' => $isNew] = $this->library->addUpload($this->uploads->storeForLibrary($file, $userId), $userId);
            } catch (UploadRefusedException $e) {
                $this->flash($request, 'error', $this->trans('“{file}”: {problem}', ['file' => $file->getClientOriginalName(), 'problem' => $this->trans($e->getMessage(), $e->parameters)]));

                continue;
            }

            if ($added->isTrashed()) {
                $this->flash($request, 'error', $this->trans('This file is in the library\'s trash as “{file}”. Whoever manages the library can restore it.', ['file' => $added->name]));

                continue;
            }

            $shown = $added->id;

            if ($isNew) {
                $new[] = $added->name;
            } else {
                $this->flash($request, 'success', $this->trans('This file is already in the library as “{file}”.', ['file' => $added->name]));
            }
        }

        if ([] !== $new) {
            $this->flash($request, 'success', 1 === \count($new) ? $this->trans('“{file}” is in the library.', ['file' => $new[0]]) : $this->trans('{count} files are in the library.', ['count' => \count($new)]));
        }

        // Newest first, so it's there; one that was in the library before is found by its name
        $known = [] === $new && null !== $shown ? $this->files->find($shown) : null;

        return $this->to(LibraryFilter::All, $shown, $known instanceof LibraryFile ? $known->name : '');
    }

    /**
     * One change to a file, as the form's "do" says.
     */
    public function change(Request $request, string $id): RedirectResponse
    {
        $this->assertMayBrowse();
        $this->assertToken($request);
        $file = $this->files->find($id) ?? throw new NotFoundHttpException('There\'s no such file in the library.');
        $filter = LibraryFilter::tryFrom($request->request->getString('show')) ?? LibraryFilter::All;
        $search = $request->request->getString('q');
        $page = max(1, $request->request->getInt('page', 1));

        try {
            switch ($request->request->getString('do')) {
                case 'describe':
                    return $this->describe($request, $file, $filter, $search, $page);
                case 'trash':
                    $this->run('quire-media.trash', ['file' => $id]);
                    $this->offerRestore($request, $file);

                    return $this->to($filter, null, $search, $page);
                case 'restore':
                    $this->run('quire-media.restore', ['file' => $id]);
                    $this->flash($request, 'success', $this->trans('“{file}” is back in the library.', ['file' => $file->name]));

                    return $this->to(LibraryFilter::All, $id, $file->name);
                default:
                    throw new NotFoundHttpException('The library doesn\'t do that.');
            }
        } catch (ActionRefusedException $e) {
            $this->flash($request, 'error', $e->getMessage());

            return $this->to($filter, $id, $search, $page);
        }
    }

    /**
     * Choosing the file to put in every place that uses this one, then what that does, then doing it.
     */
    public function replace(Request $request, string $id): Response
    {
        $this->access->require(Library::ABILITY, $this->trans('Managing the library takes the right to; ask an admin.'));
        $file = $this->files->find($id);

        if (!$file instanceof LibraryFile || $file->isTrashed()) {
            throw new NotFoundHttpException('There\'s no such file in the library.');
        }

        if ($request->isMethod('POST')) {
            $this->assertToken($request);

            return $this->replaceWith($request, $file, $request->request->getString('with'));
        }

        $search = trim($request->query->getString('q'));
        $with = $this->files->find($request->query->getString('with'));

        if ($with instanceof LibraryFile && $with->id !== $file->id && !$with->isTrashed()) {
            return new Response($this->twig->render('@quire_media/admin/replace.html.twig', [
                'file' => $this->cards->of([$file->id => $file], counted: false)[$file->id],
                'with' => $this->cards->of([$with->id => $with], counted: false)[$with->id],
                'effect' => $this->usage->replacing($file, $with),
                'q' => $search,
                'page' => null,
                'cards' => [],
            ]));
        }

        if ($with instanceof LibraryFile && $with->isTrashed()) {
            $this->flash($request, 'error', $this->trans('“{file}” isn\'t in the library any more. Choose another file.', ['file' => $with->name]));
        }

        // An image can't take a PDF's place, nor the other way round
        $page = $this->list->page(null === $file->width ? LibraryFilter::Pdfs : LibraryFilter::Images, $search, $request->query->getInt('page', 1), except: $file->id);

        return new Response($this->twig->render('@quire_media/admin/replace.html.twig', [
            'file' => $this->cards->of([$file->id => $file], counted: false)[$file->id],
            'with' => null,
            'effect' => null,
            'q' => $search,
            'page' => $page,
            'cards' => $this->cards->of($page->files),
        ]));
    }

    /**
     * Adds the images that are only on their own items.
     */
    public function addExisting(Request $request): RedirectResponse
    {
        $this->assertMayBrowse();
        $this->assertToken($request);
        $result = $this->run('quire-media.add_existing', []);
        \assert($result instanceof AddedImages);
        $this->flash($request, 'success', $this->trans('{count, plural, =0 {No images were added.} one {# image is in the library now.} other {# images are in the library now.}}', ['count' => $result->added]));

        return $this->to(LibraryFilter::All);
    }

    /**
     * Brings back a file the person just deleted.
     */
    public function undo(Request $request): RedirectResponse
    {
        $this->assertMayBrowse();
        $this->assertToken($request);
        $entry = $this->log->get($request->request->getString('entry'));
        $actorId = $this->users->get()?->id;

        if (!$entry instanceof AuditEntry || 'quire-media.file_trashed' !== $entry->action || null === $entry->subjectId || null === $actorId || $actorId !== $entry->actorId) {
            throw new AccessDeniedHttpException('Only your own deletion of a file is undone here.');
        }

        try {
            $file = $this->run('quire-media.restore', ['file' => $entry->subjectId]);
            \assert($file instanceof LibraryFile);
            $this->flash($request, 'success', $this->trans('“{file}” is back in the library.', ['file' => $file->name]));

            return $this->to(LibraryFilter::All, $file->id, $file->name);
        } catch (ActionRefusedException $e) {
            $this->flash($request, 'error', $e->getMessage());

            return $this->to(LibraryFilter::All);
        }
    }

    private function describe(Request $request, LibraryFile $file, LibraryFilter $filter, string $search, int $page): RedirectResponse
    {
        $texts = [];

        foreach ($request->request->all('alt') as $language => $text) {
            if (\is_string($text) && trim($text) !== ($file->alt[$language] ?? '')) {
                $texts[$language] = trim($text);
            }
        }

        if (!$request->request->getBoolean('clear')) {
            $relying = [];

            foreach (array_keys($texts, '', true) as $language) {
                $relying = [...$relying, ...array_map(static fn (FileUse $use): string => $use->contentId, $this->altTexts->relyingOn($file->id, $language))];
            }

            // Before anything is saved: how many places would lose their text
            if ([] !== $relying) {
                $this->flash($request, 'error', $this->trans('{count, plural, one {# place shows this text and would have none.} other {# places show this text and would have none.}} Nothing was saved. To remove it anyway, empty it again and tick “Remove it anyway”.', ['count' => \count(array_unique($relying))]));

                return $this->to($filter, $file->id, $search, $page, ['clear' => 1]);
            }
        }

        foreach ($texts as $language => $text) {
            $this->run('quire-media.describe', ['file' => $file->id, 'language' => $language, 'alt' => $text]);
        }

        $name = trim($request->request->getString('name'));

        if ('' !== $name && $name !== $file->name) {
            $this->run('quire-media.describe', ['file' => $file->id, 'name' => $name]);

            // What was searched for may not find it any more
            if ('' !== $search) {
                [$search, $page] = [$name, 1];
            }
        }

        $this->flash($request, 'success', $this->trans('Saved.'));

        return $this->to($filter, $file->id, $search, $page);
    }

    private function replaceWith(Request $request, LibraryFile $file, string $with): RedirectResponse
    {
        $new = $this->files->find($with);

        if (!$new instanceof LibraryFile) {
            $this->flash($request, 'error', $this->trans('Choose a file first.'));

            return new RedirectResponse($this->urls->generate('quire_media_library_replace', ['id' => $file->id]), Response::HTTP_SEE_OTHER);
        }

        try {
            $replaced = $this->run('quire-media.replace', ['file' => $file->id, 'with' => $with]);
            \assert($replaced instanceof ReplacedFile);
        } catch (ActionRefusedException $e) {
            $this->flash($request, 'error', $e->getMessage());

            return new RedirectResponse($this->urls->generate('quire_media_library_replace', ['id' => $file->id, ...$new->isTrashed() ? [] : ['with' => $new->id]]), Response::HTTP_SEE_OTHER);
        }

        $this->flash($request, 'success', $this->trans('{count, plural, =0 {No place used “{old}”, so nothing changed.} one {# place now uses “{file}”.} other {# places now use “{file}”.}}', ['count' => self::items($replaced->places), 'file' => $new->name, 'old' => $file->name]));

        if ([] !== $replaced->inTrash) {
            $this->flash($request, 'warning', $this->trans('{count, plural, one {# item in the trash still uses} other {# items in the trash still use}} “{file}”, so it can\'t be deleted yet.', ['count' => self::items($replaced->inTrash), 'file' => $file->name]));
        }

        if ([] !== $replaced->backInReview) {
            $this->flash($request, 'warning', $this->trans('{count, plural, one {# approved change waits} other {# approved changes wait}} for a review again.', ['count' => \count($replaced->backInReview)]));
        }

        return $this->to(LibraryFilter::All, $new->id, $new->name);
    }

    private static function atOnce(): int
    {
        return min(self::FILES, max(1, (int) \ini_get('max_file_uploads')));
    }

    /**
     * @param list<FileUse> $places
     */
    private static function items(array $places): int
    {
        return \count(array_unique(array_map(static fn (FileUse $place): string => $place->contentId, $places)));
    }

    /**
     * @param array<string, mixed> $card As the grid shows it
     *
     * @return array<string, mixed>
     */
    private function details(LibraryFile $file, array $card): array
    {
        $isImage = null !== $file->width;
        $locale = $this->settings->getString('site.locale');

        return [
            'card' => $card,
            'file' => $file,
            'by' => null === $file->addedBy ? null : $this->people->find($file->addedBy)?->displayName,
            'uses' => $this->usage->of($file),
            'languages' => $isImage ? array_values(array_unique([$locale, ...$this->usage->languages($file), ...array_keys($file->alt)])) : [],
        ];
    }

    /**
     * @param array<string, int|string> $more
     */
    private function to(LibraryFilter $filter, ?string $file = null, string $search = '', int $page = 1, array $more = []): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate(self::ROUTE, [...$this->state($filter, $search, $page), ...null === $file ? [] : ['file' => $file], ...$more]).(null === $file ? '' : '#media-file'), Response::HTTP_SEE_OTHER);
    }

    /**
     * What the list shows, as its address says it.
     *
     * @return array<string, int|string>
     */
    private function state(LibraryFilter $filter, string $search, int $page): array
    {
        return [
            ...LibraryFilter::All === $filter ? [] : ['show' => $filter->value],
            ...'' === $search ? [] : ['q' => $search],
            ...$page > 1 ? ['page' => $page] : [],
        ];
    }

    private function offerRestore(Request $request, LibraryFile $file): void
    {
        $done = $this->trans('“{file}” is in the trash.', ['file' => $file->name]);
        $entry = array_find(array_reverse($this->log->recordedNow()), static fn (AuditEntry $entry): bool => 'quire-media.file_trashed' === $entry->action && $file->id === $entry->subjectId);

        $entry instanceof AuditEntry
            ? $this->flash($request, 'undo', ['text' => $done, 'entry' => $entry->id, 'then' => 'undo', 'route' => 'quire_media_library_undo', 'token' => self::CSRF_TOKEN])
            : $this->flash($request, 'success', $done);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function run(string $action, array $arguments): ?object
    {
        try {
            return $this->actions->run($action, $arguments);
        } catch (ActionDeniedException $e) {
            throw new AccessDeniedHttpException($this->trans('Managing the library takes the right to; ask an admin.'), $e);
        }
    }

    private function manages(): bool
    {
        return $this->security->isGranted(Library::ABILITY);
    }

    private function assertMayBrowse(): void
    {
        $this->access->require(BrowseRule::ABILITY, $this->trans('The library is for those who may edit content.'));
    }

    private function assertToken(Request $request): void
    {
        if (!$this->csrf->isTokenValid(new CsrfToken(self::CSRF_TOKEN, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('The form expired. Reload the page and try again.');
        }
    }

    private function flash(Request $request, string $type, mixed $message): void
    {
        $session = $request->getSession();
        \assert($session instanceof FlashBagAwareSessionInterface);
        $session->getFlashBag()->add($type, $message);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function trans(string $text, array $parameters = []): string
    {
        return $this->translator->trans($text, $parameters, 'quire-media');
    }
}
