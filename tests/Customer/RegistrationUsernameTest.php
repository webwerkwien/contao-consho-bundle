<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Customer;

use Contao\Module;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Webwerkwien\ContaoConshoBundle\Customer\RegistrationUsername;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

/**
 * KK-3: a registration without the username field gets the e-mail address as
 * username, as accounts from an order do (K1-4) — otherwise nobody can log in.
 */
final class RegistrationUsernameTest extends TestCase
{
    private Connection $connection;

    /** @var list<string> */
    private array $warnings = [];

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        DcaSchema::createCore($this->connection, 'tl_member');
    }

    public function testOhneBenutzernamenWirdDieAdresseGesetzt(): void
    {
        $this->member(5, null, 'kunde@example.org');

        $this->hook(5, ['email' => 'kunde@example.org']);

        self::assertSame('kunde@example.org', $this->username(5));
        self::assertSame([], $this->warnings);
    }

    public function testLeererBenutzernameZaehltAlsFehlend(): void
    {
        $this->member(5, '', 'kunde@example.org');

        $this->hook(5, ['username' => '', 'email' => 'kunde@example.org']);

        self::assertSame('kunde@example.org', $this->username(5));
    }

    public function testGewaehlterBenutzernameBleibt(): void
    {
        $this->member(5, 'kunde', 'kunde@example.org');

        $this->hook(5, ['username' => 'kunde', 'email' => 'kunde@example.org']);

        self::assertSame('kunde', $this->username(5));
    }

    public function testAdresseIstBenutzernameEinesAnderenKontosBleibtLeerMitWarnung(): void
    {
        $this->member(4, 'Kunde@Example.org', 'alt@example.net');
        $this->member(5, null, 'kunde@example.org');

        $this->hook(5, ['email' => 'kunde@example.org']);

        self::assertNull($this->username(5));
        self::assertCount(1, $this->warnings);
        self::assertStringEndsWith('member 5: its e-mail address is the username of another account.', $this->warnings[0]);
    }

    /**
     * The unique index can see a collision the look-up does not, e.g. a
     * registration that claimed the address in between, or a collation that
     * compares differently from LOWER(). Here an index on TRIM(username)
     * plays that part: the look-up misses the trailing space, the index does not.
     */
    public function testKollisionAmEindeutigenIndexBleibtLeerMitWarnung(): void
    {
        $this->connection->executeStatement('CREATE UNIQUE INDEX username_trimmed ON tl_member (TRIM(username))');
        $this->member(4, 'kunde@example.org ', 'alt@example.net');
        $this->member(5, null, 'kunde@example.org');

        $this->hook(5, ['email' => 'kunde@example.org']);

        self::assertNull($this->username(5));
        self::assertCount(1, $this->warnings);
        self::assertStringEndsWith('member 5: its e-mail address is the username of another account.', $this->warnings[0]);
    }

    public function testZuLangeAdresseBleibtLeerMitWarnung(): void
    {
        $email = str_repeat('a', 53).'@example.org'; // 65 characters
        $this->member(5, null, $email);

        $this->hook(5, ['email' => $email]);

        self::assertNull($this->username(5));
        self::assertCount(1, $this->warnings);
        self::assertStringEndsWith('member 5: its e-mail address is longer than a username may be (64 characters).', $this->warnings[0]);
    }

    public function testAdresseMitGenau64ZeichenPasst(): void
    {
        $email = str_repeat('a', 52).'@example.org'; // 64 characters
        $this->member(5, null, $email);

        $this->hook(5, ['email' => $email]);

        self::assertSame($email, $this->username(5));
    }

    public function testOhneAdresseNichts(): void
    {
        $this->member(5, null, '');

        $this->hook(5, []);

        self::assertNull($this->username(5));
        self::assertSame([], $this->warnings);
    }

    public function testLiestDieAdresseAusDerDatenbankNichtAusDemFormular(): void
    {
        // The stored row is what Contao saved; the hook data is the same, but
        // the row is the one the login will look at.
        $this->member(5, null, 'gespeichert@example.org');

        $this->hook(5, ['email' => 'formular@example.org']);

        self::assertSame('gespeichert@example.org', $this->username(5));
    }

    public function testUnbekanntesMitgliedNichts(): void
    {
        $this->hook(99, ['email' => 'kunde@example.org']);

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_member'));
        self::assertSame([], $this->warnings);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function hook(int $id, array $data): void
    {
        $logger = new class(function (string $line): void { $this->warnings[] = $line; }) extends AbstractLogger {
            public function __construct(private readonly \Closure $record)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                ($this->record)((string) $message);
            }
        };

        (new RegistrationUsername($this->connection, $logger))($id, $data, $this->createStub(Module::class));
    }

    private function member(int $id, string|null $username, string $email): void
    {
        $this->connection->insert('tl_member', ['id' => $id, 'username' => $username, 'email' => $email, 'disable' => 1]);
    }

    private function username(int $id): string|null
    {
        $value = $this->connection->fetchOne('SELECT username FROM tl_member WHERE id = ?', [$id]);

        return false === $value ? null : $value;
    }
}
