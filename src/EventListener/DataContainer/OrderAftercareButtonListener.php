<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\EventListener\DataContainer;

use Contao\CoreBundle\DataContainer\DataContainerOperation;
use Contao\CoreBundle\DependencyInjection\Attribute\AsCallback;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\SecurityBundle\Security;
use Webwerkwien\ContaoConshoBundle\Security\AfterSalesPermission;

/**
 * The withdrawal and complaint buttons in the order list (D-3, F13).
 *
 * Each button stands out only where the order has a withdrawal or a
 * complaint — before, the withdrawal icon was always green and clickable.
 *
 *  - Withdrawals come only from the customer. Without one there is nothing
 *    to open: the button is disabled like Contao's own.
 *  - Complaints are recorded by the operator. A disabled button would lock
 *    out the first one, so without a complaint it turns grey but stays a
 *    link, says so in its title and turns green on hover.
 *
 * One query per table and request, not one per row: the orders that have
 * any are read once.
 */
class OrderAftercareButtonListener
{
    public const COMPLAINT_ICON_NONE = 'bundles/contaoconsho/icons/complaints--none.svg';

    /** @var array<string, array<int, true>> */
    private array $orders = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly Security $security,
    ) {
    }

    #[AsCallback(table: 'tl_consho_order', target: 'list.operations.withdrawals.button')]
    public function withdrawals(DataContainerOperation $operation): void
    {
        if (!$this->has('tl_consho_withdrawal', $operation)) {
            $operation->disable();

            DisabledOperationHint::set($operation, $GLOBALS['TL_LANG']['tl_consho_order']['withdrawalsNone'] ?? null);
        }
    }

    #[AsCallback(table: 'tl_consho_order', target: 'list.operations.complaints.button')]
    public function complaints(DataContainerOperation $operation): void
    {
        if ($this->has('tl_consho_complaint', $operation)) {
            return;
        }

        // Block Rechte, RM3: recording a complaint is after-sales work.
        // Without the permission the empty glass stays, without a link.
        if (!(new AfterSalesPermission($this->security))->isGranted()) {
            $operation->disable();
            $operation['icon'] = self::COMPLAINT_ICON_NONE;
            DisabledOperationHint::set($operation, $GLOBALS['TL_LANG']['tl_consho_order']['complaintsNoneLocked'] ?? null);

            return;
        }

        $operation['icon'] = self::COMPLAINT_ICON_NONE;
        // Turns green on hover: nothing is due, but one can be recorded.
        $operation['attributes']->addClass('consho-operation--create');
        $operation['title'] = (string) ($GLOBALS['TL_LANG']['tl_consho_order']['complaintsNone'] ?? $operation['title']);
    }

    private function has(string $table, DataContainerOperation $operation): bool
    {
        $this->orders[$table] ??= array_fill_keys(
            array_map('intval', $this->connection->fetchFirstColumn("SELECT DISTINCT pid FROM $table")),
            true,
        );

        return isset($this->orders[$table][(int) ($operation->getRecord()['id'] ?? 0)]);
    }
}
