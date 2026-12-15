<?php

declare(strict_types=1);

namespace Quire\Admin\Site;

use Quire\Admin\Extend\Admin;
use Quire\Admin\Navigation\AdminMenu;
use Quire\Admin\Navigation\MenuItem;
use Quire\Extension\ExtensionType;
use Quire\Extension\InstalledExtensions;
use Quire\Settings\SettingDefinition;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Where each setting is, for the current user: on the page its extension declared for it, or in General. One
 * place each, and always one they can open: when the extension's page isn't open to them, or it has none, its
 * settings are in General.
 *
 * @internal
 */
final readonly class SettingHomes
{
    /** The part of General with the settings of extensions that have no page for them */
    public const string OTHERS = 'others';

    /** The part with what the site itself declares, outside the groups there are */
    public const string OWN = 'own';

    /** Before the name of a declared group: it can be any, also that of another part */
    public const string GROUP = 'group.';

    /**
     * @param array<string, string> $pages Menu entries, by the extension whose settings their page shows
     */
    public function __construct(
        #[Autowire(param: Admin::SETTINGS_PARAMETER)]
        private array $pages,
        private AdminMenu $menu,
        private InstalledExtensions $installed,
        private UrlGeneratorInterface $urls,
    ) {
    }

    /**
     * The page of its own the owner's settings are on; null when they're in General.
     */
    public function page(string $owner): ?MenuItem
    {
        return isset($this->pages[$owner]) ? $this->menu->entry($this->pages[$owner]) : null;
    }

    /**
     * The part of General a setting is in: its group's, its theme's, the site's own or the other extensions'.
     */
    public function part(SettingDefinition $definition): string
    {
        $manifest = $this->installed->extensionsAndThemes()[$definition->owner] ?? null;

        return match (true) {
            // Core's, the site's and the admin's
            null === $manifest, Admin::EXTENSION === $definition->owner => null === $definition->group ? self::OWN : self::GROUP.$definition->group,
            ExtensionType::Theme === $manifest->type => 'theme.'.$definition->owner,
            default => self::OTHERS,
        };
    }

    /**
     * The address of the setting's value where it lives.
     */
    public function url(SettingDefinition $definition): string
    {
        return ($this->page($definition->owner)->url ?? $this->urls->generate('quire_admin_settings')).'#'.self::anchor($definition->key);
    }

    /**
     * The ID of the setting's value on its page.
     */
    public static function anchor(string $key): string
    {
        return 'value-'.str_replace('.', '-', $key);
    }
}
