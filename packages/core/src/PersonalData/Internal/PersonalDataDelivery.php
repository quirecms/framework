<?php

declare(strict_types=1);

namespace Quire\PersonalData\Internal;

use Doctrine\DBAL\Connection;
use Quire\Mail\Mail;
use Quire\Mail\Mailer;
use Quire\Mail\MailNotConfiguredException;
use Quire\PersonalData\Job\RunPersonalDataRequest;
use Quire\Settings\Settings;
use Quire\Storage\ObjectStore;
use Quire\Storage\StorageDisks;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * What the person gets: the confirmation link, then the export's download link or a list of what was
 * erased. Mail is optional: without it, an admin confirms identities themselves and hands over the file.
 *
 * @internal
 */
final readonly class PersonalDataDelivery
{
    public const string DISK = 'quire-personal-data';

    public function __construct(
        private PersonalDataRequests $requests,
        private Mailer $mailer,
        private Settings $settings,
        private ObjectStore $store,
        private StorageDisks $disks,
        private Connection $connection,
    ) {
    }

    /**
     * Mails the address a link to confirm the request. The same mail goes out whether or not the site
     * has data on the address.
     *
     * @throws MailNotConfiguredException
     */
    public function sendConfirmation(string $id): void
    {
        $request = $this->requests->get($id);
        $email = $request['email'] ?? throw new \LogicException('The request has ended.');
        $secret = $this->requests->issueSecret($id, 'confirm');

        $this->mailer->send(Mail::to($email)
            ->template('email/personal_data_confirm')
            ->subject(PersonalDataRequests::EXPORT === $request['kind'] ? 'Confirm your request for your data on {site}' : 'Confirm your request to erase your data on {site}', ['site' => $this->settings->getString('site.title')], 'quire')
            ->context(['kind' => $request['kind'], 'url' => $this->mailer->link('quire_personal_data_confirm', ['id' => $id, 'secret' => $secret]), 'days' => PersonalDataRequests::CONFIRM_DAYS]));
    }

    #[AsMessageHandler]
    public function run(RunPersonalDataRequest $job): void
    {
        $id = $job->requestId;
        $status = $this->requests->run($id);
        $request = $this->requests->get($id);

        if (null === $request['email']) {
            return; // ended already, e.g. the same job delivered twice
        }

        if (PersonalDataRequests::EXPORT === $request['kind'] && PersonalDataRequests::DONE === $status) {
            // A retry after the mail failed sends the zip already made: the request no longer holds the rows
            if (null === $request['export_object_id']) {
                $this->requests->attachExport($id, $this->storeExport($id));
            }

            $this->mail($request['email'], 'email/personal_data_export', 'Your data from {site}', ['url' => $this->mailer->link('quire_personal_data_download', ['id' => $id, 'secret' => $this->requests->issueSecret($id, 'download')]), 'hours' => PersonalDataRequests::EXPORT_HOURS, 'downloads' => PersonalDataRequests::DOWNLOADS]);
            $this->requests->end($id, PersonalDataRequests::DONE);
        } elseif (PersonalDataRequests::ERASE === $request['kind'] && \in_array($status, [PersonalDataRequests::DONE, PersonalDataRequests::NEEDS_ADMIN], true)) {
            $this->mail($request['email'], 'email/personal_data_erased', PersonalDataRequests::NEEDS_ADMIN === $status ? 'Your data on {site} is partly erased' : 'Your data on {site} is erased', ['parts' => self::parts($request['progress']), 'waits' => PersonalDataRequests::NEEDS_ADMIN === $status]);

            if (PersonalDataRequests::DONE === $status) {
                $this->requests->end($id, PersonalDataRequests::DONE);
            }
        }
    }

    /**
     * The daily clean-up, with the files of exports whose hours are over.
     */
    public function prune(): void
    {
        foreach ($this->requests->prune() as $objectId) {
            $this->deleteFile($objectId);
        }
    }

    /**
     * Deletes an export's file at once, rather than leaving it to the storage collector's grace period.
     */
    public function deleteFile(string $objectId): void
    {
        $object = $this->store->find($objectId);

        if (!$object instanceof \Quire\Storage\StoredObject) {
            return;
        }

        $this->connection->executeStatement('DELETE FROM quire.storage_object WHERE id = ?', [$object->id]);
        $this->disks->get($object->disk)->files->delete($object->key);
    }

    /**
     * The export as a zip of one JSON file and a short README, on a private disk.
     */
    private function storeExport(string $id): string
    {
        $path = tempnam(sys_get_temp_dir(), 'quire-export-');

        if (false === $path) {
            throw new \RuntimeException('Can\'t create a temporary file for the export.');
        }

        try {
            $zip = new \ZipArchive();

            if (true !== $zip->open($path, \ZipArchive::OVERWRITE)) {
                throw new \RuntimeException('Can\'t create the export\'s zip file.');
            }

            $zip->addFromString('personal-data.json', json_encode($this->requests->exportDocument($id), \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)."\n");
            $zip->addFromString('README.txt', \sprintf("What %s keeps on your email address, in personal-data.json: one section per part of the site, each with groups of rows.\n\nIt holds your own data only. Copies in the site's backups are deleted as the backups rotate.\n", $this->settings->getString('site.title')));
            $zip->close();
            $contents = file_get_contents($path);

            if (false === $contents) {
                throw new \RuntimeException('Can\'t read the export\'s zip file.');
            }

            return $this->store->store(self::DISK, $contents, 'application/zip')->id;
        } finally {
            @unlink($path);
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    private function mail(?string $email, string $template, string $subject, array $context): void
    {
        if (null === $email) {
            return;
        }

        try {
            $this->mailer->send(Mail::to($email)->template($template)->subject($subject, ['site' => $this->settings->getString('site.title')], 'quire')->context($context));
        } catch (MailNotConfiguredException) {
            // An admin hands over the result
        }
    }

    /**
     * Per part: its ID, its label as it was saved, how many rows were exported, erased and kept, and why.
     *
     * @param array<mixed> $progress
     *
     * @return list<array{id: string, label: string, exported: int, removed: int, retained: int, reasons: list<string>}>
     */
    public static function parts(array $progress): array
    {
        $parts = [];
        $counts = PersonalDataRequests::counts($progress);

        foreach ($progress as $id => $state) {
            if (\is_array($state)) {
                $parts[] = [
                    'id' => (string) $id,
                    'label' => \is_string($state['label'] ?? null) ? $state['label'] : '',
                    'exported' => $counts[$id]['exported'] ?? 0,
                    'removed' => \is_int($state['removed'] ?? null) ? $state['removed'] : 0,
                    'retained' => \is_int($state['retained'] ?? null) ? $state['retained'] : 0,
                    'reasons' => array_values(array_filter(\is_array($state['reasons'] ?? null) ? $state['reasons'] : [], is_string(...))),
                ];
            }
        }

        return $parts;
    }
}
