<?php

declare(strict_types=1);

namespace Quire\Admin\Dashboard;

use Quire\Admin\Audit\AuditEntries;
use Quire\Admin\Content\ContentLists;
use Quire\Admin\Controller\SetupController;
use Quire\Admin\Twig\RelativeTime;
use Quire\Audit\AuditEntry;
use Quire\Audit\AuditLog;
use Quire\Audit\AuditQuery;
use Quire\Backup\BackupLog;
use Quire\Backup\BackupRun;
use Quire\Content\Check\CheckResults;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\Revision\PendingRevisionRepository;
use Quire\Content\Revision\ReviewState;
use Quire\Content\Status;
use Quire\Jobs\JobStatus;
use Quire\Settings\Settings;
use Quire\Setup\SetupStep;
use Quire\Setup\SetupSteps;
use Quire\User\CurrentUser;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What the home page shows: a greeting with what needs the user, what happened since yesterday and what's
 * wrong with the site, the week (what went live and what will), the latest activity, and the first steps.
 *
 * @internal
 */
final readonly class Home
{
    /** Items of a type the week asks for at most, live and scheduled each */
    private const int WEEK_ITEMS = 200;

    /** Items a day of the week names; the others are in the calendar */
    private const int DAY_ITEMS = 3;

    private const int LATEST = 5;

    /** Entries "Latest" is made of: enough that a long series, e.g. of files, doesn't fill it alone */
    private const int LATEST_ENTRIES = 100;

    /** Seconds within which the same thing done by the same person is one line of "Latest" */
    private const int TOGETHER = 600;

    /** Audit actions left out of "Latest" */
    private const array QUIET = ['user.signed_in'];

    public function __construct(
        private ContentLists $lists,
        private SetupSteps $setup,
        private ContentRepository $content,
        private PendingRevisionRepository $pending,
        private CheckResults $checks,
        private AuditLog $audit,
        private AuditEntries $entries,
        private JobStatus $jobs,
        private BackupLog $backups,
        private Settings $settings,
        private CurrentUser $currentUser,
        private Security $security,
        private RelativeTime $time,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * "Good morning, Ada", by the time of day where the site is.
     */
    public function greeting(\DateTimeImmutable $now): string
    {
        $hour = (int) $now->setTimezone($this->time->timezone())->format('G');
        $name = $this->currentUser->get()?->displayName;
        $first = null === $name ? '' : explode(' ', trim($name))[0];
        $key = match (true) {
            $hour >= 5 && $hour < 12 => 'Good morning',
            $hour >= 12 && $hour < 18 => 'Good afternoon',
            default => 'Good evening',
        };

        return '' === $first ? $this->translator->trans($key, [], 'quire-admin') : $this->translator->trans($key.', {name}', ['name' => $first], 'quire-admin');
    }

    /**
     * What needs the user and what happened since yesterday: "3 things need you.", "Since yesterday, 5 items
     * went live and Kim joined.".
     *
     * @return list<string>
     */
    public function summary(\DateTimeImmutable $now, int $waiting): array
    {
        $sentences = [$this->translator->trans('{count, plural, =0 {Nothing needs you.} one {# thing needs you.} other {# things need you.}}', ['count' => $waiting], 'quire-admin')];
        $parts = [];

        if ($this->security->isGranted(AuditLog::ABILITY)) {
            $since = $now->modify('-1 day');
            $live = $this->audit->find(new AuditQuery(action: 'content.published', since: $since), perPage: 1)->total;

            if ($live > 0) {
                $parts[] = $this->translator->trans('{count, plural, one {# item went live} other {# items went live}}', ['count' => $live], 'quire-admin');
            }

            $joined = [];

            foreach (['user.registered', 'user.created'] as $action) {
                foreach ($this->audit->find(new AuditQuery(action: $action, since: $since), perPage: 10)->entries as $entry) {
                    if ($entry->subjectId !== $this->currentUser->get()?->id) {
                        $joined[] = explode(' ', $entry->subjectLabel ?? '')[0];
                    }
                }
            }

            $joined = array_values(array_filter(array_unique($joined), static fn (string $name): bool => '' !== $name));

            if ([] !== $joined) {
                $parts[] = \count($joined) <= 2
                    ? $this->translator->trans('{names} joined', ['names' => $this->list($joined)], 'quire-admin')
                    : $this->translator->trans('{count} people joined', ['count' => \count($joined)], 'quire-admin');
            }
        }

        if ([] !== $parts) {
            $sentences[] = $this->translator->trans('Since yesterday, {what}.', ['what' => $this->list($parts)], 'quire-admin');
        }

        return $sentences;
    }

    /**
     * This week, Monday to Sunday where the site is, by day: what went live, what's scheduled, and changes
     * scheduled, each at its time. A day names the first few, and says how many more the calendar has.
     *
     * @return array{empty: bool, calendar_url: ?string, days: list<array{label: string, today: bool, items: list<array{title: string, when: string, kind: string, url: string, note: ?string}>, more: int, more_url: ?string}>}
     */
    public function week(\DateTimeImmutable $now): array
    {
        $timezone = $this->time->timezone();
        $start = $now->setTimezone($timezone)->modify('monday this week')->setTime(0, 0);
        $end = $start->modify('+7 days');
        $types = $this->lists->listableTypes();
        $points = [];

        foreach ($types as $type) {
            $query = fn (): \Quire\Content\Query\ContentQuery => $this->lists->query($type)->where('published_at', '>=', $start)->where('published_at', '<', $end)->orderBy('published_at')->limit(self::WEEK_ITEMS);
            $scheduled = [...$query()->status(Status::SCHEDULED)->get()];
            $notes = $this->checks->forItems(array_map(static fn (Content $item): string => $item->id, $scheduled));

            foreach ([...$query()->status(Status::PUBLISHED)->get(), ...$scheduled] as $item) {
                $found = \count($notes[$item->id]->results ?? []);
                $points[] = [
                    'at' => $item->publishedAt ?? $now,
                    'title' => $item->title,
                    'kind' => Status::SCHEDULED === $item->status ? 'scheduled' : 'happened',
                    'type' => $type->id,
                    'url' => $this->urls->generate('quire_admin_content_edit', ['type' => $type->id, 'id' => $item->id]),
                    'note' => $found > 0 ? $this->translator->trans('{count} to check', ['count' => $found], 'quire-admin') : null,
                ];
            }
        }

        $scheduledChanges = $this->pending->scheduledBetween($now, $end);
        $items = $this->content->findMany(array_map(static fn (\Quire\Content\Revision\PendingRevision $changes): string => $changes->contentId, $scheduledChanges));
        $typeIds = array_map(static fn (\Quire\Content\Type\ContentTypeDefinition $type): string => $type->id, $types);

        foreach ($scheduledChanges as $changes) {
            $item = $items[$changes->contentId] ?? null;

            if ($item instanceof Content && null !== $changes->publishAt && \in_array($item->type, $typeIds, true)) {
                $review = \in_array($changes->state, [ReviewState::InReview, ReviewState::ChangesRequested], true);
                $points[] = [
                    'at' => $changes->publishAt,
                    'title' => $item->title,
                    'kind' => $review ? 'review' : 'scheduled',
                    'type' => $item->type,
                    'url' => $this->urls->generate('quire_admin_content_changes', ['type' => $item->type, 'id' => $item->id, 'pending' => $changes->id]),
                    'note' => $review ? $this->translator->trans('waiting for review', [], 'quire-admin') : $this->translator->trans('changes', [], 'quire-admin'),
                ];
            }
        }

        usort($points, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);
        $byDay = [];

        foreach ($points as $point) {
            $byDay[$point['at']->setTimezone($timezone)->format('Y-m-d')][] = $point;
        }

        $calendar = fn (string $type, \DateTimeImmutable $day): string => $this->urls->generate('quire_admin_content', ['type' => $type, 'mode' => 'calendar', 'month' => $day->format('Y-m')]);
        $today = $now->setTimezone($timezone)->format('Y-m-d');
        $days = [];

        for ($day = $start; $day < $end; $day = $day->modify('+1 day')) {
            $key = $day->format('Y-m-d');
            $all = $byDay[$key] ?? [];
            $named = \array_slice($all, 0, self::DAY_ITEMS);
            $days[] = [
                'label' => $key === $today ? $this->translator->trans('Today, {day}', ['day' => $this->format($day, 'd')], 'quire-admin') : $this->format($day, 'EEE d'),
                'today' => $key === $today,
                'items' => array_map(fn (array $point): array => [
                    'title' => $point['title'],
                    'when' => $this->format($point['at']->setTimezone($timezone), 'HH:mm'),
                    'kind' => $point['kind'],
                    'url' => $point['url'],
                    'note' => $point['note'],
                ], $named),
                'more' => \count($all) - \count($named),
                // A calendar shows one type: that of the first item the day doesn't name
                'more_url' => isset($all[self::DAY_ITEMS]) ? $calendar($all[self::DAY_ITEMS]['type'], $day) : null,
            ];
        }

        return ['empty' => [] === $points, 'calendar_url' => [] === $typeIds ? null : $calendar($typeIds[0], $now->setTimezone($timezone)), 'days' => $days];
    }

    /**
     * What people did lately, for those who may read the audit log: the same thing done by the same person
     * within ten minutes is one line, e.g. "Added 9 files to the media library".
     *
     * @return list<array{summary: string, url: ?string, actor: string, at: \DateTimeImmutable}>|null
     */
    public function latest(): ?array
    {
        if (!$this->security->isGranted(AuditLog::ABILITY)) {
            return null;
        }

        /** @var list<non-empty-list<AuditEntry>> $groups */
        $groups = [];

        // What people did, not that they signed in.
        foreach ($this->audit->find(new AuditQuery(exceptActions: self::QUIET), perPage: self::LATEST_ENTRIES)->entries as $entry) {
            $with = array_find_key($groups, static fn (array $group): bool => $group[0]->action === $entry->action
                && $group[0]->actorId === $entry->actorId
                && $group[0]->origin === $entry->origin
                && $group[0]->lastAt->getTimestamp() - $entry->lastAt->getTimestamp() <= self::TOGETHER);

            if (null !== $with) {
                $groups[$with][] = $entry;
            } else {
                $groups[] = [$entry];
            }
        }

        $groups = \array_slice($groups, 0, self::LATEST);
        $first = $this->entries->present(array_column($groups, 0), $this->settings->getString('site.timezone'));

        return array_map(function (array $group, array $shown): array {
            $entry = $group[0];
            // The same item edited several times is still one item
            $about = \count(array_unique(array_map(static fn (AuditEntry $entry): string => $entry->subjectType.':'.($entry->subjectId ?? $entry->id), $group)));

            return [
                'summary' => 1 === $about ? $shown['summary'] : $this->entries->together($entry, $about),
                'url' => match (true) {
                    1 === $about => $shown['subject_url'],
                    null !== $entry->actorId => $this->urls->generate('quire_admin_audit', ['actor' => $entry->actorId]),
                    default => $this->urls->generate('quire_admin_audit', ['origin' => $entry->origin->value]),
                },
                'actor' => $shown['actor'],
                'at' => $entry->lastAt,
            ];
        }, $groups, $first);
    }

    /**
     * What's wrong with the site, for those who run it, each with where to see what to do about it; empty
     * when all is well.
     *
     * @return list<array{text: string, action: string, url: string}>|null
     */
    public function problems(): ?array
    {
        if (!$this->security->isGranted(SetupController::ABILITY)) {
            return null;
        }

        $problems = [];
        $add = function (string $text, string $action, string $section) use (&$problems): void {
            $problems[] = [
                'text' => $this->translator->trans($text, [], 'quire-admin'),
                'action' => $this->translator->trans($action, [], 'quire-admin'),
                'url' => $this->urls->generate(SetupController::ROUTE, ['_fragment' => $section]),
            ];
        };

        if ([] !== $this->jobs->report()->problems()) {
            $add('Background tasks need you:', 'see what’s wrong', 'setup-tasks');
        }

        $last = $this->backups->last();

        if (!$last instanceof BackupRun) {
            $add('Nothing has been backed up yet:', 'see how', 'setup-backups');
        } elseif (!$last->ok) {
            $add('The last backup failed:', 'see what’s wrong', 'setup-backups');
        }

        return $problems;
    }

    /**
     * A new site's first steps, those the user may take, while some aren't done; null once they all are,
     * or when the user may take none. The same list a theme's empty home page shows (SetupSteps), which
     * extensions add to as the admin does.
     *
     * @return array{steps: list<array{title: string, text: string, done: bool, url: ?string, action: ?string}>, done: int}|null
     */
    public function firstSteps(): ?array
    {
        $pending = $this->setup->pending();

        return null === $pending ? null : [
            'steps' => array_map(static fn (SetupStep $step): array => ['title' => $step->title, 'text' => $step->text, 'done' => $step->done, 'url' => $step->url, 'action' => $step->action], $pending['steps']),
            'done' => $pending['done'],
        ];
    }

    /**
     * Whether the site is new: nothing of it is live yet.
     */
    public function isNew(): bool
    {
        return !array_any($this->lists->listableTypes(), fn (\Quire\Content\Type\ContentTypeDefinition $type): bool => $this->lists->query($type)->status(Status::PUBLISHED, Status::SCHEDULED)->limit(1)->count() > 0);
    }

    /**
     * @param list<string> $items
     */
    private function list(array $items): string
    {
        $formatter = new \IntlListFormatter($this->translator->getLocale());

        return (string) $formatter->format($items);
    }

    private function format(\DateTimeImmutable $at, string $pattern): string
    {
        $formatter = new \IntlDateFormatter($this->translator->getLocale(), \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $at->getTimezone(), null, $pattern);

        return (string) $formatter->format($at);
    }
}
