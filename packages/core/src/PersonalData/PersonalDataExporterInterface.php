<?php

declare(strict_types=1);

namespace Quire\PersonalData;

/**
 * Exports the personal data a package keeps on an email address, for a person who asked what the site
 * has on them. Implementing it in a service is enough to take part.
 *
 * An export holds the person's own data only: never other people's names, addresses or details (an
 * admin's activity lists what they did and to which kind of thing, not to whom).
 *
 * @experimental Until two packages besides core take part
 */
interface PersonalDataExporterInterface
{
    /**
     * Stable ID with the owner's ID as prefix, e.g. "acme-shop.orders".
     */
    public function id(): string;

    /**
     * What it covers, for people, e.g. "Orders".
     */
    public function label(): string;

    /**
     * One page of the data, from page 1. Keep pages to around 100 rows; Quire asks for the next page
     * until one says it's the last.
     */
    public function export(EmailAddress $email, int $page): ExportPage;
}
