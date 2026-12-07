<?php

declare(strict_types=1);

namespace Quire\Forms\Internal;

use Doctrine\DBAL\Connection;
use Quire\Forms\Internal\Delivery\Links;
use Quire\PersonalData\EmailAddress;
use Quire\PersonalData\ErasePage;
use Quire\PersonalData\ExportGroup;
use Quire\PersonalData\ExportPage;
use Quire\PersonalData\PersonalDataEraserInterface;
use Quire\PersonalData\PersonalDataExporterInterface;

/**
 * A person's form submissions, found by the address each form's subject field holds: exported under the
 * labels they were sent with, and erased whole. A submission without a subject (a form with no personal
 * fields) belongs to nobody, and is left to its retention.
 *
 * @internal
 */
final readonly class FormsData implements PersonalDataExporterInterface, PersonalDataEraserInterface
{
    public const string ID = 'quire-forms.submissions';

    private const int PAGE = 100;

    public function __construct(
        private Connection $connection,
        private Submissions $submissions,
        private Links $links,
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function label(): string
    {
        return 'Form submissions';
    }

    public function export(EmailAddress $email, int $page): ExportPage
    {
        $submissions = $this->submissions->ofSubject($email->value, self::PAGE, ($page - 1) * self::PAGE);
        $groups = [];

        foreach ($submissions as $submission) {
            $label = \is_string($submission['definition']['label'] ?? null) ? $submission['definition']['label'] : $submission['form'];
            $item = ['Form' => $label, 'Received' => $submission['created_at']];

            foreach (SubmissionRows::of($submission['definition'], $submission['values']) as $row) {
                // Two fields of one label stay apart
                $key = \array_key_exists($row['label'], $item) || '' === $row['label'] ? $row['label'].' ('.$row['id'].')' : $row['label'];
                $item[$key] = $row['value'];
            }

            foreach ($this->links->of($submission['id']) as $i => $link) {
                $item[\sprintf('Download link %d', $i + 1)] = \sprintf('sent %s, works until %s, used %d of %d times', $link['created_at'], $link['expires_at'], $link['uses'], $link['max_uses']);
            }

            $groups[$label][] = $item;
        }

        return new ExportPage(array_map(static fn (string $label, array $items): ExportGroup => new ExportGroup($label, $items), array_keys($groups), array_values($groups)), \count($submissions) < self::PAGE);
    }

    public function erase(EmailAddress $email, int $page): ErasePage
    {
        $removed = (int) $this->connection->executeStatement(
            'DELETE FROM quire.forms_submission WHERE id IN (SELECT id FROM quire.forms_submission WHERE lower(subject_email) = lower(?) LIMIT ?)',
            [$email->value, self::PAGE],
        );

        return new ErasePage($removed, done: $removed < self::PAGE);
    }
}
