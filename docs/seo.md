# Search engines and sharing

`quire/seo` gives a site a live sitemap of the pages anyone may see, and `robots.txt`. New sites have it: the skeleton requires it, and `quire:install` enables it with the admin. On an existing site:

```bash
composer require quire/seo
bin/console quire:extension:enable quire-seo
```

Delete a static `public/robots.txt` or `public/sitemap.xml` the site had: the web server serves a file in `public/` before Quire sees the request, so it would replace Quire's. `bin/console quire:about` warns about such a file.

## The site's address

The sitemap, `robots.txt` and the canonical URLs of pages name the site's configured address: `DEFAULT_URI` (`framework.router.default_uri`), e.g. `https://example.com`. Quire Server sets it to the site's main domain. They never name the host a visitor used: a visitor chooses that (the `Host` header), and a site reached by another name (www, a server's own name for it) would otherwise tell search engines about that one.

Without an address there's no sitemap (it answers 404), `robots.txt` lets every search engine see everything without pointing to a sitemap, and `quire:about` warns about it.

## The sitemap

`/sitemap.xml` is a sitemap index ([sitemaps.org](https://www.sitemaps.org/protocol.html)). It points to one file for each part, `/sitemap-<part>-<n>.xml`, split at 50,000 URLs:

| Part | What it lists |
|------|---------------|
| `home` | The homepage. |
| `list-<type>` | A list's first page, e.g. `/blog`, when it has its own address and at least one item. An empty list isn't worth finding. |
| `content-<type>` | The type's published items, in every language. The homepage's item is listed once, as the homepage. |
| an extension's | The pages an extension lists with [`Extend\PublicUrls`](extensions.md#extendpublicurls). |

- **Only what anyone may see.** It's made as a visitor who isn't signed in would see the site, whoever's request makes it: no drafts, items scheduled for later, archived or trashed items, items of a type only some roles may view ([permissions](permissions.md)), or items an extension's visibility rule hides.
- **Honest dates.** An item's `<lastmod>` is when it was published, or last changed since. A save that changes nothing doesn't count. Search engines use the date only while it's trustworthy, so it isn't today's date on every URL. There's no `<priority>` or `<changefreq>`: Google and Bing ignore them.
- **Current.** It's made when it's asked for and kept for ten minutes. It's made again at once when content is published, changed, unpublished, trashed, restored or deleted, or when a setting changes (permalinks, the homepage, permissions). Other changes, e.g. an extension's own pages, show within ten minutes. Responses can be cached for ten minutes, and revalidated with their `ETag`.
- Search engines find it through `robots.txt`. Submit `https://<site>/sitemap.xml` in Google Search Console and Bing Webmaster Tools to see how they read it.

## robots.txt

`/robots.txt` depends on the host it's asked on:

- **The site's address:** every search engine may see everything, and the sitemap's line:
  ```
  User-agent: *
  Disallow:

  Sitemap: https://example.com/sitemap.xml
  ```
  Or the site's own rules, set in the admin, Site, "Search engines and sharing" (`quire-seo.robots_rules`), then the sitemap's line. The rules are groups of `User-agent:` lines with `Allow:` and `Disallow:` rules, comments and blank lines, at most 200 lines. Anything else is refused when it's saved, with the line that's wrong. Leave out `Sitemap:`, which Quire adds, and `Crawl-delay`, which Google ignores. For example, to keep one crawler out:
  ```
  User-agent: GPTBot
  Disallow: /
  ```
  The same page says what search engines may do right now, how many pages the sitemap has, and how many published items have no excerpt, and shows how the homepage can look in a search result.
- **Any other name of the site**, e.g. a server's own name for it, or a copy for staging: `Disallow: /`, so search engines don't find the site twice.
- **No address set:** every search engine may see everything, with no sitemap. Never `Disallow: /` there, so a site that didn't set its address doesn't drop out of search.

The admin isn't disallowed: its pages say `noindex`, and a crawler kept out wouldn't see that.
