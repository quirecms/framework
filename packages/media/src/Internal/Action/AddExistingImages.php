<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Action;

use Quire\Action\ActionDefinition;
use Quire\Action\ActionInterface;
use Quire\Action\Arguments;
use Quire\Action\CommandLine;
use Quire\Media\Internal\Library\AddedImages;
use Quire\Media\Internal\Library\ExistingImages;
use Quire\Media\Internal\Library\Library;
use Quire\User\CurrentUser;

/**
 * "quire-media.add_existing": add the images that are only on their own items to the library. Everyone can
 * see those images already, by their address, but not whose they are: a person adds only those of items they
 * may edit. PDFs are never added this way.
 *
 * @internal
 */
final readonly class AddExistingImages implements ActionInterface
{
    public function __construct(
        private ExistingImages $images,
        private Refusals $refusals,
        private CurrentUser $users,
    ) {
    }

    public function definition(): ActionDefinition
    {
        return new ActionDefinition('Add images that are only on their own items to the library', [], command: 'quire:media:add-existing');
    }

    public function denied(Arguments $arguments): ?string
    {
        return $this->refusals->denied(Library::ABILITY);
    }

    public function run(Arguments $arguments): AddedImages
    {
        return $this->images->add($this->users->get()?->id, forPerson: true);
    }

    public function commandLine(Arguments $arguments): string
    {
        return CommandLine::of('quire:media:add-existing', []);
    }
}
