<?php

declare(strict_types=1);

use Quire\Search\Extend\Search;

/*
 * Search groups for the tests: posts in English only, and pages.
 */
return [
    new Search()
        ->group('news', 'News', types: ['post'], where: ['locale' => 'en'])
        ->group('pages', 'Pages', types: ['page']),
];
