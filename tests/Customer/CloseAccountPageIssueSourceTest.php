<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Customer;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Config\ConfigurationFinding;
use Webwerkwien\ContaoConshoBundle\Config\ConfigurationIssue;
use Webwerkwien\ContaoConshoBundle\Customer\CloseAccountPageIssueSource;
use Webwerkwien\ContaoConshoBundle\Customer\StartPointPage;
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

        $issues = $this->issues();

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

        self::assertSame('Shop DE, Shop EN', $this->issues()[0]->context['roots']);
    }

    public function testEineUnveroeffentlichteSeiteZaehltAlsFehlend(): void
    {
        $this->connection->insert('tl_module', ['id' => 7, 'type' => 'registration', 'consho_activateAtOnce' => 1]);
        $this->connection->update('tl_page', ['published' => 0], ['id' => 20]);

        self::assertSame('Shop DE, Shop EN', $this->issues()[0]->context['roots']);
    }

    /**
     * The page and its start point count; a page in between does not, as
     * Contao opens a page below an unpublished one. Protected is fine: the
     * page is for the signed-in customer.
     *
     * @param array<string, int|string> $page
     * @param array<string, int|string> $parent
     */
    #[DataProvider('wege')]
    public function testSeiteUndStartpunktZaehlen(array $page, array $parent, bool $missing): void
    {
        $this->connection->insert('tl_module', ['id' => 7, 'type' => 'registration', 'consho_activateAtOnce' => 1]);
        $this->connection->insert('tl_page', [...['id' => 19, 'pid' => 2, 'type' => 'regular', 'title' => 'My account', 'published' => 1], ...$parent]);
        $this->connection->update('tl_page', ['pid' => 19, ...$page], ['id' => 20]);

        self::assertSame($missing ? 'Shop DE, Shop EN' : 'Shop DE', $this->issues()[0]->context['roots']);
    }

    /**
     * @return iterable<string, array{array<string, int|string>, array<string, int|string>, bool}>
     */
    public static function wege(): iterable
    {
        yield 'beide offen' => [[], [], false];
        yield 'beide geschützt' => [['protected' => 1], ['protected' => 1], false];
        yield 'Seite darüber unveröffentlicht' => [[], ['published' => 0], false];
        yield 'Seite darüber abgelaufen' => [[], ['stop' => '1000'], false];
        yield 'Seite darüber noch nicht' => [[], ['start' => (string) (time() + 86400)], false];
        yield 'Seite selbst abgelaufen' => [['stop' => '1000'], [], true];
        yield 'im Zeitfenster' => [['start' => '1000', 'stop' => (string) (time() + 86400)], [], false];
        yield 'unter einem anderen Startpunkt' => [[], ['pid' => 1], false];
        yield 'unter einem unveröffentlichten Startpunkt' => [[], ['pid' => 3], true];
        yield 'unter keinem Startpunkt' => [[], ['pid' => 0], true];
    }

    /**
     * The pages guests open keep their own, stricter question.
     */
    public function testNurDieseSeiteDarfGeschuetztSein(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new StartPointPage($this->connection))->openToMembers(2, 'consho_loginPage');
    }

    public function testOhneSofortFreischaltenKeinBefund(): void
    {
        $this->connection->insert('tl_module', ['id' => 7, 'type' => 'registration', 'consho_activateAtOnce' => 0]);

        self::assertSame([], $this->issues());
    }

    /**
     * @return list<ConfigurationIssue>
     */
    private function issues(): array
    {
        return (new CloseAccountPageIssueSource($this->connection, new StartPointPage($this->connection)))->issues();
    }
}
