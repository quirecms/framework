<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;

/**
 * What people read says nothing of what's behind it: no package names, environment variables, class names or
 * console commands in any text of the shipped packages, in any language. The admin shows those apart, with
 * quire_admin_technical(), to people who switched on "Developer details".
 */
final class PlainTextsTest extends TestCase
{
    /** What's behind the admin, by what it is */
    public const array TECHNICAL = [
        'a package' => '~(?<![\w./:-])(?:quire|quirecms|symfony|doctrine|twig)/[a-z][a-z0-9-]++(?!\w|/|\.\w)~',
        'an environment variable' => '/\b[A-Z][A-Z0-9]*_[A-Z0-9_]+\b/',
        'a class' => '/\b[A-Z]\w+\\\\[A-Z]\w+/',
        'a console command' => '~\bbin/console\b|\bcomposer (?:require|install|update)\b~',
    ];

    #[DataProvider('catalogs')]
    public function testTextsSayNothingTechnical(string $file): void
    {
        $texts = Yaml::parseFile($file);
        self::assertIsArray($texts);
        $found = [];

        foreach ($texts as $key => $text) {
            foreach (self::TECHNICAL as $what => $pattern) {
                foreach ([(string) $key, \is_string($text) ? $text : ''] as $read) {
                    if (1 === preg_match($pattern, $read, $match)) {
                        $found[] = $what.', '.$match[0].': '.$read;
                    }
                }
            }
        }

        self::assertSame([], array_values(array_unique($found)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function catalogs(): iterable
    {
        foreach (new Finder()->files()->name('*.yaml')->in(__DIR__.'/../../packages/*/translations')->sortByName() as $file) {
            yield $file->getFilename() => [$file->getPathname()];
        }
    }

    #[DataProvider('examples')]
    public function testItFindsThem(?string $what, string $text): void
    {
        self::assertSame(null === $what ? [] : [$what], array_keys(array_filter(self::TECHNICAL, static fn (string $pattern): bool => 1 === preg_match($pattern, $text))));
    }

    /**
     * @return iterable<array{?string, string}>
     */
    public static function examples(): iterable
    {
        yield ['a package', 'Services come through quire/privacy.'];
        yield ['an environment variable', 'No mail server is set (MAILER_DSN).'];
        yield ['a class', 'Widgets implement App\Widget.'];
        yield ['a console command', 'See why with "bin/console messenger:failed:show".'];
        yield [null, 'A path such as /images/share.png, at https://example.com/quire/news, on YYYY-MM-DD.'];
    }
}
