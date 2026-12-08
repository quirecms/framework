<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use Quire\Http\SiteAddress;
use Quire\Runtime\SiteReport;
use Quire\SecurityTxt\SecurityTxt;
use Quire\Settings\Exception\InvalidSettingValueException;
use Quire\Testing\ExtensionTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RouterInterface;

/**
 * /.well-known/security.txt (RFC 9116), from the site's settings.
 */
final class SecurityTxtTest extends ExtensionTestCase
{
    use ClockSensitiveTrait;

    public function testNotServedWithoutContacts(): void
    {
        $this->client->request('GET', '/.well-known/security.txt');

        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->warnings(), 'A site without contacts isn\'t warned about them.');
    }

    public function testServedFromTheSettingsAndDatedWhenTheContactsChange(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-08 22:30:00+01:00'));
        $this->settings()->set(SecurityTxt::CONTACTS, ['mailto:security@example.com', 'https://example.com/report']);
        $this->settings()->set(SecurityTxt::POLICY, '/security');

        self::assertSame('2026-12-08', $this->settings()->get(SecurityTxt::REVIEWED_AT), 'Checked when they were saved, in UTC.');

        // The address comes from the configuration, not from the Host the visitor sent.
        $this->client->request('GET', '/.well-known/security.txt', server: ['HTTP_HOST' => 'attacker.example']);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/plain; charset=utf-8');
        self::assertSame(<<<'TXT'
            Contact: mailto:security@example.com
            Contact: https://example.com/report
            Expires: 2027-12-07T00:00:00Z
            Policy: http://localhost/security
            Preferred-Languages: en
            Canonical: http://localhost/.well-known/security.txt

            TXT, $this->client->getResponse()->getContent());
    }

    public function testWithoutAConfiguredAddressNothingNamesTheSite(): void
    {
        // A site with no DEFAULT_URI: the Host a visitor sends must not end up in a publicly cached file.
        self::getContainer()->set(SiteAddress::class, new SiteAddress($this->service(RouterInterface::class), $this->service(RequestStack::class)));
        self::mockTime(new \DateTimeImmutable('2026-12-08 12:00:00+00:00'));
        $this->settings()->set(SecurityTxt::CONTACTS, ['mailto:security@example.com']);
        $this->settings()->set(SecurityTxt::POLICY, '/security');

        $this->client->request('GET', '/.well-known/security.txt', server: ['HTTP_HOST' => 'attacker.example']);

        self::assertResponseIsSuccessful();
        self::assertSame("Contact: mailto:security@example.com\nExpires: 2027-12-07T00:00:00Z\nPreferred-Languages: en\n", $this->client->getResponse()->getContent());

        // A policy at an https:// address names no host of the request, so it stays.
        $this->settings()->set(SecurityTxt::POLICY, 'https://example.com/security');
        $this->client->request('GET', '/.well-known/security.txt', server: ['HTTP_HOST' => 'attacker.example']);
        self::assertStringContainsString("Policy: https://example.com/security\n", $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('attacker.example', (string) $this->client->getResponse()->getContent());
    }

    public function testExpiresDoesntMoveAndTheReportWarnsBeforeIt(): void
    {
        $clock = self::mockTime(new \DateTimeImmutable('2026-01-10 12:00:00+00:00'));
        \assert($clock instanceof MockClock);
        $this->settings()->set(SecurityTxt::CONTACTS, ['mailto:security@example.com']);
        self::assertSame([], $this->warnings());

        // 29 days before it expires (2027-01-09)
        $clock->modify('+335 days');
        self::assertStringContainsString('Expires: 2027-01-09T00:00:00Z', $this->securityTxt());
        self::assertSame(['/.well-known/security.txt expires on 2027-01-09. Check the security contacts and set "site.security_reviewed_at" to today\'s date.'], $this->warnings());

        // Lapsed: still served, as it was, and the report says so.
        $clock->modify('+60 days');
        self::assertStringContainsString('Expires: 2027-01-09T00:00:00Z', $this->securityTxt());
        self::assertStringContainsString('expired on 2027-01-09', $this->warnings()[0] ?? '');

        // Checked again: a year from today.
        $this->settings()->set(SecurityTxt::REVIEWED_AT, '2027-03-10');
        self::assertStringContainsString('Expires: 2028-03-08T00:00:00Z', $this->securityTxt());
        self::assertSame([], $this->warnings());
    }

    public function testNotServedWhileTheContactsWereNeverChecked(): void
    {
        $this->settings()->set(SecurityTxt::CONTACTS, ['mailto:security@example.com']);
        $this->settings()->restoreDefault(SecurityTxt::REVIEWED_AT);

        $this->client->request('GET', '/.well-known/security.txt');
        self::assertResponseStatusCodeSame(404);
        self::assertStringContainsString('never confirmed', $this->warnings()[0] ?? '');
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function refused(): iterable
    {
        yield 'plain http' => [SecurityTxt::CONTACTS, ['http://example.com/report']];
        yield 'a script' => [SecurityTxt::CONTACTS, ['javascript:alert(1)']];
        yield 'an address alone' => [SecurityTxt::CONTACTS, ['security@example.com']];
        yield 'a line break, adding a field' => [SecurityTxt::CONTACTS, ["mailto:a@example.com\nExpires: 2099-01-01T00:00:00Z"]];
        yield 'not a string' => [SecurityTxt::CONTACTS, [42]];
        yield 'a policy over http' => [SecurityTxt::POLICY, 'http://example.com/security'];
        yield 'a policy with a line break' => [SecurityTxt::POLICY, "/security\nContact: mailto:x@evil.example"];
        yield 'a date that doesn\'t exist' => [SecurityTxt::REVIEWED_AT, '2026-02-30'];
        yield 'a date in another format' => [SecurityTxt::REVIEWED_AT, '08.12.2026'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refused')]
    public function testRefusesWhatWouldMakeABadFile(string $key, mixed $value): void
    {
        $this->expectException(InvalidSettingValueException::class);
        $this->settings()->set($key, $value);
    }

    private function securityTxt(): string
    {
        $this->client->request('GET', '/.well-known/security.txt');
        self::assertResponseIsSuccessful();

        return (string) $this->client->getResponse()->getContent();
    }

    /**
     * @return list<string> The report's warnings about security.txt
     */
    private function warnings(): array
    {
        return array_values(array_filter(self::getContainer()->get(SiteReport::class)->report()['warnings'], static fn (string $w): bool => str_contains($w, 'security')));
    }
}
