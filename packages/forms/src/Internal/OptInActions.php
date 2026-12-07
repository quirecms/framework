<?php

declare(strict_types=1);

namespace Quire\Forms\Internal;

use Psr\Log\LoggerInterface;
use Quire\Forms\MailBlock;
use Quire\Forms\OptIn;
use Quire\Forms\OptInActionInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The opt-in actions enabled extensions provide, by ID, called so that one that fails never costs the
 * submission or the form's own mail: its error is logged and dropped.
 *
 * @internal
 */
final readonly class OptInActions
{
    /**
     * @param iterable<OptInActionInterface> $actions
     */
    public function __construct(
        #[AutowireIterator(OptInActionInterface::TAG)]
        private iterable $actions,
        private LoggerInterface $logger,
    ) {
    }

    public function has(string $id): bool
    {
        return $this->get($id) instanceof OptInActionInterface;
    }

    public function optIn(string $id, OptIn $optIn): void
    {
        try {
            $this->get($id)?->optIn($optIn);
        } catch (\Throwable $e) {
            $this->logger->error('The opt-in "{action}" failed on a submission of the form "{form}": {error}', ['action' => $id, 'form' => $optIn->form, 'error' => $e::class, 'exception' => $e]);
        }
    }

    public function mailBlock(string $id, OptIn $optIn): ?MailBlock
    {
        try {
            $action = $this->get($id);

            if (!$action instanceof OptInActionInterface) {
                return null;
            }

            $action->optIn($optIn);

            return $action->mailBlock($optIn);
        } catch (\Throwable $e) {
            $this->logger->error('The opt-in "{action}" failed on a submission of the form "{form}", whose mail goes without it: {error}', ['action' => $id, 'form' => $optIn->form, 'error' => $e::class, 'exception' => $e]);

            return null;
        }
    }

    /**
     * The opt-ins ticked on a submission, by action ID: none without an address.
     *
     * @param array{id: string, form: string, values: array<string, mixed>, subject_email: ?string, definition: array<string, mixed>} $submission
     *
     * @return list<array{action: string, optIn: OptIn}>
     */
    public static function ticked(array $submission, string $versionId, bool $mailedByForm): array
    {
        $ticked = [];
        $fields = \is_array($submission['definition']['fields'] ?? null) ? $submission['definition']['fields'] : [];

        foreach ($fields as $field) {
            if (!\is_array($field) || !\is_string($field['optIn'] ?? null) || !\is_string($field['id'] ?? null) || !\is_string($field['name'] ?? null)) {
                continue;
            }

            if (null !== $submission['subject_email'] && true === ($submission['values'][$field['id']] ?? null)) {
                $ticked[] = ['action' => $field['optIn'], 'optIn' => new OptIn($submission['subject_email'], $submission['form'], $submission['id'], $versionId, $field['name'], $mailedByForm)];
            }
        }

        return $ticked;
    }

    private function get(string $id): ?OptInActionInterface
    {
        foreach ($this->actions as $action) {
            if ($action->id() === $id) {
                return $action;
            }
        }

        return null;
    }
}
