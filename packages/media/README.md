# Quire Media

File fields for [Quire](https://quirecms.com): images and PDFs in content, uploaded in the editor.

- Location, camera and other metadata are removed from images before they're stored; the pixels stay as they are.
- Public images get URLs that can be cached for good. Every other file is delivered by Quire, only to those who may see the item it belongs to.
- Files stay while content, its revisions or its pending changes use them, and `quire:media:takedown` removes one everywhere at once.

See the [documentation](https://github.com/quirecms/framework/blob/main/docs/media.md).

License: MIT.
