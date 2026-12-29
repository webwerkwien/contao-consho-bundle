<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Privacy;

use Contao\CoreBundle\Filesystem\VirtualFilesystemInterface;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Cron\RetentionCron;
use Webwerkwien\ContaoConshoBundle\Customer\CustomerDirectory;
use Webwerkwien\ContaoConshoBundle\Privacy\CustomerErasure;
use Webwerkwien\ContaoConshoBundle\Privacy\OrderAnonymizer;
use Webwerkwien\ContaoConshoBundle\Privacy\RetentionPolicy;
use Webwerkwien\ContaoConshoBundle\Tests\Change\TrackedWritesFactory;

/**
 * D-5, L3/L5/L7 — an erasure request: expired orders anonymised
 * immediately, running ones noted and anonymised at the end of the
 * period; whatever is not a record goes immediately.
 */
final class CustomerErasureTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = PrivacySchema::create();
        $this->connection->insert('tl_consho_shop', ['id' => 1, 'title' => 'Wien', 'retentionYears' => 7, 'autoAnonymize' => 0]);
        $this->connection->insert('tl_member', ['id' => 5, 'firstname' => 'Erika', 'lastname' => 'Muster', 'email' => 'erika@example.org',
            'consho_shippingStreet' => 'Hauptstraße 1', 'consho_vatId' => 'ATU1', 'consho_confirmedEmail' => 'erika@example.org', 'consho_confirmedEmailAt' => 5]);

        $this->order(1, 5, 'erika@example.org', '2015-03-01');   // period ended 2022 → immediately
        $this->order(2, 0, 'Erika@Example.org', '2024-03-01');   // Guest, same address, period running
        $this->order(3, 0, 'fremd@example.org', '2015-03-01');   // someone else
        $this->connection->insert('tl_consho_complaint', ['id' => 30, 'pid' => 2, 'number' => 'WEB-2-R1', 'note' => 'Frau Muster rief an', 'rejectReason' => 'Frau Muster, leider nein']);
        $this->connection->insert('tl_consho_complaint', ['id' => 31, 'pid' => 3, 'number' => 'WEB-3-R1', 'note' => 'fremd', 'rejectReason' => 'fremd']);
        $this->connection->insert('tl_consho_complaint_item', ['pid' => 30, 'defect' => 'Erika sagt: kaputt']);
        $this->connection->insert('tl_consho_complaint_item', ['pid' => 31, 'defect' => 'fremd']);

        $this->connection->insert('tl_consho_cart', ['id' => 10, 'member' => 5, 'checkoutData' => '{}']);
        $this->connection->insert('tl_consho_cart', ['id' => 11, 'member' => 0, 'checkoutData' => json_encode(['billing' => ['email' => 'erika@example.org']])]);
        $this->connection->insert('tl_consho_cart', ['id' => 12, 'member' => 0, 'checkoutData' => json_encode(['billing' => ['email' => 'nicht-erika@example.org.at']])]);
        $this->connection->insert('tl_consho_cart_item', ['pid' => 10]);

        $this->connection->insert('tl_opt_in', ['id' => 20, 'token' => 'cogo-x', 'email' => 'erika@example.org']);
        $this->connection->insert('tl_opt_in_related', ['pid' => 20, 'relTable' => 'tl_member', 'relId' => 5]);
        $this->connection->insert('tl_opt_in', ['id' => 21, 'token' => 'reg-y', 'email' => 'fremd@example.org']);

        $this->connection->insert('tl_version', ['fromTable' => 'tl_member', 'pid' => 5, 'data' => 'erika']);
        $this->connection->insert('tl_version', ['fromTable' => 'tl_member', 'pid' => 6, 'data' => 'fremd']);
    }

    public function testDerAntrag(): void
    {
        // Block G (G12): her wish goes, someone else's stays.
        $this->connection->insert('tl_consho_stock_notice', ['article' => 40, 'member' => 5]);
        $this->connection->insert('tl_consho_stock_notice', ['article' => 40, 'member' => 6]);

        $result = $this->erasure()->erase(1, 'm:5', strtotime('2026-09-28'));

        self::assertIsArray($result);
        self::assertSame(['WEB-1'], $result['anonymized']);
        self::assertSame([['number' => 'WEB-2', 'end' => mktime(23, 59, 59, 12, 31, 2031)]], $result['pending']);

        self::assertNotNull($this->connection->fetchOne('SELECT anonymizedAt FROM tl_consho_order WHERE id = 1'));
        self::assertSame('', $this->connection->fetchOne('SELECT email FROM tl_consho_order WHERE id = 1'));

        // Within the period: unchanged, but noted.
        self::assertSame(['Erika@Example.org', null], $this->connection->fetchNumeric('SELECT email, anonymizedAt FROM tl_consho_order WHERE id = 2') ?: []);
        self::assertSame(strtotime('2026-09-28'), (int) $this->connection->fetchOne('SELECT erasureRequestedAt FROM tl_consho_order WHERE id = 2'));

        // No record: immediately.
        self::assertSame([null, null], $this->connection->fetchNumeric('SELECT note, rejectReason FROM tl_consho_complaint WHERE pid = 2'));
        self::assertNull($this->connection->fetchOne('SELECT defect FROM tl_consho_complaint_item WHERE pid = 30'));
        self::assertSame([12], array_map('intval', $this->connection->fetchFirstColumn('SELECT id FROM tl_consho_cart ORDER BY id')), 'Konto- und Gastkorb weg, der fremde bleibt');
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_cart_item'));
        self::assertSame([21], array_map('intval', $this->connection->fetchFirstColumn('SELECT id FROM tl_opt_in')));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM tl_opt_in_related'));
        self::assertSame([6], array_map('intval', $this->connection->fetchFirstColumn('SELECT member FROM tl_consho_stock_notice')));

        $member = $this->connection->fetchAssociative('SELECT * FROM tl_member WHERE id = 5');
        self::assertIsArray($member);
        foreach (CustomerErasure::MEMBER_FIELDS as $field) {
            self::assertSame('', $member[$field], $field);
        }
        self::assertNull($member['consho_confirmedEmailAt']);
        self::assertSame('erika@example.org', $member['email'], 'das Konto selbst löscht der Betreiber in Contao');
        self::assertSame(['tl_member:6'], array_map(static fn (array $r): string => $r['fromTable'].':'.$r['pid'], $this->connection->fetchAllAssociative('SELECT fromTable, pid FROM tl_version')), 'ihre Kontoversionen sind weg, fremde bleiben');

        // Someone else's stays.
        self::assertSame('fremd@example.org', $this->connection->fetchOne('SELECT email FROM tl_consho_order WHERE id = 3'));
        self::assertSame(['fremd', 'fremd', 'fremd'], [
            $this->connection->fetchOne('SELECT note FROM tl_consho_complaint WHERE pid = 3'),
            $this->connection->fetchOne('SELECT rejectReason FROM tl_consho_complaint WHERE pid = 3'),
            $this->connection->fetchOne('SELECT defect FROM tl_consho_complaint_item WHERE pid = 31'),
        ]);
    }

    /**
     * Abo-DSGVO, P87: a running subscription does not hold up the request, it
     * is named; an ended one goes with its last order (P85).
     */
    public function testLaufendeAbosWerdenGenannt(): void
    {
        $this->connection->insert('tl_consho_subscription', ['id' => 40, 'subscriptionNumber' => 'WEB-1-1', 'member' => 5, 'firstOrder' => 1, 'state' => 'ended']);
        $this->connection->insert('tl_consho_subscription', ['id' => 41, 'subscriptionNumber' => 'WEB-2-1', 'member' => 5, 'firstOrder' => 2, 'state' => 'cancelled']);
        $this->connection->insert('tl_consho_subscription', ['id' => 42, 'subscriptionNumber' => 'WEB-3-1', 'member' => 6, 'firstOrder' => 3, 'state' => 'active']);

        $result = $this->erasure()->erase(1, 'm:5', strtotime('2026-09-28'));

        self::assertIsArray($result);
        self::assertSame(['WEB-1'], $result['anonymized'], 'der Antrag läuft trotzdem');
        self::assertSame(['WEB-2-1'], $result['running'], 'gekündigt ist nicht beendet; das fremde nicht');
        self::assertSame([0, 5, 6], array_map('intval', $this->connection->fetchFirstColumn('SELECT member FROM tl_consho_subscription ORDER BY id')));
    }

    /** The cron catches up on the note, even without automation in the shop. */
    public function testDerCronHoltDenVermerkAmFristendeEin(): void
    {
        $this->erasure()->erase(1, 'm:5', strtotime('2026-09-28'));

        $this->cron(strtotime('2031-12-31 12:00'))();
        self::assertNull($this->connection->fetchOne('SELECT anonymizedAt FROM tl_consho_order WHERE id = 2'), 'am letzten Tag der Frist noch nicht');

        $this->cron(strtotime('2032-01-01 00:00'))();
        self::assertNotNull($this->connection->fetchOne('SELECT anonymizedAt FROM tl_consho_order WHERE id = 2'));
        self::assertNull($this->connection->fetchOne('SELECT anonymizedAt FROM tl_consho_order WHERE id = 3'), 'ohne Antrag und ohne Automatik bleibt die fremde');
    }

    /**
     * Abo-DSGVO: The subscription of guest order 2 is still running when the
     * cron anonymises the order at the end of the period. If it ends after
     * that, no order asks any more — the daily cron catches up on it, as the
     * message on the erasure request promises.
     */
    public function testEinAboDasNachSeinerLetztenBestellungEndetHoltDerCronEin(): void
    {
        $this->connection->insert('tl_consho_subscription', ['id' => 41, 'subscriptionNumber' => 'WEB-2-1', 'member' => 5, 'firstOrder' => 2, 'state' => 'cancelled']);
        $this->connection->insert('tl_consho_cancellation', ['pid' => 41, 'number' => 'WEB-2-1-K1', 'name' => 'Erika Muster', 'email' => 'erika@example.org']);
        $this->connection->insert('tl_consho_subscription', ['id' => 42, 'subscriptionNumber' => 'WEB-3-1', 'member' => 6, 'firstOrder' => 3, 'state' => 'ended']);
        $this->erasure()->erase(1, 'm:5', strtotime('2026-09-28'));

        $this->cron(strtotime('2032-01-01 00:00'))();
        self::assertNotNull($this->connection->fetchOne('SELECT anonymizedAt FROM tl_consho_order WHERE id = 2'));
        self::assertSame(5, (int) $this->connection->fetchOne('SELECT member FROM tl_consho_subscription WHERE id = 41'), 'noch gekündigt, nicht beendet');

        $this->connection->update('tl_consho_subscription', ['state' => 'ended'], ['id' => 41]);
        $this->cron(strtotime('2032-01-02 00:00'))();

        self::assertSame([0, 6], array_map('intval', $this->connection->fetchFirstColumn('SELECT member FROM tl_consho_subscription ORDER BY id')), 'das fremde Abo hat eine Bestellung in der Frist');
        self::assertSame(['', ''], $this->connection->fetchNumeric('SELECT name, email FROM tl_consho_cancellation WHERE pid = 41') ?: []);
    }

    /** WA, A6: without an order no record — the cron clears them even without automation. */
    public function testDerCronLeertNichtZugeordneteWiderrufe(): void
    {
        $this->connection->insert('tl_consho_withdrawal', ['pid' => 0, 'shop' => 1, 'number' => 'W-00001', 'receivedAt' => strtotime('2023-03-01'), 'name' => 'Erika Muster', 'email' => 'erika@example.org']);

        $this->cron(strtotime('2027-01-01 00:00'))();

        self::assertSame(['', ''], $this->connection->fetchNumeric("SELECT name, email FROM tl_consho_withdrawal WHERE number = 'W-00001'") ?: []);
    }

    public function testMitAutomatikAuchOhneAntrag(): void
    {
        $this->connection->update('tl_consho_shop', ['autoAnonymize' => 1], ['id' => 1]);

        $this->cron(strtotime('2026-09-28'))();

        self::assertNotNull($this->connection->fetchOne('SELECT anonymizedAt FROM tl_consho_order WHERE id = 1'));
        self::assertNotNull($this->connection->fetchOne('SELECT anonymizedAt FROM tl_consho_order WHERE id = 3'));
        self::assertNull($this->connection->fetchOne('SELECT anonymizedAt FROM tl_consho_order WHERE id = 2'));
    }

    public function testOhneFristNurVermerkt(): void
    {
        $this->connection->update('tl_consho_shop', ['retentionYears' => 0], ['id' => 1]);

        $result = $this->erasure()->erase(1, 'g:fremd@example.org', strtotime('2026-09-28'));

        self::assertSame(['anonymized' => [], 'pending' => [['number' => 'WEB-3', 'end' => null]], 'running' => []], $result);
        self::assertNull($this->connection->fetchOne('SELECT anonymizedAt FROM tl_consho_order WHERE id = 3'));
    }

    /**
     * D-5: An error in the last step left the first ones written.
     * Now: all or nothing — and no file deleted.
     */
    public function testEinFehlerLaesstNichtsHalbErledigtZurueck(): void
    {
        $this->connection->insert('tl_consho_document', ['pid' => 1, 'documentNumber' => 'RE-1', 'archiveState' => 'stored', 'archivedPath' => 'rechnungen/RE-1.pdf']);
        $this->connection->executeStatement('DROP TABLE tl_opt_in_related');

        $deleted = [];
        $files = $this->createMock(VirtualFilesystemInterface::class);
        $files->method('fileExists')->willReturn(true);
        $files->method('delete')->willReturnCallback(static function (string $path) use (&$deleted): void {
            $deleted[] = $path;
        });

        try {
            (new CustomerErasure($this->connection, TrackedWritesFactory::create($this->connection), new CustomerDirectory($this->connection), new RetentionPolicy($this->connection), new OrderAnonymizer($this->connection, TrackedWritesFactory::create($this->connection), $files)))
                ->erase(1, 'm:5', strtotime('2026-09-28'));
            self::fail('Der Fehler muss durchschlagen.');
        } catch (\Throwable) {
        }

        self::assertNull($this->connection->fetchOne('SELECT anonymizedAt FROM tl_consho_order WHERE id = 1'));
        self::assertNull($this->connection->fetchOne('SELECT erasureRequestedAt FROM tl_consho_order WHERE id = 2'));
        self::assertSame('rechnungen/RE-1.pdf', $this->connection->fetchOne('SELECT archivedPath FROM tl_consho_document WHERE pid = 1'));
        self::assertSame([], TrackedWritesFactory::entries($this->connection));
        self::assertSame([], $deleted, 'keine Datei weg, deren Zeile zurückgerollt wurde');
    }

    public function testDieVersionenDerReklamationBehaltenDieTexteNicht(): void
    {
        $item = (int) $this->connection->fetchOne('SELECT id FROM tl_consho_complaint_item WHERE pid = 30');
        $foreign = (int) $this->connection->fetchOne('SELECT id FROM tl_consho_complaint_item WHERE pid = 31');

        // More than one complaint, more than one line.
        $this->connection->insert('tl_consho_complaint', ['id' => 32, 'pid' => 2, 'number' => 'WEB-2-R2', 'note' => 'Erika']);
        $this->connection->insert('tl_consho_complaint_item', ['id' => 90, 'pid' => 32, 'defect' => 'Erika']);
        $this->connection->insert('tl_consho_complaint_item', ['id' => 91, 'pid' => 32, 'defect' => 'Erika']);

        foreach ([['tl_consho_complaint', 30], ['tl_consho_complaint', 32], ['tl_consho_complaint', 31], ['tl_consho_complaint_item', 90], ['tl_consho_complaint_item', 91], ['tl_consho_complaint_item', $item], ['tl_consho_complaint_item', $foreign], ['tl_consho_order', 2]] as [$table, $id]) {
            $this->connection->insert('tl_version', ['fromTable' => $table, 'pid' => $id, 'data' => 'Erika']);
        }

        $this->erasure()->erase(1, 'm:5', strtotime('2026-09-28'));

        self::assertSame(
            ['tl_consho_complaint:31', 'tl_consho_complaint_item:'.$foreign, 'tl_consho_order:2'],
            $this->connection->fetchFirstColumn("SELECT fromTable || ':' || pid FROM tl_version WHERE fromTable <> 'tl_member' ORDER BY fromTable, pid"),
            'the order within its period keeps its versions',
        );
    }

    /** Order 1 anonymised, order 2 noted and its complaint emptied; nobody else's. */
    public function testDerAntragAendertDieBestellungen(): void
    {
        $this->erasure()->erase(1, 'm:5', strtotime('2026-09-28'));
        $entries = TrackedWritesFactory::entries($this->connection);
        self::assertSame(['order 2 change' => 3, 'order 1 change' => 1], array_count_values($entries));

        // Without the confirmed address of the account the rest is a guest's.
        self::assertSame(['WEB-2'], array_column($this->erasure()->erase(1, 'g:erika@example.org', strtotime('2026-09-29'))['pending'] ?? [], 'number'));
        self::assertSame(strtotime('2026-09-28'), (int) $this->connection->fetchOne('SELECT erasureRequestedAt FROM tl_consho_order WHERE id = 2'), 'the first request counts');
    }

    /** `_` and `%` in the address are not wildcards in the LIKE. */
    public function testPlatzhalterInDerAdresseTreffenNichtsFremdes(): void
    {
        $this->order(4, 0, 'a_b@example.org', '2024-01-01');
        $this->connection->insert('tl_consho_cart', ['id' => 13, 'member' => 0, 'checkoutData' => json_encode(['billing' => ['email' => 'axb@example.org']])]);
        $this->connection->insert('tl_consho_cart', ['id' => 14, 'member' => 0, 'checkoutData' => json_encode(['billing' => ['email' => 'a_b@example.org']])]);

        $this->erasure()->erase(1, 'g:a_b@example.org', strtotime('2026-09-28'));

        self::assertSame([10, 11, 12, 13], array_map('intval', $this->connection->fetchFirstColumn('SELECT id FROM tl_consho_cart ORDER BY id')));
    }

    public function testUnbekannterKunde(): void
    {
        self::assertNull($this->erasure()->erase(1, 'm:77', strtotime('2026-09-28')));
    }

    private function order(int $id, int $member, string $email, string $date): void
    {
        $this->connection->insert('tl_consho_order', ['id' => $id, 'shop' => 1, 'member' => $member, 'orderNumber' => 'WEB-'.$id, 'email' => $email, 'firstname' => 'Erika', 'lastname' => 'Muster', 'createdAt' => strtotime($date)]);
    }

    private function anonymizer(): OrderAnonymizer
    {
        return new OrderAnonymizer($this->connection, TrackedWritesFactory::create($this->connection), $this->createStub(VirtualFilesystemInterface::class));
    }

    private function erasure(): CustomerErasure
    {
        return new CustomerErasure($this->connection, TrackedWritesFactory::create($this->connection), new CustomerDirectory($this->connection), new RetentionPolicy($this->connection), $this->anonymizer());
    }

    private function cron(int $now): RetentionCron
    {
        return new RetentionCron(new RetentionPolicy($this->connection), $this->anonymizer(), static fn (): int => $now);
    }
}
