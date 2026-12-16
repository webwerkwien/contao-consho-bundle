<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\EventListener\DataContainer;

use Contao\CoreBundle\DataContainer\DataContainerOperation;
use Contao\CoreBundle\DependencyInjection\Attribute\AsCallback;
use Symfony\Bundle\SecurityBundle\Security;
use Webwerkwien\ContaoConshoBundle\Payment\Refund\PaymentActions;
use Webwerkwien\ContaoConshoBundle\Payment\Refund\RefundPayout;
use Webwerkwien\ContaoConshoBundle\Security\AfterSalesPermission;

/**
 * The refund operations at a payment (block Zahlung Mollie, 4.4), each only
 * where it applies — decided by PaymentActions, which the page "Geldflüsse"
 * asks as well. Where one applies but the user lacks the permission
 * "After-sales" (block Rechte, RM3), it is disabled like Contao's own — except
 * "Erneut auszahlen" and "Von Hand erledigt": Contao has no disabled variant
 * of their icons (sync, ok), so they are hidden instead.
 */
class PaymentRefundButtonListener
{
    private readonly PaymentActions $actions;

    private readonly AfterSalesPermission $permission;

    public function __construct(RefundPayout $payout, Security $security, \Closure|null $clock = null)
    {
        $this->actions = new PaymentActions($payout, $clock);
        $this->permission = new AfterSalesPermission($security);
    }

    #[AsCallback(table: 'tl_consho_payment', target: 'list.operations.refundPayment.button')]
    public function refund(DataContainerOperation $operation): void
    {
        $this->offer($operation, $this->actions->canRefund($operation->getRecord()));
    }

    #[AsCallback(table: 'tl_consho_payment', target: 'list.operations.correctPayment.button')]
    public function correct(DataContainerOperation $operation): void
    {
        $this->offer($operation, $this->actions->canCorrect($operation->getRecord()));
    }

    #[AsCallback(table: 'tl_consho_payment', target: 'list.operations.refundRetry.button')]
    public function retry(DataContainerOperation $operation): void
    {
        $this->offer($operation, $this->actions->canRetry($operation->getRecord()), false);
    }

    #[AsCallback(table: 'tl_consho_payment', target: 'list.operations.refundManual.button')]
    public function manual(DataContainerOperation $operation): void
    {
        $this->offer($operation, $this->actions->canMarkManual($operation->getRecord()), false);
    }

    /**
     * @param bool $greyable whether Contao has a disabled variant of the icon
     */
    private function offer(DataContainerOperation $operation, bool $applies, bool $greyable = true): void
    {
        if (!$applies) {
            $operation->hide();
        } elseif (!$this->permission->isGranted()) {
            $greyable ? $operation->disable() : $operation->hide();
        }
    }
}
