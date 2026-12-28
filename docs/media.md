# Media

`quire/media` adds **file fields** to content: images (JPEG, PNG, WebP, GIF) and PDFs, uploaded in the editor. Location, camera and other metadata are removed from images before they're stored, and each file is delivered only to those who may see the item it belongs to.

```bash
composer require quire/media
bin/console quire:extension:enable quire-media
```

## File fields

Declare a field of the type `quire-media.file`, and say what it accepts:

```php
new Extend\ContentType('publication')
    ->field('pdf', 'quire-media.file', options: ['accept' => ['pdf'], 'maxSize' => 10])
    ->field('cover', 'quire-media.file', options: ['accept' => ['image']])
    ->field('notes', 'quire-media.file', options: ['accept' => ['image', 'pdf'], 'private' => true]),
```

| Option | Meaning |
|--------|---------|
| `accept` | Required: `image`, `pdf` or both. What a file is comes from its content, never from its name or what the browser says. |
| `maxSize` | The largest file, in megabytes. Uploads are also limited by the site's setting and by the server (see [limits](#limits)). |
| `library` | `false`: the field's files can't be added to the [library](#the-library) (experimental). |
| `private` | `true`: only those who may edit the item get the file, even when the item is published. |

An extension that declares a field of this type depends on `quire/media`: list `quire-media` in its `requires`. While a content type has such a field, `quire/media` can't be disabled.

A field's value is `{id, name, type, size}`, and for images also `width`, `height` and `alt`. Editors give alt text with the image, or mark it decorative (`alt` is then `""`). An image without either shows the [library](#the-library)'s text, when it has one in the item's language. The [check before publishing](content.md#checks-before-publishing) `quire-media.alt-text` reports an image that has none of these.

## Where files go

- **Images in fields that aren't private** go on the public disk `quire-media`. Their URLs are named after their content, so browsers and CDNs keep them for good.
- **Everything else** (PDFs, and images in private fields) goes on the disk `quire-media-private`, and only Quire delivers it, at `/_quire/files/<item>/<field>/<name>`:
  - to anyone who may see the item's page, when the item is public and the field isn't private;
  - to those who may edit the item, always.
  - Anyone else gets "not found", whether the file exists or not.
  - A **withheld** field's files aren't delivered here to anyone but those who may edit the item. Declare it with `withheld: true`, or with the name of a bool field of the type to choose per item, e.g. `->field('pdf', 'quire-media.file', options: ['accept' => ['pdf']], withheld: 'gated')->field('gated', 'bool', label: 'Ask for an email before the PDF')`. Another extension may then deliver the file its own way, e.g. a form that [mails a link to it](forms.md#delivering-a-file). Without one, the file is unavailable to visitors, never open. This is experimental, and may change before 1.0.
  - Files are always downloaded, never opened as a page of the site, and never kept by a shared cache.

Both disks can be put elsewhere, e.g. on S3, like any [storage disk](storage.md#putting-a-disk-elsewhere). Private files are then still delivered through Quire.

## The library

A file in the library can be used by any item, by everyone who may edit content. **Media** in the admin shows its files, searched by name or alt text, and beside each one its details and where it's used: by title for the items you may open, as a number for the others. The grid says "In use" when an item has the file in a field; the filter "Not used" and a file's details also look for the image's address in texts.

Files enter it by an explicit step, never by themselves:

- **in the editor**, with the box beside an upload: "Keep the upload in the library". It's ticked for fields that take only images, and never for a PDF, until you tick it. It counts when the item is saved. A file the item already has is added the same way;
- **in Media**, by uploading there: choose files, drop them anywhere on the page, or paste an image. Each is sent on its own, with its progress. Without JavaScript, up to 20 at a time;
- **all at once**: Media offers those who manage the library to add the images that are only on their own items, up to 500 at a time: those of items they may edit, also ones that aren't published. PDFs are never offered. The console adds those of all items.

An item uses one with "Choose from the library" in the editor: the newest 24 that fit the field, or any other by searching for its name or alt text. All of this works without JavaScript; an older file is then chosen by its exact name.

The same on the console:

```bash
bin/console quire:media:add <item-id> cover          # the file in the item's field "cover"
bin/console quire:media:add-existing                 # the images that are only on their items
bin/console quire:media:describe <file-id> --language=en --alt="A lake at dusk"
bin/console quire:media:replace <file-id> <other-file-id>
bin/console quire:media:trash <file-id>
bin/console quire:media:restore <file-id>
```

- **Which files:** those of fields for everyone. A field that's `private` or declares `withheld`, whatever its item says now, gives none and takes none. A PDF in the library stays on the private disk, and visitors get it only with an item that uses it. But **anyone who may edit content can use every file in the library**, and publishing their item publishes the file.
- **The same file** is in the library once, however often it's uploaded. Another file with a taken name gets a number, e.g. "lake (2).jpg".
- **Alt text** is kept by language. An item that has none of its own for the image shows the library's in the item's language. Its own text, or "decorative", always wins. In Media it's saved as you type, and before you go to another file or page. A text that items rely on is only removed after you confirm it.
- **Small versions:** the grid shows images at 512 pixels at most. The browser of whoever uploads an image makes that version, because Quire never decodes images on the server. For images that came another way, e.g. from items, the browser of someone who manages the library makes a few with each visit. Until then the grid shows the image itself up to 1 MB, and its type and size above that. Only the admin uses them, and a file's details always show the file itself.
- **Deleting** moves a file to the library's trash. It's refused while anything uses the file: an item, also one in the trash, changes that aren't published yet, or a text with the image's address in it. An address in a menu, a setting or a template isn't found. Kept revisions don't count: an old one is [restored](content.md#revisions) without the file.
- **The trash** is emptied by a daily task (`quire-media.purge-trash`), after the setting **Keep deleted files** (`quire-media.trash_days`, 30 days by default). A file that's in use after all goes back to the library.
- **Replacing** puts another file of the library in every place that uses one, up to 200, or in none: each item gets a revision, and approved changes wait for a review again. It's refused, with the places named, when an item may not be changed, a field doesn't take the new file, a published item would no longer pass its checks, or a text has the old address in it. Texts about the old image are dropped, and the new file's apply, so describe the new one first. Items in the trash keep the old file.

Whoever may edit items of any type may open the library and add files to it; `quire-media.library.browse` gives that to a role that edits none, and to people whose right to edit comes only from an extension's rule about single items. Describing, deleting, restoring, replacing and adding all images at once take the ability `quire-media.library.manage`, which editors have by default. Replacing also takes the right to change each of the items, and to publish those that are published. Every step is in the [audit log](audit.md), a replacement as one entry. In code, the same steps are the actions `quire-media.add`, `.add_existing`, `.describe`, `.trash`, `.restore` and `.replace`.

## In templates

`quire_file(item, field)` gives the file of an item's field, or null when there's none:

```twig
{% set cover = quire_file(item, 'cover') %}
{% if cover %}
    <img src="{{ cover.url }}" alt="{{ cover.alt }}" width="{{ cover.width }}" height="{{ cover.height }}">
{% endif %}

{% set pdf = quire_file(item, 'pdf') %}
{% if pdf and pdf.url %}
    <a href="{{ pdf.url }}" download>{{ pdf.name }}</a> ({{ (pdf.size / 1048576)|round(1) }} MB)
{% endif %}
```

It has `url`, `name`, `type`, `size`, `width`, `height` and `alt`. `url` is null for a private file the visitor may not have.

## What is removed from images

Only what draws the image stays, with its color profile and its orientation (a fresh EXIF block with the orientation alone). Everything else goes: EXIF (GPS position, camera serial number, time), XMP, IPTC, comments, and the embedded thumbnail, which may still show what was cropped out. The pixels aren't touched, so nothing is recompressed.

An image Quire can't read with certainty is refused, never stored as it came. Save it again from an image editor, then upload it.

PDFs are stored as they are: their own metadata (author, software) stays. Remove it before uploading when it matters.

## Uploads

An upload is stored when the item is saved, without JavaScript. A save may refer only to files the item already uses, files the same person just uploaded, or files of the [library](#the-library), so a file's ID copied from another item can't attach that item's file. The rule holds for every write made on someone's behalf, not only the editor's: pending changes, publishing them, restoring a revision, and extensions that write for a person. A change keeps the files it holds when it's approved later, and restoring a revision brings back its files that weren't deleted since.

Each person may upload 60 files an hour, in the editor and in Media together. Files no item uses any more are deleted by the [storage collector](storage.md#cleaning-up) after its grace period. An upload that was never used counts as used for that long first, so it can stay about twice the grace period. Revisions and pending changes keep the files they refer to.

## Limits

An upload must fit all of these:

- the field's `maxSize`;
- the setting **Largest upload** (`quire-media.max_upload_mb`, default 20 MB);
- PHP's `upload_max_filesize` (32 MB in Quire's image) and `post_max_size` (40 MB);
- the web server's request limit (`request_body` in `frankenphp/Caddyfile`, 40 MB), and that of any proxy in front of it.

Images may have at most 50 megapixels and 12,000 pixels on a side.

## Taking a file down

To remove a file now, for withdrawn consent or a copyright claim, wherever content uses it:

```bash
bin/console quire:media:takedown <file-id> --reason="consent withdrawn"
```

It removes the file from the library, and from every item, kept revision and pending change that uses it, deletes it from its disk, and records the reason in the [audit log](audit.md). It asks first, and says what will change. Texts with the image's address in them stay as they are, and are named.

It doesn't remove copies in visitors' browsers, CDNs or [backups](backups.md). Restoring an older backup brings the file back: take it down again afterwards.

The file's ID is in the field's value (`quire:content:show <item>`).
