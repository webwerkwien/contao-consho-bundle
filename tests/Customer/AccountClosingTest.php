<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Customer;

use Contao\CoreBundle\Exception\RedirectResponseException;
use Contao\CoreBundle\Filesystem\VirtualFilesystemInterface;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Webwerkwien\ContaoConshoBundle\Customer\AccountClosing;
use Webwerkwien\ContaoConshoBundle\Customer\CustomerDirectory;
use Webwerkwien\ContaoConshoBundle\Privacy\CustomerErasure;
use Webwerkwien\ContaoConshoBundle\Privacy\OrderAnonymizer;
use Webwerkwien\ContaoConshoBundle\Privacy\RetentionPolicy;
use Webwerkwien\ContaoConshoBundle\Tests\Privacy\PrivacySchema;
use Webwerkwien\ContaoConshoBundle\Tests\Change\TrackedWritesFactory;

/**
 * Closing an account runs Consho's erasure request first — the same as
 * "Löschen" in the customer list — and is refused while a subscription runs.
 */
final class AccountClosingTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = PrivacySchema::create();
        $this->connection->insert('tl_consho_shop', ['id' => 1, 'title' => 'Wien', 'retentionYears' => 7, 'autoAnonymize' => 0]);
        $this->connection->insert('tl_member', ['id' => 5, 'firstname' => 'Erika', 'lastname' => 'Muster', 'email' => 'erika@example.org', 'consho_shippingStreet' => 'Hauptstraße 1']);
        $this->connection->insert('tl_consho_order', ['id' => 1, 'shop' => 1, 'member' => 5, 'orderNumber' => 'WEB-1', 'email' => 'erika@example.org', 'firstname' => 'Erika', 'lastname' => 'Muster', 'createdAt' => strtotime('2015-03-01')]);
        $this->connection->insert('tl_consho_order', ['id' => 2, 'shop' => 1, 'member' => 5, 'orderNumber' => 'WEB-2', 'email' => 'erika@example.org', 'firstname' => 'Erika', 'lastname' => 'Muster', 'createdAt' => strtotime('2024-03-01')]);
    }

    public function testSchliessenLaeuftWieDerLoeschantrag(): void
    {
        $this->closing()->close(5, strtotime('2026-12-10'));

        self::assertNotNull($this->connection->fetchOne('SELECT anonymizedAt FROM tl_consho_order WHERE id = 1'), 'nach der Frist: anonymisiert');
        self::assertNotNull($this->connection->fetchOne('SELECT erasureRequestedAt FROM tl_consho_order WHERE id = 2'), 'in der Frist: vorgemerkt');
        self::assertSame('', $this->connection->fetchOne('SELECT consho_shippingStreet FROM tl_member WHERE id = 5'), 'die Consho-Felder des Kontos');
    }

    public function testMitLaufendemAboWirdNichtsGeschlossen(): void
    {
        $this->connection->insert('tl_consho_subscription', ['id' => 3, 'subscriptionNumber' => 'WEB-2-1', 'member' => 5, 'firstOrder' => 2, 'state' => 'active']);

        try {
            $this->closing()->close(5, strtotime('2026-12-10'));
            self::fail('Das Schließen muss abgewiesen werden.');
        } catch (RedirectResponseException $e) {
            self::assertStringContainsString('consho_my_subscriptions=closeRefused', (string) $e->getResponse()->headers->get('Location'));
            // Straight to the notice, wherever the element sits on the page.
            self::assertStringEndsWith('#consho-subscriptions-notice', (string) $e->getResponse()->headers->get('Location'));
        }

        self::assertNull($this->connection->fetchOne('SELECT anonymizedAt FROM tl_consho_order WHERE id = 1'), 'nichts gelöscht');
        self::assertNull($this->connection->fetchOne('SELECT erasureRequestedAt FROM tl_consho_order WHERE id = 2'));
    }

    public function testEinBeendetesAboHaeltNichtAuf(): void
    {
        $this->connection->insert('tl_consho_subscription', ['id' => 3, 'subscriptionNumber' => 'WEB-2-1', 'member' => 5, 'firstOrder' => 2, 'state' => 'ended']);

        $this->closing()->close(5, strtotime('2026-12-10'));

        self::assertNotNull($this->connection->fetchOne('SELECT erasureRequestedAt FROM tl_consho_order WHERE id = 2'));
    }

    public function testEinKontoOhneBestellungTutNichts(): void
    {
        $this->connection->insert('tl_member', ['id' => 6, 'firstname' => 'Neu', 'email' => 'neu@example.org']);

        $this->closing()->close(6, strtotime('2026-12-10'));

        self::assertNull($this->connection->fetchOne('SELECT erasureRequestedAt FROM tl_consho_order WHERE id = 2'), 'die Bestellungen anderer bleiben');
    }

    private function closing(): AccountClosing
    {
        $erasure = new CustomerErasure(
            $this->connection,
            TrackedWritesFactory::create($this->connection),
            new CustomerDirectory($this->connection),
            new RetentionPolicy($this->connection),
            new OrderAnonymizer($this->connection, TrackedWritesFactory::create($this->connection), $this->createStub(VirtualFilesystemInterface::class)),
        );

        return new AccountClosing($this->connection, new CustomerDirectory($this->connection), $erasure, new RequestStack());
    }
}
