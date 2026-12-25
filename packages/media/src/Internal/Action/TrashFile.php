<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Action;

use Quire\Action\ActionDefinition;
use Quire\Action\ActionInterface;
use Quire\Action\Arguments;
use Quire\Action\CommandLine;
use Quire\Action\Parameter;
use Quire\Action\ParameterType;
use Quire\Media\Internal\Library\Library;
use Quire\Media\Internal\Library\LibraryFile;
use Quire\User\CurrentUser;

/**
 * "quire-media.trash": move a file of the library to its trash, unless something uses it.
 *
 * @internal
 */
final readonly class TrashFile implements ActionInterface
{
    public function __construct(
        private Library $library,
        private Refusals $refusals,
        private CurrentUser $users,
    ) {
    }

    public function definition(): ActionDefinition
    {
        return new ActionDefinition('Delete a file from the library', [
            new Parameter('file', ParameterType::Text, 'File'),
        ], command: 'quire:media:trash');
    }

    public function denied(Arguments $arguments): ?string
    {
        return $this->refusals->denied(Library::ABILITY);
    }

    public function run(Arguments $arguments): LibraryFile
    {
        return $this->refusals->explained(fn (): LibraryFile => $this->library->trash($arguments->string('file'), $this->users->get()?->id));
    }

    public function commandLine(Arguments $arguments): string
    {
        return CommandLine::of('quire:media:trash', [$arguments->string('file')]);
    }
}
