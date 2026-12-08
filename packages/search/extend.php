<?php

declare(strict_types=1);

use Quire\Extend;
use Quire\Search\Internal\Head\SearchPageRobots;
use Quire\Search\Internal\Http\SearchController;

/*
 * Site search: /search, over the published items visitors may see, ranked by PostgreSQL's full-text
 * search, with filters by kind (Search\Extend\Search, or one per searchable content type).
 */
return [
    new Extend\Services()
        ->autoload('Quire\\Search\\', __DIR__.'/src', exclude: [
            __DIR__.'/src/Extend/',
        ]),

    new Extend\Views()
        ->namespace('quire_search', __DIR__.'/templates'),

    new Extend\Routes()
        ->get('/search', SearchController::ROUTE, SearchController::class),

    new Extend\Head()
        ->contributor(SearchPageRobots::class),
];
