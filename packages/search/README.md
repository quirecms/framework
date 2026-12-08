# Quire Search

Site search for [Quire](https://quirecms.com): `/search`, over the content visitors may see.

- Ranked by PostgreSQL's full-text search: terms in titles count most, then summaries, then text. Each result shows the passages around the terms.
- Filters by kind (e.g. Docs, Research), as links with counts. A site declares its own groups with `Extend\Search()`; without them, there's one per searchable content type.
- Works without JavaScript; results can be bookmarked and shared. Search engines don't index them.
- Only what the visitor may see: drafts, members-only items and anything an extension hides are never found or counted.

See the [documentation](https://github.com/quirecms/framework/blob/main/docs/search.md).

License: MIT.
