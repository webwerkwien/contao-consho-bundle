<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Customer;

use Contao\Versions;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Address\VatIdCheckResult;
use Webwerkwien\ContaoConshoBundle\Address\VatIdStatus;
use Webwerkwien\ContaoConshoBundle\Address\VatIdValidatorInterface;
use Webwerkwien\ContaoConshoBundle\Change\OutsideVersion;
use Webwerkwien\ContaoConshoBundle\Customer\ExternalMember;
use Webwerkwien\ContaoConshoBundle\Customer\ExternalMemberRefused;
use Webwerkwien\ContaoConshoBundle\Customer\MemberEmailUpdate;
use Webwerkwien\ContaoConshoBundle\Customer\MemberVatId;
use Webwerkwien\ContaoConshoBundle\Customer\MemberVatIdUpdate;
use Webwerkwien\ContaoConshoBundle\Customer\NetGroupAssigner;
use Webwerkwien\ContaoConshoBundle\Customer\RegistrationUsername;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

/** A customer account maintained by another system (block RA). */
final class ExternalMemberTest extends TestCase
{
    private Connection $connection;
    private int $versions = 0;

    /** @var list<array{string, string|null, bool}> VAT ID, requester, inside a transaction */
    private array $queries = [];

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        DcaSchema::createCore($this->connection, 'tl_member');
        DcaSchema::createCore($this->connection, 'tl_member_group');
        DcaSchema::create($this->connection, 'tl_consho_order');
        DcaSchema::create($this->connection, 'tl_consho_shop');
        $this->connection->insert('tl_consho_shop', ['id' => 1, 'vatId' => 'ATU00000001']);

        foreach ([5 => 1, 6 => 2, 7 => null] as $id => $shop) {
            $this->connection->insert('tl_member', ['id' => $id, 'tstamp' => 1, 'username' => 'k'.$id, 'email' => 'k'.$id.'@example.org', 'firstname' => 'Eva', 'lastname' => 'Huber &#40;sen.&#41;', 'street' => 'Alt 1', 'country' => 'at', 'password' => 'secret-hash']);

            if (null !== $shop) {
                $this->connection->insert('tl_consho_order', ['shop' => $shop, 'member' => $id, 'orderNumber' => 'WEB-'.$id]);
            }
        }
    }

    public function testNurKontenMitBestellungInDiesemShop(): void
    {
        $member = $this->members()->read([1], 5);
        self::assertNotNull($member);
        self::assertSame(['k5@example.org', 'Huber (sen.)', 'AT', ''], [$member['email'], $member['billing']['lastname'], $member['billing']['country'], $member['shipping']['street']]);
        self::assertStringNotContainsString('secret', (string) json_encode($member));

        foreach ([6, 7, 99] as $other) {
            self::assertNull($this->members()->read([1], $other));
            self::assertFalse($this->members()->change([1], $other, ['billing.street' => 'Neu'], 'x@example.org', 'ATU1', 'API: ERP', 200));
        }

        self::assertSame(3, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM tl_member WHERE street = 'Alt 1' AND tstamp = 1"));
        self::assertSame([], $this->queries);
    }

    public function testAdresseUndLand(): void
    {
        self::assertTrue($this->change(['billing.street' => ' Neu 1 ', 'billing.country' => 'de', 'shipping.city' => 'Graz', 'phone' => '+43 1']));

        $member = $this->members()->read([1], 5);
        self::assertSame(['Neu 1', 'DE', 'Graz', '+43 1'], [$member['billing']['street'] ?? '', $member['billing']['country'] ?? '', $member['shipping']['city'] ?? '', $member['phone'] ?? '']);
        self::assertSame([200, 1, 'DE'], [$this->value('tstamp'), $this->versions, $this->value('country')]);
        self::assertSame([], $this->queries, 'the VAT ID was not touched');
    }

    public function testNichtsGeaendertSchreibtNichts(): void
    {
        self::assertTrue($this->change(['billing.street' => 'Alt 1'], 'k5@example.org', ''));
        self::assertSame([1, 0, []], [$this->value('tstamp'), $this->versions, $this->queries]);
    }

    public function testDieUidWirdAusserhalbDerTransaktionGeprueft(): void
    {
        self::assertTrue($this->change([], null, 'atu 12345678'));

        self::assertSame([['ATU12345678', 'ATU00000001', false]], $this->queries);
        self::assertSame(['ATU12345678', 'valid'], [$this->value('consho_vatId'), $this->value('consho_vatIdStatus')]);
        self::assertSame(1, $this->versions);

        self::assertTrue($this->change([], null, ''));
        self::assertSame('', $this->value('consho_vatId'));
    }

    public function testEineWiederholungHoltDiePruefungDerUidNach(): void
    {
        // Stored, then interrupted: no check, no result.
        $this->connection->update('tl_member', ['consho_vatId' => 'ATU12345678'], ['id' => 5]);

        $this->change([], null, 'ATU12345678');
        self::assertSame('valid', $this->value('consho_vatIdStatus'));

        $this->change([], null, 'ATU12345678');
        self::assertCount(1, $this->queries, 'a check that holds is not repeated');
    }

    /** A customer of both shops: the check is asked with the VAT ID of the one ordered from last. */
    public function testMehrereShops(): void
    {
        $this->connection->insert('tl_consho_shop', ['id' => 2, 'vatId' => 'DE000000002']);
        $this->connection->insert('tl_consho_order', ['shop' => 2, 'member' => 5, 'orderNumber' => 'WEB-55', 'createdAt' => 100]);
        $this->connection->insert('tl_consho_order', ['shop' => 1, 'member' => 5, 'orderNumber' => 'ALT-1', 'createdAt' => 50]);

        self::assertNotNull($this->members()->read([1, 2], 6));
        $this->members()->change([1, 2], 5, [], null, 'ATU12345678', 'API: ERP', 200);
        $this->members()->change([1], 5, [], null, 'ATU12345679', 'API: ERP', 200);
        self::assertSame(['DE000000002', 'ATU00000001'], array_column($this->queries, 1));
    }

    /**
     * @return iterable<string, array{array<string, string>, string|null, string|null, string}>
     */
    public static function abgelehnt(): iterable
    {
        yield 'Name fehlt' => [['billing.lastname' => ' '], null, null, 'billing.lastname: required'];
        yield 'Land unbekannt' => [['shipping.country' => 'XX'], null, null, 'shipping.country: invalidCountry'];
        yield 'zu lang' => [['billing.postal' => str_repeat('1', 33)], null, null, 'billing.postal: invalidText'];
        yield 'Insert-Tag' => [['shipping.city' => '{{date}}'], null, null, 'shipping.city: invalidText'];
        yield 'keine Adresse' => [[], 'neu', null, 'email: invalidEmail'];
        yield 'anderes Konto' => [[], 'K6@example.org', null, 'email: emailTaken'];
        yield 'UID' => [[], null, 'AT/1', 'vatId: invalidVatId'];
    }

    /**
     * @param array<string, string> $fields
     *
     * @dataProvider abgelehnt
     */
    public function testEineAblehnungSchreibtNichts(array $fields, string|null $email, string|null $vatId, string $reason): void
    {
        $before = $this->connection->fetchAllAssociative('SELECT * FROM tl_member');

        try {
            $this->change($fields + ['billing.street' => 'Neu 1'], $email ?? 'neu@example.org', $vatId ?? 'ATU12345678');
            self::fail('Not refused.');
        } catch (ExternalMemberRefused $refused) {
            self::assertSame($reason, $refused->getMessage());
        }

        self::assertSame($before, $this->connection->fetchAllAssociative('SELECT * FROM tl_member'));
        self::assertSame([[], 0], [$this->queries, $this->versions]);
    }

    /**
     * @param array<string, string> $fields
     */
    private function change(array $fields, string|null $email = null, string|null $vatId = null): bool
    {
        return $this->members()->change([1], 5, $fields, $email, $vatId, 'API: ERP', 200);
    }

    private function value(string $column): mixed
    {
        return $this->connection->fetchOne('SELECT '.$column.' FROM tl_member WHERE id = 5');
    }

    private function members(): ExternalMember
    {
        $validator = $this->createMock(VatIdValidatorInterface::class);
        $validator->method('check')->willReturnCallback(function (string $vatId, string|null $requester): VatIdCheckResult {
            $this->queries[] = [$vatId, $requester, $this->connection->isTransactionActive()];

            return new VatIdCheckResult(VatIdStatus::Valid, 200, null, 'WAPI1');
        });
        $version = $this->createMock(Versions::class);
        $version->method('create')->willReturnCallback(function (): void { ++$this->versions; });
        $versions = $this->createMock(OutsideVersion::class);
        $versions->method('before')->with('tl_member', 5, 'member', 'API: ERP')->willReturn($version);

        return new ExternalMember(
            $this->connection,
            new MemberEmailUpdate($this->connection, new RegistrationUsername($this->connection)),
            new MemberVatIdUpdate($this->connection, new MemberVatId($this->connection, $validator), new NetGroupAssigner($this->connection)),
            $versions,
        );
    }
}
