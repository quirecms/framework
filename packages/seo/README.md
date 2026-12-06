# Quire SEO

Search and sharing for [Quire](https://quirecms.com): a live sitemap of the pages anyone may see, and robots.txt.

- `/sitemap.xml` lists the homepage, each list's first page and every published item a visitor who isn't signed in may open, and the pages extensions list (`Extend\PublicUrls`). Drafts, items only some users may see, and empty lists aren't in it. An item's date changes only when what readers see changes.
- URLs name the site's address (`DEFAULT_URI`, which Quire Server sets to the site's main domain), whatever host a crawler used. Without it there's no sitemap, and the site report says so.
- `/robots.txt` lets every search engine see every page and points to the sitemap, or follows the site's own rules (the setting `quire-seo.robots_rules`). Asked by any other name of the site, it disallows everything, so search engines don't find the site twice.

See the [documentation](https://github.com/quirecms/framework/blob/main/docs/seo.md).

License: MIT.
