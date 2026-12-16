<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\EventListener\DataContainer;

use Contao\CoreBundle\DataContainer\DataContainerOperation;
use Contao\DataContainer;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Webwerkwien\ContaoConshoBundle\EventListener\DataContainer\SubscriptionCancelButtonListener;
use Webwerkwien\ContaoConshoBundle\Security\AfterSalesPermission;

/**
 * Abo-9, P128: "Kündigen" only where there is something to cancel.
 */
final class SubscriptionCancelButtonListenerTest extends TestCase
{
    public function testLaufendesAboKuendbar(): void
    {
        $operation = $this->operation(['id' => 4, 'state' => 'active', 'endsAt' => null]);

        (new SubscriptionCancelButtonListener($this->afterSales()))($operation);

        self::assertSame('bundles/contaoconsho/icons/cancel.svg', $operation['icon']);
    }

    /**
     * Block Rechte, RM3: without the permission "After-sales" a running
     * subscription's "Kündigen" is greyed, without a link.
     */
    public function testOhneAfterSalesRechtAusgegraut(): void
    {
        $operation = $this->operation(['id' => 4, 'state' => 'active', 'endsAt' => null]);

        (new SubscriptionCancelButtonListener($this->afterSales(false)))($operation);

        self::assertSame('bundles/contaoconsho/icons/cancel--disabled.svg', $operation['icon']);
        self::assertNull($operation->getUrl());
    }

    public function testMitEndeOderBeendetAbgeschaltet(): void
    {
        $GLOBALS['TL_LANG']['tl_consho_subscription']['cancelNone'] = 'schon gekündigt';

        foreach ([['state' => 'cancelled', 'endsAt' => 1_900_000_000], ['state' => 'ended', 'endsAt' => 0]] as $record) {
            $operation = $this->operation(['id' => 4] + $record);

            (new SubscriptionCancelButtonListener($this->afterSales()))($operation);

            self::assertSame('bundles/contaoconsho/icons/cancel--disabled.svg', $operation['icon'], $record['state']);
            self::assertNull($operation->getUrl());
            self::assertSame('schon gekündigt', $operation['title'], 'das graue Symbol sagt warum');
            self::assertSame('tooltip', $operation['iconAttributes']['data-contao--tooltips-target'] ?? null);
        }

        unset($GLOBALS['TL_LANG']);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function operation(array $record): DataContainerOperation
    {
        return new DataContainerOperation('cancel', ['href' => 'key=cancelSubscription', 'icon' => 'bundles/contaoconsho/icons/cancel.svg', 'label' => 'Kündigen', 'title' => 'Kündigen'], $record, $this->createStub(DataContainer::class));
    }

    /**
     * Security that grants the permission "After-sales" (block Rechte) as
     * asked, and everything else.
     */
    private function afterSales(bool $granted = true): Security
    {
        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturnCallback(static fn (string $attribute): bool => AfterSalesPermission::ATTRIBUTE !== $attribute || $granted);

        return $security;
    }
}
