<?php

declare(strict_types=1);

namespace Quire\Tests\Mail;

use PHPUnit\Framework\TestCase;
use Quire\Mail\Mail;
use Symfony\Component\Mime\Address;

/**
 * What an email can say. A way to set the sender, copies or headers is a decision, so a new method
 * shows up here first.
 */
final class MailTest extends TestCase
{
    public function testItHasNoWayToSetTheSenderCopiesOrHeaders(): void
    {
        $methods = array_map(static fn (\ReflectionMethod $method): string => $method->getName(), new \ReflectionClass(Mail::class)->getMethods(\ReflectionMethod::IS_PUBLIC));
        sort($methods);

        // bulk() adds exactly the two one-click unsubscribe headers, for a URL at the site's address (MailerTest)
        self::assertSame(['bulk', 'context', 'locale', 'replyTo', 'subject', 'template', 'to'], $methods);
    }

    public function testEachChangeIsANewEmail(): void
    {
        $mail = Mail::to('ada@example.test');
        $other = $mail->template('@acme/email/x')->subject('Hi {name}', ['name' => 'Ada'], 'acme')->context(['a' => 1])->locale('de')->replyTo(new Address('grace@example.test', 'Grace'));

        self::assertNull($mail->template);
        self::assertSame(['@acme/email/x', 'Hi {name}', ['name' => 'Ada'], 'acme', ['a' => 1], 'de', 'grace@example.test', 'Grace'], [$other->template, $other->subject, $other->subjectParameters, $other->domain, $other->context, $other->locale, $other->replyTo?->getAddress(), $other->replyTo?->getName()]);
    }

    public function testAddressesAreAddressesAndNamesAreNames(): void
    {
        self::assertSame('"Ada" <ada@example.test>', Mail::to('ada@example.test', 'Ada')->recipient->toString());
        self::assertSame('"Ada L." <ada@example.test>', Mail::to(new Address('ada@example.test', 'Ada'), 'Ada L.')->recipient->toString());
        self::assertSame('AdaBcc: x@evil.test', Mail::to('ada@example.test', "Ada\r\nBcc: x@evil.test")->recipient->getName(), 'Line breaks never reach a header.');

        $this->expectException(\InvalidArgumentException::class);
        Mail::to('not an address');
    }
}
