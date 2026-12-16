<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\EventListener\DataContainer;

use Contao\CoreBundle\DataContainer\DataContainerOperation;
use Contao\DataContainer;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Webwerkwien\ContaoConshoBundle\EventListener\DataContainer\AfterSalesButtonListener;
use Webwerkwien\ContaoConshoBundle\Security\AfterSalesPermission;

/**
 * Block Rechte, RM3: the operations that open after-sales work are disabled
 * without the permission — greyed icon, no link — and untouched with it.
 */
final class AfterSalesButtonListenerTest extends TestCase
{
    public function testOhneRechtAusgegraut(): void
    {
        $operation = $this->operation('bundles/contaoconsho/icons/pause.svg');
        (new AfterSalesButtonListener($this->security(false)))($operation);

        self::assertFalse(isset($operation['href']));
        self::assertSame('bundles/contaoconsho/icons/pause--disabled.svg', $operation['icon']);
        self::assertFileExists(__DIR__.'/../../../public/icons/pause--disabled.svg');
    }

    public function testMitRechtUnveraendert(): void
    {
        $operation = $this->operation('edit.svg');
        (new AfterSalesButtonListener($this->security(true)))($operation);

        self::assertSame('key=op', $operation['href']);
        self::assertSame('edit.svg', $operation['icon']);
    }

    /**
     * Each operation the listener serves has a disabled icon: Contao's own
     * or one of ours — otherwise disable() would draw a broken image.
     */
    public function testJedeBedienteOperationHatEinAusgegrautesIcon(): void
    {
        $method = new \ReflectionMethod(AfterSalesButtonListener::class, '__invoke');
        $found = 0;

        foreach ($method->getAttributes() as $attribute) {
            ['table' => $table, 'target' => $target] = $attribute->getArguments();
            $name = explode('.', $target)[2];

            unset($GLOBALS['TL_DCA']);
            require __DIR__.'/../../../contao/dca/'.$table.'.php';
            $icon = str_replace('.svg', '--disabled.svg', (string) $GLOBALS['TL_DCA'][$table]['list']['operations'][$name]['icon']);
            $path = str_starts_with($icon, 'bundles/contaoconsho/')
                ? __DIR__.'/../../../public/'.substr($icon, \strlen('bundles/contaoconsho/'))
                : __DIR__.'/../../../vendor/contao/core-bundle/contao/themes/flexible/icons/'.$icon;

            self::assertFileExists($path, $table.'.'.$name);
            ++$found;
        }

        unset($GLOBALS['TL_DCA'], $GLOBALS['TL_LANG']);
        self::assertSame(4, $found);
    }

    private function operation(string $icon): DataContainerOperation
    {
        return new DataContainerOperation('op', ['href' => 'key=op', 'icon' => $icon, 'label' => ['op', '%s']], ['id' => 1], $this->createStub(DataContainer::class));
    }

    private function security(bool $afterSales): Security
    {
        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturnCallback(static fn (string $attribute): bool => AfterSalesPermission::ATTRIBUTE === $attribute && $afterSales);

        return $security;
    }
}
