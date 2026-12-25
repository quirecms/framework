<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Action;

use Quire\Content\Exception\ContentConflictException;
use Quire\Content\File\Exception\FileInUseElsewhereException;
use Quire\Content\File\Exception\FileNotReplacedException;
use Quire\Content\File\FileUse;
use Quire\Content\File\ReplaceObstacle;
use Quire\Media\Internal\Library\FileInUseException;
use Quire\Media\Internal\Library\LibraryRefusedException;
use Quire\Media\Internal\Library\Places;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Says why something can't be done with the library, in the person's language and with the titles of only
 * those items they may open; and who may manage it.
 *
 * @internal
 */
final readonly class Refusals
{
    public function __construct(
        private AuthorizationCheckerInterface $authorization,
        private Places $places,
        private TranslatorInterface $translator,
    ) {
    }

    public function denied(string $ability): ?string
    {
        return $this->authorization->isGranted($ability) ? null : 'Managing the library takes the right to; ask an admin.';
    }

    /**
     * @template T
     *
     * @param \Closure(): T $operation
     * @param bool          $operator  Whether it's for the console, which may see every title
     *
     * @return T
     *
     * @throws ActionRefusedException
     * @throws \Exception             Anything else the operation throws
     */
    public function explained(\Closure $operation, bool $operator = false): mixed
    {
        try {
            return $operation();
        } catch (LibraryRefusedException $e) {
            throw new ActionRefusedException($this->translator->trans($e->getMessage(), $e->parameters, 'quire-media'), previous: $e);
        } catch (FileInUseException $e) {
            throw new ActionRefusedException($this->translator->trans('“{file}” is in use: {places}. Replace it there, or remove it, then delete it.', ['file' => $e->inUse->name, 'places' => $this->places->named(array_map(static fn (FileUse $use): string => $use->contentId, $e->uses), $operator)], 'quire-media'), previous: $e);
        } catch (FileNotReplacedException $e) {
            throw new ActionRefusedException($this->notReplaced($e, $operator), previous: $e);
        } catch (FileInUseElsewhereException|ContentConflictException $e) {
            throw new ActionRefusedException($this->translator->trans('This file is being used in new places right now. Try again.', [], 'quire-media'), previous: $e);
        }
    }

    private function notReplaced(FileNotReplacedException $e, bool $operator): string
    {
        if ([] === $e->obstacles) {
            return $this->translator->trans('The file is used in too many places to replace it in all of them at once.', [], 'quire-media');
        }

        $byKind = [];

        foreach ($e->obstacles as $obstacle) {
            $byKind[$obstacle->kind][] = $obstacle->contentId;
        }

        $sentences = [$this->translator->trans('Nothing was replaced.', [], 'quire-media')];

        foreach ($byKind as $kind => $ids) {
            $sentences[] = $this->translator->trans(match ($kind) {
                ReplaceObstacle::ACCESS => 'You may not change: {places}.',
                ReplaceObstacle::FIELD => 'The field doesn\'t take the new file: {places}.',
                ReplaceObstacle::LOCKED => 'Can\'t be changed from here: {places}.',
                ReplaceObstacle::INVALID => 'Would no longer pass the checks, e.g. because the new image has no alt text: {places}.',
                ReplaceObstacle::ADDRESS => 'Has the old file\'s address in its text, so change it there first: {places}.',
            }, ['places' => $this->places->named($ids, $operator)], 'quire-media');
        }

        return implode(' ', $sentences);
    }
}
