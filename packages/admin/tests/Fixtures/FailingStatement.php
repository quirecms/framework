<?php

declare(strict_types=1);

namespace Quire\Admin\Tests\Fixtures;

use Quire\Admin\Site\SiteStatement;
use Quire\Admin\Site\SiteStatementsInterface;

final class FailingStatement implements SiteStatementsInterface
{
    public function statements(): iterable
    {
        yield new SiteStatement('acme-reviews.before', SiteStatement::OK, 'Said before it failed.');

        throw new \RuntimeException('The password is hunter2.');
    }
}
