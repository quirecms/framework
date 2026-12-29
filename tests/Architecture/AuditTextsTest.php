<?php

declare(strict_types=1);

namespace Quire\Tests\Architecture;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;

/**
 * Every action the shipped packages record in the activity log has a text in each language they ship: without
 * one, people only read that something was changed. Every name with a dot in a class that records counts as an
 * action, so one that isn't must be listed here.
 */
final class AuditTextsTest extends TestCase
{
    /** Commands, abilities and services named in the classes that record */
    private const array NOT_ACTIONS = ['cache.app', 'kernel.environment', 'quire-media.replace', 'quire-newsletter.manage', 'role.grant', 'role.revoke', 'user.activate', 'user.suspend'];

    #[DataProvider('locales')]
    public function testEveryRecordedActionHasAText(string $locale): void
    {
        $texts = [];

        foreach (new Finder()->files()->name('quire*+intl-icu.'.$locale.'.yaml')->in(self::packages().'/*/translations') as $file) {
            $parsed = Yaml::parseFile($file->getPathname());
            self::assertIsArray($parsed);
            $texts[strstr($file->getFilename(), '+', true)] = $parsed;
        }

        $without = [];

        foreach (self::actions() as $action) {
            $prefix = (string) strstr($action, '.', true);
            $domain = str_starts_with($prefix, 'quire-') ? $prefix : 'quire-admin';

            if (!isset($texts[$domain]['audit.'.$action])) {
                $without[] = $action.' in '.$domain;
            }
        }

        self::assertSame([], $without);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function locales(): iterable
    {
        foreach (['en', 'de', 'mk'] as $locale) {
            yield $locale => [$locale];
        }
    }

    public function testTheActionsAreFound(): void
    {
        $actions = self::actions();

        // One from each way of recording: a literal, a constant, a choice between two, one amended later
        foreach (['personal_data.request_created', 'schema.apply', 'user.suspended', 'user.registered', 'role.strict_granted', 'quire-media.takedown', 'quire-forms.submission_deleted'] as $action) {
            self::assertContains($action, $actions);
        }
    }

    /**
     * @return list<string>
     */
    private static function actions(): array
    {
        $actions = [];

        foreach (new Finder()->files()->name('*.php')->in(self::packages().'/*/src') as $file) {
            $code = $file->getContents();

            // The log's own namespace doesn't import it
            if (!str_contains($code, 'Quire\Audit\AuditLog;') && !str_contains($code, 'namespace Quire\Audit\Internal;')) {
                continue;
            }

            if (1 === preg_match('/->(?:record|amend)\(/', $code)) {
                preg_match_all("/(?<!command\()'([a-z][a-z_-]*\.[a-z_]+)'/", $code, $found);
                $actions = [...$actions, ...$found[1]];
            }
        }

        return array_values(array_diff(array_unique($actions), self::NOT_ACTIONS));
    }

    private static function packages(): string
    {
        return \dirname(__DIR__, 2).'/packages';
    }
}
