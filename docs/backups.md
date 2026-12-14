# Backups

A backup holds a whole site: everything in PostgreSQL's `quire` schema (see [database](database.md)), i.e. content, revisions, settings, redirects, which extensions are enabled, the data of every extension and the migration history, and the uploaded files on [storage disks](storage.md).

It holds the site's state, not what was about to happen: the [job queue](jobs.md)'s rows (`quire.job`) are left out, its table kept. Restoring a backup therefore never sends an email a second time or repeats a job, and emails waiting to go out, with their links, aren't copied into backups. Jobs waiting when a backup is restored are dropped with the data they belonged to.

## Making a backup

```bash
bin/console quire:backup                      # writes var/backups/quire-<date>-<time>.tar
bin/console quire:backup /backups/site.tar    # writes the given file
bin/console quire:backup - > site.tar         # writes to standard output
```

With Docker, pass `-T` when writing to standard output, so no terminal settings mangle the file:

```bash
docker compose exec -T php bin/console quire:backup - > site.tar
```

A backup is a tar archive, which any tar program reads (`tar -tvf site.tar`), of:

- `database.dump`: the database, as a `pg_dump` archive in PostgreSQL's custom format (compressed), which PostgreSQL's own tools read too;
- `files/<disk>/<key>`: the stored files;
- `manifest.json`: what was copied, whether the backup is complete (`complete`), and each file it has no good copy of, with why (`absent`).

It's consistent even while the site is being used: the files are exactly those the dumped database lists (read from the same snapshot), and [cleaning up stored files](storage.md#cleaning-up) waits while a backup runs.

### Which files

```bash
bin/console quire:backup                          # files on local disks (the default)
bin/console quire:backup --files=all              # files on S3 disks too
bin/console quire:backup --files=none             # the database only
bin/console quire:backup --files-dir=/backups/files
```

- **Local disks** are copied by default: nothing else has those files. Files on **S3 disks** aren't, as buckets keep their own copies: turn on versioning or replication for them. Pass `--files=all` to copy them anyway, e.g. for a copy kept away from the provider, or to move the site to another one.
- **Every file is checked** against its checksum as it's copied. Files that are missing from their disk, or damaged, are listed in a warning and in the manifest: the site already lacks them, so the backup can't have a good copy, and it's [incomplete](#incomplete-backups).
- **Disabled extensions' files are copied too.** Disabling an extension keeps its data, files included, so the backup reaches its disks, wherever the site placed them.
- **A files directory** (`--files-dir`) keeps the files outside the backup, named after their content as on the disks. Stored files never change, so each backup copies only the files that are new, and daily backups of a large media library stay small and fast. Keep the directory with the backups, and give it to `quire:restore` with the same option. With Docker, it must be a directory the container sees, e.g. a volume mounted at `/backups`.

- **Only Quire's data.** When Quire shares a database with an application, the application's tables aren't in the backup; back them up separately.
- **Safe to write.** A file written by `quire:backup` appears only once the backup is complete, so a failed backup never leaves a truncated file behind, and only its owner can read it. (Writing to standard output, that's up to whatever receives it.) It contains all of the site's data, including anything private: store it as carefully as the database itself.
- **Client tools.** The commands run `pg_dump` and `pg_restore`, which must be at least the version of the PostgreSQL server. The Docker image includes them. Elsewhere, install the client tools, e.g. the `postgresql-client-18` package from [PostgreSQL's repository](https://www.postgresql.org/download/).

### Incomplete backups

A backup that has no good copy of a stored file it was to copy is **incomplete**: the file is missing from its disk, damaged, or on a disk that neither the site nor any installed extension has (e.g. of an extension removed with Composer, or a disk renamed in `quire.storage.disks`), so where it is can't be known. Files it doesn't copy by choice (`--files`) don't count.

An incomplete backup is still written, as the best copy there is, and its manifest says `"complete": false`. But it doesn't count as a backup that worked:

- `quire:backup` lists what's absent and exits with **3**: 0 is a complete backup, 1 is none. Writing to standard output, it exits with 3 after the stream.
- The [backup log](#scheduling-backups) records it as failed, so admin interfaces say the last backup failed, and the last complete one stays the last that worked.
- `quire:restore` says it's incomplete, and what it lacks, before it changes anything.

Fix what's listed (install the extension that declares the disk, or configure the disk; restore lost files from an older backup) and back up again. When the files really are gone and you accept that, `--allow-incomplete` exits with 0 and records the backup as working, for that run only: the list is still shown.

## Restoring a backup

```bash
bin/console quire:restore site.tar --dry-run   # shows what's in it and whether it can be restored
bin/console quire:restore site.tar
gunzip -c site.tar.gz | bin/console quire:restore -
bin/console quire:restore site.tar --files-dir=/backups/files   # for backups made with --files-dir
```

Backups made before files were included (`.dump` files) are restored too.

Restoring replaces all of Quire's data with the backup's. When the database already has Quire's data, the command asks first; pass `--force` to skip the question, e.g. in scripts. Nothing outside the `quire` schema is touched.

After the data is restored, the application is rebuilt for the extensions the backup has enabled, the migrations the backup doesn't have yet run, and the PHP workers restart. It's all or nothing: until all of that has succeeded, the data it replaces is kept aside, and if anything fails it's put back.

**Stored files go to the site's disks, wherever they are now.** A backup made while the files were on a local disk fills the S3 bucket when the disk has moved there since: a backup and a restore is also how to move files from one place to another. Each file is checked against its checksum first, so a damaged copy is never stored, and files the disk already has are left alone. Afterwards, every file the restored database lists is checked to be on its disk, and missing ones are listed in a warning. Files are written before the database is replaced, and files a failed restore wrote are [cleaned up](storage.md#cleaning-up) later.

While a restore runs, which takes seconds for most sites, pages that read from the database fail. Restore when few people use the site.

### Which code a backup needs

A backup needs code at least as new as the code that made it. The extensions your site requires (`extra.quire.requires` in its `composer.json`) run as well as those the backup has enabled, as they do in the site. `quire:restore` checks before changing anything, and refuses when:

- the backup has an extension enabled that isn't installed: install it with Composer first;
- the backup has migrations that Quire or one of its extensions doesn't have, because it was made with a newer version: update to that version first.

Older backups are fine: their missing migrations run after the restore. So to move a site to a new server, deploy the same code (or newer) there, then restore.

It's refused, too, when the backup has files on a disk the site won't have: install the extension that declares it, or configure it in `quire.storage.disks`.

It's also refused when tables or views of an application in the same database depend on Quire's tables (e.g. a foreign key to `quire.content`), because they'd be dropped along with Quire's tables. Drop them before restoring and create them again afterwards.

It warns, without refusing, about content types made in the admin that the site won't build once the backup is restored, e.g. fields added to a type of an extension the backup doesn't have enabled. Their items stay, and are shown and edited again once what they need is enabled. A change to the admin's schema that was moving data when the backup was made finishes on its own after the restore ([background jobs](jobs.md#scheduled-tasks)).

## Scheduling backups

Run `quire:backup` from cron or a systemd timer, and copy the files somewhere other than the server. For example, a script that makes a backup next to the Docker setup and keeps two weeks of them:

```bash
#!/bin/sh
set -eu
cd /srv/site
docker compose exec -T php bin/console quire:backup - > /srv/backups/site.partial
mv /srv/backups/site.partial "/srv/backups/site-$(date +%F).tar"
find /srv/backups -name 'site-*.tar' -mtime +14 -delete
```

The command fails when the backup does, so the `mv` only keeps complete backups. An [incomplete](#incomplete-backups) one exits with 3, which stops the script too: it's left as `site.partial`, for you to look at what it lists. Whatever you keep, keep the newest complete backup however old it is.

Quire remembers the backups it makes, when they finished, how big they were and whether they worked, so admin interfaces can say when the site was last backed up (`Quire\Backup\BackupLog`). The last backup is the last one recorded, even when the machine's clock was set back since. Backups made with the database's own tools aren't in it, and restoring a backup brings back the record as it was then.

A backup you've never restored is only a hope: restore one into a test environment now and then (`--dry-run` alone doesn't prove the data is complete).

Files are deleted once they've been unused for a grace period (see [cleaning up](storage.md#cleaning-up)). When you keep backups that use a files directory or S3 versions, set `quire.storage.gc_grace_days` at least as long as you keep them, so the files an older database refers to are still there: `bin/console quire:settings:set quire.storage.gc_grace_days 15`.

Managed PostgreSQL services usually offer point-in-time recovery of the whole database. That includes Quire's data, and complements `quire:backup`: it can go back to any moment, while `quire:backup` files are portable to any server and contain Quire's data alone, with the files.
