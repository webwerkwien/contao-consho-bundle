<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Customer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Config\ConfigurationFinding;
use Webwerkwien\ContaoConshoBundle\Customer\CloseAccountPageIssueSource;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

/**
 * Accounts activated at once: a start point without a page to close the
 * account is named, one note per shop.
 */
final class CloseAccountPageIssueSourceTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        DcaSchema::createCore($this->connection, 'tl_page');
        DcaSchema::createCore($this->connection, 'tl_module');
        DcaSchema::create($this->connection, 'tl_consho_shop');

        $this->connection->insert('tl_consho_shop', ['id' => 1, 'title' => 'Webshop']);
        $this->connection->insert('tl_page', ['id' => 1, 'type' => 'root', 'title' => 'Shop DE', 'consho_shop' => 1, 'published' => 1]);
        $this->connection->insert('tl_page', ['id' => 2, 'type' => 'root', 'title' => 'Shop EN', 'consho_shop' => 1, 'published' => 1, 'consho_closeAccountPage' => 20]);
        $this->connection->insert('tl_page', ['id' => 3, 'type' => 'root', 'title' => 'Entwurf', 'consho_shop' => 1, 'published' => 0]);
        $this->connection->insert('tl_page', ['id' => 20, 'pid' => 2, 'type' => 'regular', 'title' => 'Close account', 'published' => 1]);
    }

    public function testMitSofortFreischaltenWerdenStartpunkteOhneSeiteGenannt(): void
    {
        $this->connection->insert('tl_module', ['id' => 7, 'type' => 'registration', 'consho_activateAtOnce' => 1]);

        $issues = (new CloseAccountPageIssueSource($this->connection))->issues();

        self::assertCount(1, $issues);
        self::assertSame(ConfigurationFinding::CloseAccountPageMissing, $issues[0]->finding);
        self::assertSame(['shop' => 'Webshop', 'roots' => 'Shop DE'], $issues[0]->context);
        self::assertSame(1, $issues[0]->shopId);
        self::assertFalse(ConfigurationFinding::CloseAccountPageMissing->isWarning(), 'ein Hinweis');
    }

    public function testEineGeloeschteSeiteZaehltAlsFehlend(): void
    {
        $this->connection->insert('tl_module', ['id' => 7, 'type' => 'registration', 'consho_activateAtOnce' => 1]);
        $this->connection->delete('tl_page', ['id' => 20]);

        self::assertSame('Shop DE, Shop EN', (new CloseAccountPageIssueSource($this->connection))->issues()[0]->context['roots']);
    }

    public function testEineUnveroeffentlichteSeiteZaehltAlsFehlend(): void
    {
        $this->connection->insert('tl_module', ['id' => 7, 'type' => 'registration', 'consho_activateAtOnce' => 1]);
        $this->connection->update('tl_page', ['published' => 0], ['id' => 20]);

        self::assertSame('Shop DE, Shop EN', (new CloseAccountPageIssueSource($this->connection))->issues()[0]->context['roots']);
    }

    public function testOhneSofortFreischaltenKeinBefund(): void
    {
        $this->connection->insert('tl_module', ['id' => 7, 'type' => 'registration', 'consho_activateAtOnce' => 0]);

        self::assertSame([], (new CloseAccountPageIssueSource($this->connection))->issues());
    }
}
