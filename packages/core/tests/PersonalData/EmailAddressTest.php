<?php

declare(strict_types=1);

namespace Quire\Tests\PersonalData;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Quire\PersonalData\EmailAddress;

final class EmailAddressTest extends TestCase
{
    public function testAnAddressIsTrimmedNormalizedAndLowercase(): void
    {
        self::assertSame("zo\u{EB}@example.test", EmailAddress::parse(" Zoe\u{308}@Example.TEST ")->value);
        self::assertSame(254, mb_strlen(EmailAddress::parse(str_repeat("\u{1F642}", 241).'@example.test')->value));
    }

    #[DataProvider('refused')]
    public function testWhatIsNotAnAddressIsRefused(string $address): void
    {
        $this->expectException(\InvalidArgumentException::class);
        EmailAddress::parse($address);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'no domain' => ['ada'];
        yield 'a line break' => ["\"a\r\nRCPT TO:<b@example.test>\"@example.test"];
        yield 'more than 254 characters' => [str_repeat('a', 242).'@example.test'];
        // 220 characters once normalized, five bytes each before: refused for its bytes, without normalizing it
        yield 'more bytes than 254 characters have' => [str_repeat("u\u{308}\u{304}", 220).'@example.test'];
    }
}
