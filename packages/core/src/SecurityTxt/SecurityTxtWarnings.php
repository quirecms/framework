<?php

declare(strict_types=1);

namespace Quire\SecurityTxt;

use Quire\Runtime\SiteWarningsInterface;

/**
 * Tells the site report when security.txt is about to expire, has, or was never confirmed.
 *
 * @internal
 */
final readonly class SecurityTxtWarnings implements SiteWarningsInterface
{
    public function __construct(
        private SecurityTxt $securityTxt,
    ) {
    }

    public function warnings(): array
    {
        $warning = $this->securityTxt->warning();

        return null === $warning ? [] : [$warning];
    }
}
