<?php

declare(strict_types=1);

namespace Quire\Forms\Internal;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The token a rendered form carries instead of a session: when, for which form, signed with the
 * application's secret, and spent when it's sent. A page with a form so sets no cookie, and a form sent
 * too soon (a script), too late, twice, or for another form isn't taken.
 *
 * @internal
 */
final readonly class RenderToken
{
    /** A person takes at least this long to fill in a form */
    public const int MIN_SECONDS = 3;

    public const int MAX_SECONDS = 86_400;

    public function __construct(
        private ClockInterface $clock,
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $spent,
        #[Autowire(param: 'kernel.secret')]
        private string $secret,
    ) {
    }

    /**
     * @param string $target What else the form is bound to, e.g. the file it delivers ("" for none)
     */
    public function issue(string $form, string $target = ''): string
    {
        $time = (string) $this->clock->now()->getTimestamp();
        $nonce = bin2hex(random_bytes(16));

        return $time.'.'.$nonce.'.'.$this->mac($form, $time, $nonce, $target);
    }

    /**
     * Whether the token is this form's (and target's), from long enough ago, and not sent before; spends
     * it if so.
     */
    public function spend(string $form, string $token, string $target = ''): bool
    {
        if (1 !== preg_match('/^(\d{1,12})\.([0-9a-f]{32})\.([0-9a-f]{64})$/D', $token, $parts)) {
            return false;
        }

        [, $time, $nonce, $mac] = $parts;
        $age = $this->clock->now()->getTimestamp() - (int) $time;

        if (!hash_equals($this->mac($form, $time, $nonce, $target), $mac) || $age < self::MIN_SECONDS || $age > self::MAX_SECONDS) {
            return false;
        }

        $item = $this->spent->getItem('quire_forms_token_'.$nonce);

        if ($item->isHit()) {
            return false;
        }

        $this->spent->save($item->set(true)->expiresAfter(self::MAX_SECONDS + 60));

        return true;
    }

    private function mac(string $form, string $time, string $nonce, string $target): string
    {
        return hash_hmac('sha256', 'quire-forms|'.$form.'|'.$time.'|'.$nonce.'|'.$target, $this->secret);
    }
}
