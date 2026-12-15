<?php

declare(strict_types=1);

namespace Quire\Admin\Tests\Fixtures;

use Quire\Admin\Site\SiteStatement;
use Quire\Admin\Site\SiteStatementsInterface;

final class OneStatement implements SiteStatementsInterface
{
    public function statements(): iterable
    {
        yield new SiteStatement('acme-reviews.fine', SiteStatement::OK, 'Reviews are **open**.');
        yield new SiteStatement('acme-reviews.waiting', SiteStatement::ATTENTION, 'Reviews wait.');
    }
}
