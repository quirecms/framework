<?php

declare(strict_types=1);

namespace Quire\Admin\Intent;

use Quire\Admin\Content\ContentLists;
use Quire\Admin\Content\ItemVersions;
use Quire\Admin\Controller\SettingsController;
use Quire\Admin\Controller\UsersController;
use Quire\Admin\Navigation\AdminMenu;
use Quire\Admin\Site\SettingHomes;
use Quire\Admin\Site\SettingsForm;
use Quire\Content\Type\Versioning;
use Quire\Extend\ExtenderContext;
use Quire\Settings\SettingDefinition;
use Quire\Translation\Labels;
use Quire\User\UserRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Finds what the words name, among what the person may open: content (by its text), people (by name,
 * username or email), settings (by label, other words or key) and the admin's own pages (by their name or other
 * words). Labels and other words are compared without the words around a question ({@see Words}). A type's
 * versions of one thing are one result.
 *
 * @internal
 *
 * @phpstan-type Found array{label: string, detail: string, url: string, status?: string}
 */
final readonly class Finder
{
    private const int EACH = 6;

    public function __construct(
        private ContentLists $lists,
        private ItemVersions $versions,
        private UserRepository $users,
        private SettingsForm $settings,
        private AdminMenu $menu,
        private Security $security,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private Labels $labels,
        private SettingHomes $homes,
    ) {
    }

    /**
     * @return array<string, list<Found>> By kind: content, people, settings, pages; only kinds with results
     */
    public function find(string $words): array
    {
        $words = trim($words);

        if ('' === $words) {
            return [];
        }

        $lower = mb_strtolower($words);
        $found = ['content' => [], 'people' => [], 'settings' => [], 'pages' => []];

        foreach ($this->menu->sections() as $items) {
            foreach ($items as $item) {
                if (str_contains(mb_strtolower($item->label), $lower) || Words::best([$item->label, ...$item->synonyms], $words) > 0) {
                    $found['pages'][] = ['label' => $item->label, 'detail' => $this->translator->trans('Page of the admin', [], 'quire-admin'), 'url' => $item->url];
                }
            }
        }

        foreach ($this->lists->listableTypes() as $type) {
            $versioning = $type->versioning;
            $items = $versioning instanceof Versioning ? $this->versions->search($type, $versioning, $words, self::EACH) : $this->lists->query($type)->search($words, prefix: true)->limit(self::EACH)->get();
            $details = $versioning instanceof Versioning ? $this->versions->details($type, $versioning, $items) : [];

            foreach ($items as $item) {
                $found['content'][] = ['label' => $item->title, 'detail' => implode(' · ', [$this->labels->type($type), ...$details[$item->id] ?? []]), 'url' => $this->urls->generate('quire_admin_content_edit', ['type' => $type->id, 'id' => $item->id]), 'status' => $item->status];
            }
        }

        if ($this->security->isGranted(UsersController::ABILITY)) {
            foreach ($this->users->search($words, limit: self::EACH)['users'] as $user) {
                $found['people'][] = ['label' => $user->displayName, 'detail' => $user->email ?? $user->username, 'url' => $this->urls->generate('quire_admin_user', ['id' => $user->id])];
            }
        }

        if ($this->security->isGranted(SettingsController::ABILITY)) {
            foreach ($this->settings->all() as $sentence) {
                $definition = $sentence['entry']['definition'];

                if (str_contains(mb_strtolower($sentence['entry']['label']), $lower) || str_contains($definition->key, $lower) || Words::best([$sentence['entry']['label'], ...$this->synonyms($definition)], $words) > 0) {
                    $found['settings'][] = ['label' => $sentence['entry']['label'], 'detail' => $sentence['shown'], 'url' => $this->homes->url($definition)];
                }
            }
        }

        return array_map(static fn (array $list): array => \array_slice($list, 0, self::EACH), array_filter($found));
    }

    /**
     * A setting's other words, in English and in the admin's language.
     *
     * @return list<string>
     */
    public function synonyms(SettingDefinition $definition): array
    {
        $owner = null === $definition->contentType ? $definition->owner : ExtenderContext::CORE;

        return array_values(array_unique([...$definition->synonyms, ...array_map(fn (string $synonym): string => $this->labels->owned($synonym, $owner), $definition->synonyms)]));
    }
}
