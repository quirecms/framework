# Search

`quire/search` adds a search page to the site: `/search`, over the published content visitors may see. Enable it with `bin/console quire:extension:enable quire-search`.

## The page

`/search?q=…&type=…&page=…` is a plain form and links. It works without JavaScript, and a search can be bookmarked and shared.

- **Ranking** comes from PostgreSQL's full-text search, in each item's language. Terms in the title count most, then the summary, then the text. Each result shows the passages around the terms, highlighted.
- **Filters** by kind are links with counts ("All", then each group). They are hidden when nothing is found.
- **Ten results a page**, up to 50 pages.
- **Only what the visitor may see**: drafts, scheduled and trashed items, types their role may not view, and anything an extension's visibility rule hides are never found or counted. That's why results are never cached for others (`Cache-Control: private, no-store`).
- **Search engines don't index it** (`X-Robots-Tag: noindex`, and the robots meta that `quire_head()` prints on the search page, so a theme's search template doesn't print its own).
- **Limits:** a query has at most 200 characters. One address may search 30 times a minute; past that, the page asks them to wait (status 429). Full-text search is the costliest thing a visitor can ask for.

Words are matched by their stems ("caching" finds "cache"). `"a phrase"`, `-word` (without) and `or` work as in web search engines. Nothing a visitor types is read as anything else.

## What's searched, and the filters

Only content types with the `searchable` capability are searched (core's posts and pages have it). Without more, each searchable type is a filter of its own, labeled by the type.

A site or extension declares its own filters with `Search\Extend\Search` (experimental):

```php
use Quire\Search\Extend\Search;

return [
    new Search()
        ->group('docs', 'Docs', types: ['doc'], where: ['fields.latest' => true])
        ->group('research', 'Research', types: ['paper', 'case_study']),
];
```

- A group finds its types' items, narrowed by `where`. `where` compares fields declared `filterable` (or `locale`) for equality. "All" finds what any group does, each with its own conditions: above, docs from older versions aren't found under "All" either.
- Types not in any group aren't searched.
- At most 8 groups. IDs are lowercase, and `all` is taken.
- The site report names a group's types that don't exist or aren't searchable.

## Themes

- `quire_search_url()` gives the page's address, for a header link or a search box's `action`. `quire_search_url('docs')` searches one group: a form with `<input name="q">` and `<input type="hidden" name="type" value="docs">` does the same.
- The page is `@quire_search/search.html.twig`, extending the theme's `layout.html.twig`. A theme replaces it with `templates/extensions/quire_search/search.html.twig` ([changing an extension's templates](themes.md#changing-an-extensions-templates)). Its variables are listed at its top. The block `search_suggestions` is what to try when nothing is found, e.g. links to the docs.
- The `<title>` carries the count ("“cache”: 3 results · Search · Site"), so screen reader users hear it when the page loads.

The page is at `/search`. An item whose address was `/search` before the extension was enabled is no longer reachable, and the site report says so. New items can't take the address.
