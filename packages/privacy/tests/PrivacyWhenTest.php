<?php

declare(strict_types=1);

namespace Quire\Privacy\Tests;

use PHPUnit\Framework\TestCase;
use Quire\Formatter\FormatContext;
use Quire\Formatter\FormatterProfile;
use Quire\Formatter\Shortcode;
use Quire\Privacy\Category;
use Quire\Privacy\Internal\Formatter\WhenShortcode;
use Quire\Privacy\Services;
use Quire\Privacy\Tests\Fixtures\ToggledSwitch;

/**
 * [[privacy_when service="…"]]…[[/privacy_when]]: a part of the privacy notice only while that service
 * runs, or with "off" only while it doesn't, decided from the services as they are when it's shown. An ID
 * the site doesn't declare is shown as written.
 */
final class PrivacyWhenTest extends TestCase
{
    public function testShownWhileTheServiceRuns(): void
    {
        self::assertSame('<p>Analytics.</p>', $this->render(true, 'service="acme-stats"'));
        self::assertSame('', $this->render(true, 'service="acme-stats" off'));
    }

    public function testTheOffPartWhileItsSwitchTurnsItOff(): void
    {
        self::assertSame('', $this->render(false, 'service="acme-stats"'), 'Declared, but the owner hasn\'t turned it on.');
        self::assertSame('<p>Analytics.</p>', $this->render(false, 'service="acme-stats" off'));
    }

    public function testFollowsTheSwitchWhenShownAgain(): void
    {
        $switch = new ToggledSwitch(false);
        $services = new Services([$this->declaration()], [$switch]);
        self::assertSame('', $this->renderWith($services, 'service="acme-stats"'));

        $switch->enabled = true;
        $services->reset();
        self::assertSame('<p>Analytics.</p>', $this->renderWith($services, 'service="acme-stats"'), 'Turned on in the settings: shown, without editing the page.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknown(): iterable
    {
        yield 'misspelled' => ['service="acme-stat"'];
        yield 'no service' => ['off'];
        yield 'an empty one' => ['service=""'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unknown')]
    public function testAServiceTheSiteDoesntDeclareIsShownAsWritten(string $attributes): void
    {
        $source = '[[privacy_when '.$attributes.']]';

        self::assertSame('<p>'.htmlspecialchars($source).'</p>', $this->render(true, $attributes), 'Neither hidden nor shown without anyone noticing.');
        self::assertSame('<p>'.htmlspecialchars($source).'</p>', $this->render(false, $attributes));
    }

    public function testTheSourceIsEscaped(): void
    {
        $shortcode = new Shortcode('privacy_when', ['service' => '<b>x</b>'], '[[privacy_when service="<b>x</b>"]]', 'Analytics.');

        self::assertSame('<p>[[privacy_when service=&quot;&lt;b&gt;x&lt;/b&gt;&quot;]]</p>', new WhenShortcode(new Services([$this->declaration()]))->render($shortcode, $this->context()));
    }

    private function render(bool $on, string $attributes): string
    {
        return $this->renderWith(new Services([$this->declaration()], [new ToggledSwitch($on)]), $attributes);
    }

    private function renderWith(Services $services, string $attributes): string
    {
        $parsed = [];
        preg_match_all('/(\w+)(?:="([^"]*)")?/', $attributes, $matches, \PREG_SET_ORDER);
        foreach ($matches as $match) {
            $parsed[$match[1]] = isset($match[2]) ? $match[2] : true;
        }

        $shortcode = new Shortcode('privacy_when', $parsed, '[[privacy_when '.$attributes.']]', 'Analytics.');

        return new WhenShortcode($services)->render($shortcode, $this->context());
    }

    private function context(): FormatContext
    {
        $context = new FormatContext(new FormatterProfile('test', 'test', ['markdown']), 'markdown');
        $context->renderBodiesWith(static fn (string $body): string => '<p>'.$body.'</p>');

        return $context;
    }

    /**
     * @return array{id: string, label: string, category: string, vendor: string, purpose: string, cookies: list<array{string, string, string}>, hosts: array<string, list<string>>, retention: ?string, policy_url: ?string, script: ?string, config: array<string, scalar>, owner: string, switched: bool, runtime: list<string>, path: string}
     */
    private function declaration(): array
    {
        return [
            'id' => 'acme-stats', 'label' => 'Acme Stats', 'category' => Category::Statistics->value, 'vendor' => 'Acme', 'purpose' => 'Counts.',
            'cookies' => [], 'hosts' => [], 'retention' => null, 'policy_url' => null, 'script' => null,
            'config' => [], 'owner' => 'acme', 'switched' => true, 'runtime' => [], 'path' => __DIR__,
        ];
    }
}
