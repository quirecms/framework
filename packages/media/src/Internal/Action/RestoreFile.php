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

/**
 * "quire-media.restore": bring a file back from the library's trash.
 *
 * @internal
 */
final readonly class RestoreFile implements ActionInterface
{
    public function __construct(
        private Library $library,
        private Refusals $refusals,
    ) {
    }

    public function definition(): ActionDefinition
    {
        return new ActionDefinition('Restore a file of the library', [
            new Parameter('file', ParameterType::Text, 'File'),
        ], command: 'quire:media:restore');
    }

    public function denied(Arguments $arguments): ?string
    {
        return $this->refusals->denied(Library::ABILITY);
    }

    public function run(Arguments $arguments): LibraryFile
    {
        return $this->refusals->explained(fn (): LibraryFile => $this->library->restore($arguments->string('file')));
    }

    public function commandLine(Arguments $arguments): string
    {
        return CommandLine::of('quire:media:restore', [$arguments->string('file')]);
    }
}
