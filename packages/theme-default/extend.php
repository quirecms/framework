<?php

declare(strict_types=1);

use Quire\Extend;

/*
 * Quire's default theme. Child themes inherit its templates, stylesheet and settings: add a stylesheet of
 * your own to change the look, and override the templates you want to change.
 */
return [
    // Explicitly this theme's file, so a child theme's stylesheet adds to it instead of replacing it.
    new Extend\Assets()
        ->stylesheet('quire-theme-default/style.css'),

    new Extend\Settings()
        ->define('theme.quire-theme-default.accent', 'enum', 'blue', label: 'Accent color', help: 'The color of links and highlights. Every choice is readable in light and dark mode.', group: 'appearance', choices: ['blue', 'green', 'purple', 'orange', 'red'])
        ->define('theme.quire-theme-default.show_dates', 'bool', true, label: 'Show dates', help: 'Show the publication date of posts. Without dates, the home page has no "This week" and no months.', group: 'appearance')
        ->define('theme.quire-theme-default.show_credit', 'bool', true, label: 'Show "This site runs on Quire"', help: 'The credit at the bottom of every page.', group: 'appearance')
        ->define('theme.quire-theme-default.show_loads_nothing', 'bool', true, label: 'Show "This site loads nothing from other companies"', help: 'In the footer, and only while it\'s true: Quire checks the security policy the site sends, so a service, a font or an image from another site removes it.', group: 'appearance'),
];
