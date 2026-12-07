<?php

declare(strict_types=1);

namespace Quire\PersonalData;

/**
 * Erases the personal data a package keeps on an email address, for a person who asked for it to be
 * deleted. Implementing it in a service is enough to take part.
 *
 * Quire calls it until a page says it's done. Removed rows no longer match, so erase "the first rows
 * of what's left" each time; the page number is for erasers that keep some rows.
 *
 * @experimental Until two packages besides core take part
 */
interface PersonalDataEraserInterface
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
     * Erases one page, from page 1, in a transaction of its own.
     */
    public function erase(EmailAddress $email, int $page): ErasePage;
}
