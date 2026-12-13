<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Doctrine\DBAL\Connection;
use Quire\User\CreateUser;
use Quire\User\Security\Confirmation;
use Quire\User\UserWriter;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * "Confirm it's you" on requests that keep no session, on a firewall that does.
 */
final class ConfirmationTest extends KernelTestCase
{
    private const string PASSWORD = 'correct horse';

    private Connection $connection;

    private Confirmation $confirmation;

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        self::getContainer()->get('quire.rate_limiter')->clear();
        $this->confirmation = self::getContainer()->get(Confirmation::class);
        $ada = self::getContainer()->get(UserWriter::class)->create(new CreateUser('Ada', 'ada@confirmation.example', password: self::PASSWORD));
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($ada, 'main', $ada->getRoles()));
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    public function testAStatelessRouteLeavesTheSessionAlone(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $this->on($session);
        self::assertTrue($this->confirmation->confirm(self::PASSWORD));
        self::assertTrue($this->confirmation->isFresh());

        $used = $session->getUsageIndex();
        $this->on($session, stateless: true);
        self::assertFalse($this->confirmation->isFresh());
        self::assertFalse($this->confirmation->confirm(self::PASSWORD));
        self::assertSame($used, $session->getUsageIndex());
    }

    public function testWithoutASessionNoAttemptIsCounted(): void
    {
        $this->on(null);

        // More than the limit of 5
        foreach (range(1, 6) as $attempt) {
            self::assertFalse($this->confirmation->confirm(self::PASSWORD), "Attempt $attempt");
        }

        $this->on(new Session(new MockArraySessionStorage()));
        self::assertTrue($this->confirmation->confirm(self::PASSWORD));
    }

    private function on(?Session $session, bool $stateless = false): void
    {
        $requests = self::getContainer()->get(RequestStack::class);
        $requests->pop();
        $request = Request::create('/');
        $request->attributes->set('_stateless', $stateless);

        if ($session instanceof Session) {
            $request->setSession($session);
        }

        $requests->push($request);
    }
}
