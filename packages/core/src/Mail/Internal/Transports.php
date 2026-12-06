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

    /**
     * @param list<string> $transports
     */
    public function __construct(
        #[Autowire(param: self::PARAMETER)]
        private array $transports = [],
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
