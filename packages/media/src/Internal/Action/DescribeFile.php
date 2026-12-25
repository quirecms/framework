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
 * "quire-media.describe": rename a file of the library, or say what an image shows in one language.
 *
 * @internal
 */
final readonly class DescribeFile implements ActionInterface
{
    public function __construct(
        private Library $library,
        private Refusals $refusals,
    ) {
    }

    public function definition(): ActionDefinition
    {
        return new ActionDefinition('Describe a file of the library', [
            new Parameter('file', ParameterType::Text, 'File'),
            new Parameter('name', ParameterType::Text, 'Name', required: false),
            new Parameter('language', ParameterType::Text, 'Language of the alt text, e.g. "en"', required: false),
            new Parameter('alt', ParameterType::Value, 'What the image shows; an empty text removes it', required: false),
        ], command: 'quire:media:describe');
    }

    public function denied(Arguments $arguments): ?string
    {
        return $this->refusals->denied(Library::ABILITY);
    }

    public function run(Arguments $arguments): LibraryFile
    {
        $language = $arguments->optionalString('language');

        return $this->refusals->explained(fn (): LibraryFile => $this->library->describe(
            $arguments->string('file'),
            $arguments->optionalString('name'),
            null === $language ? [] : [$language => $arguments->optionalString('alt')],
        ));
    }

    public function commandLine(Arguments $arguments): string
    {
        return CommandLine::of('quire:media:describe', [$arguments->string('file')], [
            'name' => $arguments->optionalString('name'),
            'language' => $arguments->optionalString('language'),
            'alt' => $arguments->optionalString('alt'),
        ]);
    }
}
