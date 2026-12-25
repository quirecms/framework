<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Library;

use Quire\Content\Content;
use Quire\Content\ContentFiles;
use Quire\Content\Event\ContentCreated;
use Quire\Content\Event\ContentUpdated;
use Quire\Content\Event\PendingRevisionSaved;
use Quire\Content\Revision\PendingRevision;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * A file in the trash that content uses again leaves it, once the save committed.
 *
 * @internal
 */
final readonly class LibraryUseListener
{
    public function __construct(
        private ContentFiles $content,
        private Library $library,
    ) {
    }

    #[AsEventListener]
    public function onCreated(ContentCreated $event): void
    {
        $this->saved($event->content);
    }

    #[AsEventListener]
    public function onUpdated(ContentUpdated $event): void
    {
        $this->saved($event->content);
    }

    #[AsEventListener]
    public function onChangesSaved(PendingRevisionSaved $event): void
    {
        $this->saved($event->pendingRevision);
    }

    private function saved(Content|PendingRevision $source): void
    {
        $ids = $this->content->of($source);

        if ([] !== $ids) {
            $this->library->backInUse($ids);
        }
    }
}
