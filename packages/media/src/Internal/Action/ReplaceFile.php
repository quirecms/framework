<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Action;

use Quire\Action\ActionDefinition;
use Quire\Action\ActionInterface;
use Quire\Action\Arguments;
use Quire\Action\CommandLine;
use Quire\Action\Parameter;
use Quire\Action\ParameterType;
use Quire\Content\Action\ContentAccess;
use Quire\Content\Content;
use Quire\Content\File\ReplacedFile;
use Quire\Content\Status;
use Quire\Media\Internal\Library\Library;

/**
 * "quire-media.replace": put another file of the library in every place that uses this one. It takes the
 * right to manage the library, and to change each of the items: also to publish those that visitors see.
 *
 * @internal
 */
final readonly class ReplaceFile implements ActionInterface
{
    public function __construct(
        private Library $library,
        private Refusals $refusals,
        private ContentAccess $access,
    ) {
    }

    public function definition(): ActionDefinition
    {
        return new ActionDefinition('Replace a file everywhere it\'s used', [
            new Parameter('file', ParameterType::Text, 'File'),
            new Parameter('with', ParameterType::Text, 'The file to use instead'),
        ], command: 'quire:media:replace');
    }

    public function denied(Arguments $arguments): ?string
    {
        return $this->refusals->denied(Library::ABILITY);
    }

    public function run(Arguments $arguments): ReplacedFile
    {
        return $this->refusals->explained(fn (): ReplacedFile => $this->library->replace(
            $arguments->string('file'),
            $arguments->string('with'),
            $this->access->actorId(),
            fn (Content $item): bool => $this->access->mayEdit($item)
                && (!\in_array($item->status, [Status::PUBLISHED, Status::SCHEDULED], true) || $this->access->mayPublish($item)),
        ));
    }

    public function commandLine(Arguments $arguments): string
    {
        return CommandLine::of('quire:media:replace', [$arguments->string('file'), $arguments->string('with')]);
    }
}
