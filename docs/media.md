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
| `private` | `true`: only those who may edit the item get the file, even when the item is published. |

An extension that declares a field of this type depends on `quire/media`: list `quire-media` in its `requires`. While a content type has such a field, `quire/media` can't be disabled.

A field's value is `{id, name, type, size}`, and for images also `width`, `height` and `alt`. Editors give alt text with the image, or mark it decorative (`alt` is then `""`). The [check before publishing](content.md#checks-before-publishing) `quire-media.alt-text` reports an image that has neither.

## Where files go

- **Images in fields that aren't private** go on the public disk `quire-media`. Their URLs are named after their content, so browsers and CDNs keep them for good.
- **Everything else** (PDFs, and images in private fields) goes on the disk `quire-media-private`, and only Quire delivers it, at `/_quire/files/<item>/<field>/<name>`:
  - to anyone who may see the item's page, when the item is public and the field isn't private;
  - to those who may edit the item, always.
  - Anyone else gets "not found", whether the file exists or not.
  - A **withheld** field's files aren't delivered here to anyone but those who may edit the item. Declare it with `withheld: true`, or with the name of a bool field of the type to choose per item, e.g. `->field('pdf', 'quire-media.file', options: ['accept' => ['pdf']], withheld: 'gated')->field('gated', 'bool', label: 'Ask for an email before the PDF')`. Another extension may then deliver the file its own way, e.g. a form that [mails a link to it](forms.md#delivering-a-file). Without one, the file is unavailable to visitors, never open. This is experimental, and may change before 1.0.
  - Files are always downloaded, never opened as a page of the site, and never kept by a shared cache.

Both disks can be put elsewhere, e.g. on S3, like any [storage disk](storage.md#putting-a-disk-elsewhere). Private files are then still delivered through Quire.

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

An upload is stored when the item is saved, without JavaScript. A save may refer only to files the item already uses or files the same person just uploaded, so a file's ID copied from another item can't attach that item's file. The rule holds for every write made on someone's behalf, not only the editor's: pending changes, publishing them, restoring a revision, and extensions that write for a person. A change keeps the files it holds when it's approved later, and restoring a revision brings back its files.

Each person may upload 60 files an hour. Files no item uses any more are deleted by the [storage collector](storage.md#cleaning-up) after its grace period. An upload that was never used counts as used for that long first, so it can stay about twice the grace period. Revisions and pending changes keep the files they refer to.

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

It removes the file from every item, kept revision and pending change that uses it, deletes it from its disk, and records the reason in the [audit log](audit.md). It asks first, and says what will change.

It doesn't remove copies in visitors' browsers, CDNs or [backups](backups.md). Restoring an older backup brings the file back: take it down again afterwards.

The file's ID is in the field's value (`quire:content:show <item>`).
