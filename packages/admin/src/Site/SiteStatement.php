<?php

declare(strict_types=1);

namespace Quire\Admin\Site;

/**
 * A line of "Your site right now", on the Site section's first page: what's the case now, worked out when it's
 * asked, and at most one thing to do about it.
 *
 * The text and the detail are plain, except that what they're about can be marked with double asterisks, as in
 * {@see \Quire\Admin\Dashboard\InboxItem}.
 *
 * @internal Until something outside Quire's own packages needs it
 */
final readonly class SiteStatement
{
    /** Something is wrong, or soon will be: these come first */
    public const string ATTENTION = 'attention';

    /** It takes a protected permission nobody has */
    public const string LOCKED = 'locked';

    /** A fact, as it should be */
    public const string OK = 'ok';

    /** A fact: something isn't in use, which is neither right nor wrong */
    public const string OFF = 'off';

    /**
     * @param string                                          $key    Unique among the statements, e.g. "quire-seo.robots"
     * @param self::ATTENTION|self::LOCKED|self::OK|self::OFF $tone
     * @param string                                          $text   A sentence, translated
     * @param string|null                                     $detail Why it matters, translated
     * @param array{label: string, url: string}|null          $action The one thing to do, translated
     */
    public function __construct(
        public string $key,
        public string $tone,
        public string $text,
        public ?string $detail = null,
        public ?array $action = null,
    ) {
    }
}
