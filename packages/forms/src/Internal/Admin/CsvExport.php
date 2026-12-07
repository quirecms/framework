<?php

declare(strict_types=1);

namespace Quire\Forms\Internal\Admin;

use Quire\Forms\Internal\Retention;
use Quire\Forms\Internal\SubmissionRows;

/**
 * Submissions as CSV: a column for each field any version had, under its latest label, then when it was
 * received. A cell a spreadsheet would run as a formula (=, +, -, @, a tab or a carriage return first) is
 * written as text, with a ' in front: what visitors typed never runs on the owner's computer.
 *
 * @internal
 */
final class CsvExport
{
    private function __construct()
    {
    }

    /**
     * @param list<array<string, mixed>> $versions Newest first
     *
     * @return array<string, string> Labels, by field ID
     */
    public static function columns(array $versions): array
    {
        $columns = [];

        foreach ($versions as $version) {
            foreach (Retention::fields($version) as $field) {
                $columns[$field['id']] ??= \is_string($field['label'] ?? null) ? $field['label'] : $field['id'];
            }
        }

        return $columns;
    }

    /**
     * @param resource                                                                                              $out
     * @param array<string, string>                                                                                 $columns
     * @param iterable<array{id: string, values: array<string, mixed>, subject_email: ?string, created_at: string}> $submissions
     * @param string                                                                                                $received    The first column's heading
     */
    public static function write($out, array $columns, iterable $submissions, string $received): void
    {
        // For spreadsheets that read CSV as their own encoding otherwise
        fwrite($out, "\u{FEFF}");
        fputcsv($out, array_map(self::cell(...), [$received, ...array_values($columns)]), escape: '');

        foreach ($submissions as $submission) {
            $row = [$submission['created_at']];

            foreach (array_keys($columns) as $id) {
                $row[] = \array_key_exists($id, $submission['values']) ? SubmissionRows::text($submission['values'][$id]) : '';
            }

            fputcsv($out, array_map(self::cell(...), $row), escape: '');
        }
    }

    public static function cell(string $value): string
    {
        return '' !== $value && str_contains("=+-@\t\r", $value[0]) ? "'".$value : $value;
    }
}
