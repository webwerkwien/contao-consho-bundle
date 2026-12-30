<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Customer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Customer\MemberEmailResult;
use Webwerkwien\ContaoConshoBundle\Customer\MemberEmailUpdate;
use Webwerkwien\ContaoConshoBundle\Customer\RegistrationUsername;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

/** A customer's address changed by another system (block RA). */
final class MemberEmailUpdateTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        DcaSchema::createCore($this->connection, 'tl_member');
        $this->connection->insert('tl_member', ['id' => 5, 'username' => 'Alt@example.org', 'email' => 'alt@example.org', 'consho_confirmedEmail' => 'alt@example.org']);
        $this->connection->insert('tl_member', ['id' => 4, 'username' => 'vierte', 'email' => 'vierte@example.org']);
        $this->connection->insert('tl_member', ['id' => 6, 'username' => 'login@example.org', 'email' => 'zweite@example.org']);
    }

    public function testDerBenutzernameZiehtMit(): void
    {
        self::assertSame(MemberEmailResult::Changed, $this->update(' neu@example.org '));
        self::assertSame(['neu@example.org', 'neu@example.org', 200], $this->member());
        // Names the address it was given for: the new one is not confirmed.
        self::assertSame('alt@example.org', $this->connection->fetchOne('SELECT consho_confirmedEmail FROM tl_member WHERE id = 5'));
    }

    public function testNurDieSchreibungGeaendertIstKeinFremdesKonto(): void
    {
        self::assertSame(MemberEmailResult::Changed, $this->update('ALT@example.org'));
        self::assertSame(['ALT@example.org', 'ALT@example.org', 200], $this->member());
    }

    public function testEinGewaehlterBenutzernameBleibt(): void
    {
        $this->connection->update('tl_member', ['username' => 'kunde'], ['id' => 5]);

        self::assertSame(MemberEmailResult::Changed, $this->update('neu@example.org'));
        self::assertSame(['kunde', 'neu@example.org', 200], $this->member());
    }

    public function testKannDieAdresseKeinBenutzernameSeinBleibtDerAlte(): void
    {
        self::assertSame(MemberEmailResult::UsernameKept, $this->update('login@example.org'), "another account's username");
        self::assertSame(['Alt@example.org', 'login@example.org', 200], $this->member());

        $this->connection->update('tl_member', ['username' => 'login2@example.org', 'email' => 'login2@example.org'], ['id' => 5]);
        $long = str_repeat('a', 60).'@example.org';
        self::assertSame(MemberEmailResult::UsernameKept, $this->update($long), 'too long');
        self::assertSame(['login2@example.org', $long, 200], $this->member());
    }

    /**
     * @return iterable<string, array{string, MemberEmailResult}>
     */
    public static function abgelehnt(): iterable
    {
        yield 'leer' => ['', MemberEmailResult::Invalid];
        yield 'keine Adresse' => ['neu', MemberEmailResult::Invalid];
        yield 'Insert-Tag' => ['{{date}}@example.org', MemberEmailResult::Invalid];
        yield 'anderes Konto, andere Schreibung' => ['Zweite@Example.org', MemberEmailResult::Taken];
        yield 'älteres Konto' => ['vierte@example.org', MemberEmailResult::Taken];
        yield 'dieselbe' => ['alt@example.org', MemberEmailResult::Unchanged];
    }

    /**
     * @dataProvider abgelehnt
     */
    public function testAbgelehntBleibtDasKontoWieEsWar(string $email, MemberEmailResult $expected): void
    {
        self::assertSame($expected, $this->update($email));
        self::assertSame(['Alt@example.org', 'alt@example.org', 0], $this->member());
    }

    public function testUnbekanntesKonto(): void
    {
        self::assertSame(MemberEmailResult::UnknownMember, $this->service()->update(99, 'neu@example.org', 200));
    }

    private function update(string $email): MemberEmailResult
    {
        return $this->service()->update(5, $email, 200);
    }

    private function service(): MemberEmailUpdate
    {
        return new MemberEmailUpdate($this->connection, new RegistrationUsername($this->connection));
    }

    /**
     * @return array{string, string, int}
     */
    private function member(): array
    {
        $row = $this->connection->fetchAssociative('SELECT username, email, tstamp FROM tl_member WHERE id = 5');
        self::assertIsArray($row);

        return [(string) $row['username'], (string) $row['email'], (int) $row['tstamp']];
    }
}
