<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\EventListener\DataContainer;

use Contao\CoreBundle\DataContainer\DataContainerOperation;
use Contao\CoreBundle\DependencyInjection\Attribute\AsCallback;
use Symfony\Bundle\SecurityBundle\Security;
use Webwerkwien\ContaoConshoBundle\Security\AfterSalesPermission;

/**
 * The operations in the lists that open after-sales work (block Rechte, RM3):
 * without the permission "After-sales" they are disabled like Contao's own —
 * the page behind them answers 403 anyway. Operations with a listener of their
 * own (cancel, resend the decision, record a withdrawal, the complaints of an
 * order) ask the permission there.
 */
final class AfterSalesButtonListener
{
    private readonly AfterSalesPermission $permission;

    public function __construct(Security $security)
    {
        $this->permission = new AfterSalesPermission($security);
    }

    #[AsCallback(table: 'tl_consho_withdrawal', target: 'list.operations.process.button')]
    #[AsCallback(table: 'tl_consho_complaint', target: 'list.operations.process.button')]
    #[AsCallback(table: 'tl_consho_subscription', target: 'list.operations.pause.button')]
    #[AsCallback(table: 'tl_consho_voucher', target: 'list.operations.correctVoucher.button')]
    public function __invoke(DataContainerOperation $operation): void
    {
        if (!$this->permission->isGranted()) {
            $operation->disable();
        }
    }
}
