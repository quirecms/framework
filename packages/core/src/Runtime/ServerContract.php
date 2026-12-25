<?php

declare(strict_types=1);

namespace Quire\Runtime;

/**
 * What a server that manages Quire sites (e.g. Quire Server) may rely on, by version: the
 * "quire:about --format=json" report, "quire:install --no-interaction" with "--invite", running
 * behind a proxy (compose.proxy.yaml), the labels of a site's Docker containers
 * ("com.quirecms.site", "com.quirecms.contract"), and, from version 2, quire:backup's exit codes and
 * manifest. A change a server must know about raises the version; additions that servers can ignore
 * don't.
 *
 * Version 2: quire:backup exits with 0 for a complete backup, 1 for none, and 3
 * ({@see \Quire\Backup\Console\BackupCommand::INCOMPLETE}) for one that was written but is incomplete,
 * where version 1 exited with 0. The backup's manifest.json says so too: "complete" (true or false), and
 * "absent", each file it has no good copy of with why ("unknown_disk", "missing", "damaged"). What the
 * commands print is for people: its wording isn't part of the contract.
 *
 * Version 3: a site's composer.json names Quire's packages, and quire/site brings what they run on (PHP,
 * Symfony). An update of a site made before that moves the requirements Quire's skeleton wrote there: it
 * takes them out, and extra.symfony.require with them, and requires quire/site. Those the site added or
 * changed stay.
 *
 * Added within version 2, which a server can ignore (any exit code but 0 is a failure):
 * quire:extension:disable exits with 4 ({@see \Quire\Extension\Console\DisableExtensionCommand::REQUIRED_BY_SITE})
 * when the site requires an extension it was asked to disable ("extra.quire.requires" in the site's
 * composer.json), and "quire:about --format=json" gives each extension "required_by_site" (true or false).
 *
 * @api
 */
final class ServerContract
{
    public const int VERSION = 3;
}
