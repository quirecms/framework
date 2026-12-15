<?php

declare(strict_types=1);

namespace Quire\Admin\Intent;

use Psr\Clock\ClockInterface;
use Quire\Action\Actions;
use Quire\Action\Exception\InvalidArgumentsException;
use Quire\Admin\Content\ContentLists;
use Quire\Admin\Site\LoweringQuestion;
use Quire\Admin\Site\SettingHomes;
use Quire\Admin\Site\SettingsForm;
use Quire\Admin\Twig\RelativeTime;
use Quire\Content\Content;
use Quire\Content\Workflow\ContentWorkflow;
use Quire\Permission\Permissions;
use Quire\Settings\SettingDefinition;
use Quire\Settings\Settings;
use Quire\Settings\SettingsSchema;
use Quire\Settings\SettingType;
use Quire\Theme\Themes;
use Quire\Translation\Labels;
use Quire\User\Role;
use Quire\User\User;
use Quire\User\UserRepository;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Understands what people type to the intent bar, in a small fixed grammar: a verb, what it's about, and
 * maybe a time. "publish spring draw", "schedule venue guide friday 18:00", "unpublish results",
 * "trash old news", "restore old news", "suspend kim", "let kim in again", "invite ana@example.org as
 * editor", "use the theme default", "set site title to Tournament News". Each becomes an action of the
 * catalogue, so what it does, who may, and its command are the action's.
 *
 * It names things the site has: an item by its title, a person by their name, username or email, a
 * setting by its label or key. When it doesn't understand, the bar finds instead.
 *
 * @internal
 */
final readonly class IntentParser
{
    /** The verbs, in English and German, by what they do */
    private const array VERBS = [
        'unpublish' => '/^(?:unpublish|take (?:down|off(?: the site)?)|depubliziere(?:n)?|zurückziehen|ziehe zurück)\s+/u',
        'publish' => '/^(?:publish|veröffentliche(?:n)?)\s+/u',
        'schedule' => '/^(?:schedule|plane(?:n)?)\s+/u',
        'trash' => '/^(?:trash|delete|remove|move to (?:the )?trash|lösche(?:n)?)\s+/u',
        'restore' => '/^(?:restore|wiederherstellen|stelle wieder her)\s+/u',
        'activate' => '/^(?:activate|unsuspend|let in(?: again)?|entsperre(?:n)?)\s+/u',
        'suspend' => '/^(?:suspend|block|sperre(?:n)?)\s+/u',
        'invite' => '/^(?:invite|lade(?:n)?(?: ein)?|einladen)\s+/u',
        'theme' => '/^(?:use (?:the )?theme|switch (?:the )?theme to|use the look|nutze (?:das )?theme)\s+/u',
        'set' => '/^(?:set|change|make|setze(?:n)?|ändere(?:n)?)\s+/u',
    ];

    /** The most values offered to choose from */
    private const int OPTIONS = 12;

    /** Words around a name that aren't part of it */
    private const array FILLERS = ['/^(?:the|a|an|my|das|den|die|der|post|page|item|beitrag|seite)\s+/u', '/\s+(?:in again|again|wieder|now|jetzt)$/u'];

    public function __construct(
        private ContentLists $lists,
        private ContentWorkflow $workflow,
        private UserRepository $users,
        private Permissions $permissions,
        private Themes $themes,
        private SettingsSchema $schema,
        private Settings $settings,
        private SettingsForm $settingsForm,
        private Actions $actions,
        private RelativeTime $time,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private Labels $labels,
        private ClockInterface $clock,
        private SettingHomes $homes,
        private LoweringQuestion $lowering,
        private Finder $finder,
    ) {
    }

    public function parse(string $text, ?\DateTimeImmutable $now = null): ?Intent
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        // "let kim in again" names the person in the middle.
        $text = (string) preg_replace('/^let\s+(.+?)\s+in(?:\s+again)?$/iu', 'let in $1', $text);
        $lower = mb_strtolower($text);
        $verb = null;

        foreach (self::VERBS as $name => $pattern) {
            if (1 === preg_match($pattern, $lower.' ', $match)) {
                $verb = $name;
                $text = trim(mb_substr($text, mb_strlen(rtrim($match[0]))));

                break;
            }
        }

        return match ($verb) {
            null => null,
            'publish', 'unpublish', 'schedule', 'trash', 'restore' => $this->content($verb, $text, $now ?? $this->clock->now()),
            'suspend', 'activate' => $this->person($verb, $text),
            'invite' => $this->invite($text),
            'theme' => $this->theme($text),
            default => $this->setting($text),
        };
    }

    private function content(string $verb, string $text, \DateTimeImmutable $now): ?Intent
    {
        [$at, $rest] = TimeWords::extract(mb_strtolower($text), $this->time->timezone(), $now);
        $item = $this->item($this->name($rest), withTrashed: 'restore' === $verb);

        if (!$item instanceof Content) {
            return null;
        }

        // "publish … friday 18:00" schedules it.
        $verb = 'publish' === $verb && null !== $at ? 'schedule' : $verb;
        $title = '“'.$item->title.'”';
        [$action, $arguments, $step] = match ($verb) {
            'trash' => ['content.trash', ['content' => $item->id], $this->trans('{title} moves to the trash; you can restore it from there.', ['title' => $title])],
            'restore' => ['content.restore', ['content' => $item->id], $this->trans('{title} comes back from the trash.', ['title' => $title])],
            'unpublish' => ['content.transition', ['content' => $item->id, 'transition' => 'unpublish'], $this->trans('{title} is taken off the site: only people who edit can see it.', ['title' => $title])],
            'publish' => ['content.transition', ['content' => $item->id, 'transition' => 'publish'], $this->trans('{title} goes live now, for everyone.', ['title' => $title])],
            default => ['content.transition', ['content' => $item->id, 'transition' => 'schedule', ...null === $at ? [] : ['at' => $at->format(\DATE_ATOM)]], null === $at ? '' : $this->trans('{title} goes live by itself on {when}.', ['title' => $title, 'when' => $this->when($at)])],
        };
        $denied = match (true) {
            'schedule' === $verb && null === $at => $this->trans('Say when, e.g. “friday 18:00” or “tomorrow at 9”.'),
            'schedule' === $verb && $at <= $now => $this->trans('That time has passed.'),
            'content.transition' === $action && !\in_array($arguments['transition'], $this->workflow->enabledTransitions($item), true) => $this->trans('{title} can’t be {verb} as it is now ({status}).', ['title' => $title, 'verb' => $this->trans('intent.past.'.$verb), 'status' => $this->lists->statusLabel($item->status)]),
            'trash' === $verb && $item->isTrashed() => $this->trans('{title} is in the trash already.', ['title' => $title]),
            'restore' === $verb && !$item->isTrashed() => $this->trans('{title} isn’t in the trash.', ['title' => $title]),
            default => null,
        };
        $parts = [['label' => $this->trans('intent.verb.'.$verb), 'kind' => 'verb'], ['label' => $item->title, 'kind' => 'item', 'status' => $item->status]];

        if ('schedule' === $verb && null !== $at) {
            $parts[] = ['label' => $this->when($at).' · '.$this->time->timezone()->getName(), 'kind' => 'time'];
        }

        return $this->intent($action, $arguments, $parts, [$step], $denied, $this->urls->generate('quire_admin_content_edit', ['type' => $item->type, 'id' => $item->id]));
    }

    private function person(string $verb, string $text): ?Intent
    {
        $user = $this->user($this->name($text));

        if (!$user instanceof User) {
            return null;
        }

        $suspend = 'suspend' === $verb;

        return $this->intent(
            $suspend ? 'user.suspend' : 'user.activate',
            ['user' => $user->id],
            [['label' => $this->trans('intent.verb.'.$verb), 'kind' => 'verb'], ['label' => $user->displayName, 'kind' => 'person']],
            [$suspend
                ? $this->trans('{name} can’t sign in any more, and is signed out on their next request.', ['name' => $user->displayName])
                : $this->trans('{name} can sign in again.', ['name' => $user->displayName])],
            match (true) {
                $suspend && !$user->isActive() => $this->trans('{name} is suspended already.', ['name' => $user->displayName]),
                !$suspend && $user->isActive() => $this->trans('{name} can sign in already.', ['name' => $user->displayName]),
                default => null,
            },
            $this->urls->generate('quire_admin_user', ['id' => $user->id]),
        );
    }

    private function invite(string $text): ?Intent
    {
        preg_match_all('/[^\s,;]+@[^\s,;]+\.[^\s,;]+/u', $text, $emails);

        if ([] === $emails[0]) {
            return null;
        }

        $role = null;

        if (1 === preg_match('/\b(?:as|als)\s+(?:an?\s+|ein(?:e|en)?\s+)?(\S+)/u', mb_strtolower($text), $match)) {
            $wanted = rtrim($match[1], 's');

            // The role's id, its English name or its name in the admin's language
            $english = $this->permissions->roles();

            foreach ($this->labels->roles() as $name => $label) {
                if (Role::GUEST !== $name && \in_array($wanted, [mb_strtolower($name), rtrim(mb_strtolower($label), 's'), rtrim(mb_strtolower($english[$name] ?? $name), 's')], true)) {
                    $role = $name;
                }
            }
        }

        $parts = [['label' => $this->trans('intent.verb.invite'), 'kind' => 'verb'], ...array_map(static fn (string $email): array => ['label' => $email, 'kind' => 'person'], $emails[0])];

        if (null !== $role) {
            $parts[] = ['label' => $this->trans('as {role}', ['role' => $this->labels->role($role)]), 'kind' => 'role'];
        }

        return $this->intent(
            'user.invite',
            ['users' => $emails[0], ...null === $role ? [] : ['roles' => [$role]]],
            $parts,
            [$this->trans('{emails} get an email to choose their own password; the link works once, for 7 days.', ['emails' => implode(', ', $emails[0])])],
            null,
            $this->urls->generate('quire_admin_users'),
        );
    }

    private function theme(string $text): ?Intent
    {
        $wanted = $this->name(mb_strtolower($text));
        $theme = array_find($this->themes->installed(), static fn ($manifest): bool => \in_array($wanted, [mb_strtolower($manifest->title), $manifest->id], true));

        if (null === $theme) {
            return null;
        }

        return $this->intent(
            'theme.use',
            ['theme' => $theme->id],
            [['label' => $this->trans('intent.verb.theme'), 'kind' => 'verb'], ['label' => $theme->title, 'kind' => 'theme']],
            [$this->trans('The site looks like the theme {theme}; it’s rebuilt, which takes a few seconds.', ['theme' => $theme->title])],
            $theme->id === $this->themes->active()?->id ? $this->trans('The site uses {theme} already.', ['theme' => $theme->title]) : null,
            $this->urls->generate('quire_admin_themes'),
        );
    }

    private function setting(string $text): Intent
    {
        $verb = ['label' => $this->trans('intent.verb.set'), 'kind' => 'verb'];

        if ('' === $this->name($text)) {
            return $this->settingOptions([$verb], $this->changeable(), '');
        }

        // "time zone to Europe/Berlin", "time zone to", or only the name while it's typed. A label may have "to" in it
        // ("Revisions to keep"): the "to" after which the name fits a setting best.
        preg_match_all('/\s+(?:to|auf|=)(?=\s|$)/u', $text, $splits, \PREG_OFFSET_CAPTURE);
        // Named in the words before the first "to", when nothing is
        [$name, $typed, $settings, $best] = [$this->name(substr($text, 0, $splits[0][0][1] ?? \strlen($text))), '', [], 0];

        foreach ([...$splits[0], ['', \strlen($text)]] as [$to, $at]) {
            [$candidate, $score] = $this->settingsNamed($this->name(substr($text, 0, $at)));

            if ($score > $best) {
                [$name, $typed, $settings, $best] = [$this->name(substr($text, 0, $at)), trim(substr($text, $at + \strlen($to)), " \"'“”"), $candidate, $score];
            }
        }

        if ([] === $settings) {
            return $this->notDone([$verb, ['label' => $name, 'kind' => 'setting']], $this->trans('No setting is called “{name}”. Try e.g. “set time zone to Europe/Berlin” or “set site title to Tournament News”.', ['name' => $name]));
        }

        if (\count($settings) > 1) {
            return $this->settingOptions([$verb], $settings, $typed);
        }

        $definition = $settings[0];
        $label = $this->labels->setting($definition);
        $parts = [$verb, ['label' => $label, 'kind' => 'setting']];
        $home = $this->homes->url($definition);
        $onItsPage = $this->trans('Change it on its page');

        // Never shown here; longer text, lists and JSON are changed where they're seen whole.
        if ($definition->sensitive || SettingType::List === $definition->type || SettingType::Json === $definition->type || 'textarea' === $definition->widget) {
            return $this->notDone($parts, $this->trans('{setting} is changed on its page.', ['setting' => $label]), $home, $onItsPage);
        }

        if (null !== $this->settings->lockedBy($definition->key)) {
            return $this->notDone($parts, $this->trans('It’s set by whoever runs the site.'), $home, $onItsPage);
        }

        $current = $this->settings->get($definition->key);

        if ('' === $typed) {
            $choices = array_values(array_filter($this->choicesOf($definition), static fn (mixed $choice): bool => $choice !== $current));

            return [] === $choices
                ? $this->notDone($parts, $this->trans('Say what to set it to, e.g. “set {setting} to …”.', ['setting' => mb_strtolower($label)]), $home, $onItsPage)
                : $this->notDone($parts, null, $home, $onItsPage, $this->valueOptions($definition, $choices), $this->trans('Set it to'));
        }

        $value = $this->value($definition, $typed);

        if ($value instanceof Ambiguous) {
            return $this->notDone([...$parts, ['label' => $typed, 'kind' => 'value']], null, $home, $onItsPage, $this->valueOptions($definition, $value->values), $this->trans('Which one?'));
        }

        $shown = $this->settingsForm->shown($definition, $value, short: true);
        $parts[] = ['label' => $shown, 'kind' => 'value'];
        $problem = $value === $current ? $this->trans('It’s {value} already.', ['value' => $shown]) : $this->settingsForm->problem($definition, $value);

        return $this->intent(
            'setting.set',
            ['setting' => $definition->key, 'value' => $value],
            $parts,
            [
                $this->trans('{setting}: {from} → {to}.', ['setting' => $label, 'from' => $this->settingsForm->shown($definition, $current, short: true), 'to' => $shown]),
                null === $problem ? (string) $this->lowering->deletes($definition->key, $value) : '',
            ],
            null === $problem || $value === $current ? $problem : $this->trans('Can’t set {setting}: {problem}', ['setting' => mb_strtolower($label), 'problem' => $problem]),
            $home,
        );
    }

    /**
     * The settings the words name best, which the person may see: by key, then by label or other words; and how well,
     * as {@see Words} scores it (4 for a key).
     *
     * @return array{list<SettingDefinition>, int}
     */
    private function settingsNamed(string $name): array
    {
        if ($this->schema->has($name)) {
            return [[$this->schema->get($name)], Words::SAME + 1];
        }

        $best = 0;
        $found = [];

        foreach ($this->changeable() as $definition) {
            $score = Words::best([$this->labels->setting($definition), (string) $definition->label, ...$this->finder->synonyms($definition)], $name);

            if ($score > $best) {
                [$best, $found] = [$score, []];
            }

            if ($score > 0 && $score === $best) {
                $found[] = $definition;
            }
        }

        return [$found, $best];
    }

    /**
     * The settings people may be offered here: those the admin shows, none that are sensitive.
     *
     * @return list<SettingDefinition>
     */
    private function changeable(): array
    {
        return array_values(array_filter(array_map(static fn (array $sentence): SettingDefinition => $sentence['entry']['definition'], $this->settingsForm->all()), static fn (SettingDefinition $definition): bool => !$definition->sensitive));
    }

    /**
     * Which setting the words mean, when they could mean several: each one with the value typed, or to be said.
     *
     * @param list<array{label: string, kind: string}> $parts
     * @param list<SettingDefinition>                  $settings
     */
    private function settingOptions(array $parts, array $settings, string $typed): Intent
    {
        $options = array_map(fn (SettingDefinition $definition): array => [
            'label' => $this->labels->setting($definition),
            'q' => 'set '.$this->labels->setting($definition).' to '.$typed,
            'runs' => false,
        ], $settings);

        return $this->notDone($parts, null, null, null, $options, $this->trans('Which setting?'));
    }

    /**
     * @param list<mixed> $values
     *
     * @return list<array{label: string, q: string, runs: bool}>
     */
    private function valueOptions(SettingDefinition $definition, array $values): array
    {
        // A few to choose from; more words find the rest.
        return array_map(fn (mixed $value): array => [
            'label' => $this->settingsForm->shown($definition, $value, short: true),
            'q' => 'set '.$definition->key.' to '.match (true) {
                \is_bool($value) => $value ? 'on' : 'off',
                null === $value => 'none',
                default => (string) (\is_scalar($value) ? $value : ''),
            },
            'runs' => true,
        ], \array_slice($values, 0, self::OPTIONS));
    }

    /**
     * What can be chosen for a setting: an enum's choices, on and off.
     *
     * @return list<mixed>
     */
    private function choicesOf(SettingDefinition $definition): array
    {
        return match ($definition->type) {
            SettingType::Bool => [true, false],
            SettingType::Enum => [...$definition->choices, ...$definition->nullable ? [null] : []],
            default => [],
        };
    }

    /**
     * The words understood, without an action to do: why not, where to do it instead, or what they may mean.
     *
     * @param list<array{label: string, kind: string}>          $parts
     * @param list<array{label: string, q: string, runs: bool}> $options
     */
    private function notDone(array $parts, ?string $denied, ?string $change = null, ?string $changeLabel = null, array $options = [], ?string $question = null): Intent
    {
        return new Intent('', [], $parts, [], null, $denied, $change, $options, $question, $changeLabel);
    }

    /**
     * A value as the setting's type takes it, from whole words: "on" for a switch, a choice by its label, a number in
     * digits. Where the words fit more than one choice: {@see Ambiguous}. Where they fit none: the text, which
     * the setting's check then refuses.
     */
    private function value(SettingDefinition $definition, string $text): mixed
    {
        $lower = mb_strtolower($text);
        $empty = \in_array($lower, ['none', 'empty', 'clear', 'nothing', 'not set', 'leer', 'nichts', 'keine'], true);

        return match (true) {
            $empty && $definition->nullable => null,
            $empty && SettingType::String === $definition->type && '' === $definition->default => '',
            // Refused: it always needs a value
            $empty => null,
            SettingType::Int === $definition->type && null !== $definition->unlimited && \in_array($lower, ['all', 'everything', 'forever', 'keep all', 'unlimited', 'alle', 'alles', 'immer'], true) => 0,
            SettingType::Int === $definition->type => 1 === preg_match('/^\d{1,18}$/', $text) ? (int) $text : $text,
            SettingType::Float === $definition->type => 1 === preg_match('/^\d{1,15}(?:[.,]\d{1,15})?$/', $text) ? (float) str_replace(',', '.', $text) : $text,
            SettingType::Bool === $definition->type, SettingType::Enum === $definition->type => $this->choice($definition, $text),
            'site.locale' === $definition->key => $this->language($text) ?? $text,
            default => $text,
        };
    }

    /**
     * The choice the words say: one of them by its value or its label, as whole words; a negation in the words must
     * agree with the choice's ("don't allow" never picks "allow"). Yes and no, on and off, for a switch and for two
     * choices of which one says no.
     */
    private function choice(SettingDefinition $definition, string $text): mixed
    {
        $choices = $this->choicesOf($definition);
        $names = fn (mixed $choice): array => array_values(array_unique(array_filter([
            \is_bool($choice) ? ($choice ? 'on' : 'off') : (string) (\is_scalar($choice) ? $choice : ''),
            $this->settingsForm->shown($definition, $choice),
            $this->settingsForm->shown($definition, $choice, short: true),
            $definition->valueLabel($choice) ?? '',
        ], static fn (string $name): bool => '' !== $name)));
        $lower = mb_strtolower($text);

        $same = array_values(array_filter($choices, static fn (mixed $choice): bool => \in_array($lower, array_map(mb_strtolower(...), $names($choice)), true)));

        if (1 === \count($same)) {
            return $same[0];
        }

        $yes = \in_array($lower, ['on', 'yes', 'true', 'an', 'ja', 'enable', 'enabled', 'allow', 'allowed'], true);
        $no = \in_array($lower, ['off', 'no', 'false', 'aus', 'nein', 'disable', 'disabled'], true);

        if (($yes || $no) && 2 === \count($choices)) {
            $negative = array_values(array_filter($choices, static fn (mixed $choice): bool => false === $choice || array_any($names($choice), self::negated(...))));

            if (1 === \count($negative)) {
                return $no ? $negative[0] : array_find($choices, static fn (mixed $choice): bool => $choice !== $negative[0]);
            }
        }

        $words = Words::of($text);
        $fits = [] === $words ? [] : array_values(array_filter($choices, static fn (mixed $choice): bool => array_any($names($choice), static fn (string $name): bool => self::negated($name) === self::negated($text) && [] === array_diff($words, Words::of($name)))));

        return match (\count($fits)) {
            0 => $text,
            1 => $fits[0],
            default => new Ambiguous($fits),
        };
    }

    /**
     * Whether the words say no: "don't", "not", "never", "stay away".
     */
    private static function negated(string $words): bool
    {
        return 1 === preg_match('/\b(?:not|never|no|don[’\']?t|doesn[’\']?t|can[’\']?t|cannot|won[’\']?t|isn[’\']?t|aren[’\']?t|nicht|nie|kein\w*)\b|stay away/iu', $words);
    }

    /**
     * A language's tag by its name: in English, in the admin's language or in its own ("german", "Deutsch").
     */
    private function language(string $text): ?string
    {
        $lower = mb_strtolower($text);

        $tags = \ResourceBundle::getLocales('');

        foreach (\is_array($tags) ? $tags : [] as $tag) {
            if (!\is_string($tag) || str_contains($tag, '_')) {
                continue;
            }

            foreach (['en', $this->translator->getLocale(), $tag] as $in) {
                if (mb_strtolower((string) \Locale::getDisplayLanguage($tag, $in)) === $lower) {
                    return $tag;
                }
            }
        }

        return null;
    }

    /**
     * The item whose title the words say best: the same title, else the one search ranks first.
     */
    private function item(string $words, bool $withTrashed): ?Content
    {
        if ('' === $words) {
            return null;
        }

        $best = null;
        $score = 0.0;

        foreach ($this->lists->listableTypes() as $type) {
            foreach ($this->lists->query($type, $withTrashed)->search($words, prefix: true)->limit(5)->get() as $item) {
                similar_text(mb_strtolower($item->title), $words, $percent);
                $percent += mb_strtolower($item->title) === $words ? 100 : 0;

                if ($percent > $score) {
                    [$best, $score] = [$item, $percent];
                }
            }
        }

        return $best;
    }

    private function user(string $words): ?User
    {
        if ('' === $words) {
            return null;
        }

        return $this->users->findByReference($words) ?? ($this->users->search($words, limit: 1)['users'][0] ?? null);
    }

    /**
     * The name in the words, without "the", "post" and the like.
     */
    private function name(string $words): string
    {
        return trim((string) preg_replace(self::FILLERS, '', mb_strtolower(trim($words, " \"'“”.!?"))));
    }

    private function when(\DateTimeImmutable $at): string
    {
        $formatter = new \IntlDateFormatter($this->translator->getLocale(), \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $this->time->timezone(), null, 'EEE d MMM, HH:mm');

        return (string) $formatter->format($at);
    }

    /**
     * @param array<string, mixed>                          $arguments
     * @param list<array{label: string, kind: string, ...}> $parts
     * @param list<string>                                  $steps
     */
    private function intent(string $action, array $arguments, array $parts, array $steps, ?string $denied, ?string $change): Intent
    {
        try {
            $denied ??= $this->actions->denied($action, $arguments);
            $command = $this->actions->commandLine($action, $arguments);
        } catch (InvalidArgumentsException $e) {
            $denied ??= implode(' ', $e->errors);
            $command = null;
        }

        return new Intent($action, $arguments, $parts, array_values(array_filter($steps, static fn (string $step): bool => '' !== $step)), $command, $denied, $change);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function trans(string $message, array $parameters = []): string
    {
        return $this->translator->trans($message, $parameters, 'quire-admin');
    }
}
