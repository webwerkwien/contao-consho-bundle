<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\EventListener\DataContainer;

use Contao\CoreBundle\DataContainer\DataContainerOperation;
use Contao\DataContainer;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\EventListener\DataContainer\OrderAftercareButtonListener;
use Webwerkwien\ContaoConshoBundle\Tests\Dca\DcaSchema;

/**
 * F13: the withdrawal icon was always green and clickable; it should be so
 * only when there is a withdrawal. What holds for the withdrawal icon holds
 * for the complaint as well.
 */
final class OrderAftercareButtonListenerTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        DcaSchema::create($this->connection, 'tl_consho_withdrawal');
        DcaSchema::create($this->connection, 'tl_consho_complaint');
        $this->connection->insert('tl_consho_withdrawal', ['pid' => 7]);
        $this->connection->insert('tl_consho_complaint', ['pid' => 8]);

        $GLOBALS['TL_LANG']['tl_consho_order']['complaintsNone'] = 'keine';
        $GLOBALS['TL_LANG']['tl_consho_order']['withdrawalsNone'] = 'kein Widerruf';
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TL_LANG']);
    }

    public function testWiderrufNurBeiEinemWiderrufAnwaehlbar(): void
    {
        $listener = new OrderAftercareButtonListener($this->connection);

        $with = $this->operation('withdrawals', 'undo.svg', 7);
        $listener->withdrawals($with);
        self::assertSame('undo.svg', $with['icon']);
        self::assertSame('table=tl_consho_withdrawal', $with['href']);

        $without = $this->operation('withdrawals', 'undo.svg', 8);
        $listener->withdrawals($without);
        self::assertSame('undo--disabled.svg', $without['icon']);
        self::assertFalse(isset($without['href']), 'gesperrt, nicht nur grau');

        // The ⋯ menu leaves a disabled operation out: the grey icon explains
        // itself, as Contao's tooltip from its alt — without a title, which
        // would add the browser's tooltip beside it.
        self::assertSame('kein Widerruf', $without['title']);
        self::assertSame('tooltip', $without['iconAttributes']['data-contao--tooltips-target'] ?? null);
        self::assertNull($without['iconAttributes']['title'] ?? null, 'ein Tooltip, nicht zwei');
        self::assertNull($with['iconAttributes']['data-contao--tooltips-target'] ?? null, 'der Link ist schon ein Ziel');
    }

    /**
     * The button uses the bundle's own icon: disable() asks for a twin with
     * "--disabled", which Contao only ships for its own icons.
     */
    public function testDasEigeneWiderrufsIconHatSeinenGesperrtenZwilling(): void
    {
        require __DIR__.'/../../../contao/dca/tl_consho_order.php';

        $icon = (string) $GLOBALS['TL_DCA']['tl_consho_order']['list']['operations']['withdrawals']['icon'];
        unset($GLOBALS['TL_DCA']);

        self::assertStringStartsWith('bundles/contaoconsho/icons/', $icon);
        $twin = __DIR__.'/../../../public/icons/'.str_replace('.svg', '--disabled.svg', basename($icon));
        self::assertFileExists($twin);

        // Well-formed XML: a "--" inside a comment makes the browser drop the
        // image without a word.
        self::assertNotFalse(@simplexml_load_file($twin), 'not well-formed');
    }

    public function testDieEigenenIconsSindWohlgeformt(): void
    {
        foreach (glob(__DIR__.'/../../../public/icons/*.svg') ?: [] as $file) {
            self::assertNotFalse(@simplexml_load_file($file), basename($file));
        }
    }

    public function testReklamationOhneEintragGrauAberErfassbar(): void
    {
        $listener = new OrderAftercareButtonListener($this->connection);

        $with = $this->operation('complaints', 'bundles/contaoconsho/icons/complaints.svg', 8);
        $listener->complaints($with);
        self::assertSame('bundles/contaoconsho/icons/complaints.svg', $with['icon']);

        $without = $this->operation('complaints', 'bundles/contaoconsho/icons/complaints.svg', 7);
        $listener->complaints($without);
        self::assertSame(OrderAftercareButtonListener::COMPLAINT_ICON_NONE, $without['icon']);
        self::assertSame('table=tl_consho_complaint', $without['href'], 'die erste Reklamation muss sich anlegen lassen');
        self::assertSame('keine', $without['title']);
        self::assertStringContainsString('consho-operation--create', (string) $without['attributes'], 'grey, but green on hover');
        self::assertStringNotContainsString('consho-operation--create', (string) $with['attributes']);
        self::assertFileExists(__DIR__.'/../../../public/icons/complaints--none.svg');
        self::assertFileExists(__DIR__.'/../../../public/icons/complaints.svg');
    }

    public function testEineAbfrageJeTabelleNichtJeZeile(): void
    {
        $listener = new OrderAftercareButtonListener($this->connection);
        $listener->withdrawals($this->operation('withdrawals', 'undo.svg', 7));

        $this->connection->insert('tl_consho_withdrawal', ['pid' => 9]);
        $late = $this->operation('withdrawals', 'undo.svg', 9);
        $listener->withdrawals($late);

        self::assertSame('undo--disabled.svg', $late['icon'], 'der erste Aufruf hat die Liste gelesen');
    }

    private function operation(string $name, string $icon, int $orderId): DataContainerOperation
    {
        $table = 'withdrawals' === $name ? 'tl_consho_withdrawal' : 'tl_consho_complaint';

        return new DataContainerOperation($name, ['href' => 'table='.$table, 'icon' => $icon, 'label' => [$name, '%s']], ['id' => $orderId], $this->createStub(DataContainer::class));
    }
}
