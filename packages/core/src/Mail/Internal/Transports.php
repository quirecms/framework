<?php

declare(strict_types=1);

namespace Quire\Mail\Internal;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Transport\Dsn;

/**
 * Whether the site's mail transports (framework.mailer, usually MAILER_DSN) send: their DSNs hold a
 * secret, so they're only ever parsed, never shown.
 *
 * @internal
 */
final readonly class Transports
{
    /** Parameter: the DSNs of the site's mail transports, set by {@see MailTransportsPass} */
    public const string PARAMETER = 'quire.mail.transports';

    /** Parameter: the DSN of the transport for bulk email, set by {@see MailTransportsPass} */
    public const string BULK_PARAMETER = 'quire.mail.bulk_transport';

    /** Parameter: what the bulk transport is when MAILER_BULK_DSN isn't set */
    public const string NO_BULK_PARAMETER = 'quire.mail.no_bulk_transport';

    /** The bulk transport's name among framework.mailer's transports, chosen by the X-Transport header */
    public const string BULK = 'bulk';

    /** The environment variable of the bulk transport's DSN */
    public const string BULK_ENV = 'MAILER_BULK_DSN';

    /**
     * @param list<string> $transports
     */
    public function __construct(
        #[Autowire(param: self::PARAMETER)]
        private array $transports = [],
        #[Autowire(param: self::BULK_PARAMETER)]
        private ?string $bulk = null,
    ) {
    }

    /**
     * Whether a transport that sends is set: not none, and not "null://" (which drops every email).
     */
    public function configured(): bool
    {
        return array_any($this->transports, self::sends(...));
    }

    /**
     * Whether bulk email (newsletters) sends: its own transport is set, and isn't "null://". Never the
     * site's other transports.
     */
    public function bulkConfigured(): bool
    {
        return null !== $this->bulk && self::sends($this->bulk);
    }

    /**
     * Whether a transport's DSN sends, from its parsed scheme: "failover(…)" and "roundrobin(…)" do when
     * one of theirs does.
     */
    public static function sends(string $dsn): bool
    {
        $dsn = trim($dsn);

        if (1 === preg_match('/^(?:failover|roundrobin)\((.*)\)$/s', $dsn, $match)) {
            $inners = preg_split('/\s+/', trim($match[1]));

            return false !== $inners && array_any($inners, static fn (string $inner): bool => self::sends($inner));
        }

        try {
            return 'null' !== Dsn::fromString($dsn)->getScheme();
        } catch (\Throwable) {
            return false;
        }
    }
}
