<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\EventListener\DataContainer;

use Contao\CoreBundle\DependencyInjection\Attribute\AsCallback;
use Contao\DataContainer;
use Webwerkwien\ContaoConshoBundle\Change\ChangeLog;
use Webwerkwien\ContaoConshoBundle\Change\ChangeOwner;
use Webwerkwien\ContaoConshoBundle\Change\ChangesUnderWay;

/**
 * Logs what Contao itself writes to an order: its mask and those of its lines,
 * payments, deliveries and complaints. The order and its lines can only be
 * saved there, the others can also be deleted and restored. Withdrawals and
 * documents have no mask that writes.
 *
 * Saving is logged before the other callbacks and after them (priority):
 * Contao has stored the row by then, without a transaction. Where one of them
 * throws — a cancelling status books goods and money back — the row stays
 * changed, and only the first entry says so.
 */
class OrderChangeListener
{
    public function __construct(
        private readonly ChangeOwner $owner,
        private readonly ChangeLog $log,
        private readonly ChangesUnderWay $underWay,
    ) {
    }

    #[AsCallback(table: 'tl_consho_order', target: 'config.onsubmit', priority: 32)]
    #[AsCallback(table: 'tl_consho_order', target: 'config.onsubmit', priority: -32)]
    #[AsCallback(table: 'tl_consho_order_item', target: 'config.onsubmit', priority: 32)]
    #[AsCallback(table: 'tl_consho_order_item', target: 'config.onsubmit', priority: -32)]
    #[AsCallback(table: 'tl_consho_payment', target: 'config.onsubmit', priority: 32)]
    #[AsCallback(table: 'tl_consho_payment', target: 'config.onsubmit', priority: -32)]
    #[AsCallback(table: 'tl_consho_delivery', target: 'config.onsubmit', priority: 32)]
    #[AsCallback(table: 'tl_consho_delivery', target: 'config.onsubmit', priority: -32)]
    #[AsCallback(table: 'tl_consho_delivery_item', target: 'config.onsubmit', priority: 32)]
    #[AsCallback(table: 'tl_consho_delivery_item', target: 'config.onsubmit', priority: -32)]
    #[AsCallback(table: 'tl_consho_complaint', target: 'config.onsubmit', priority: 32)]
    #[AsCallback(table: 'tl_consho_complaint', target: 'config.onsubmit', priority: -32)]
    #[AsCallback(table: 'tl_consho_complaint_item', target: 'config.onsubmit', priority: 32)]
    #[AsCallback(table: 'tl_consho_complaint_item', target: 'config.onsubmit', priority: -32)]
    public function onSubmit(DataContainer $dc): void
    {
        $this->changed((string) $dc->table, (int) $dc->id);
    }

    /** Called before the row is gone. */
    #[AsCallback(table: 'tl_consho_payment', target: 'config.ondelete', priority: -32)]
    #[AsCallback(table: 'tl_consho_delivery', target: 'config.ondelete', priority: -32)]
    #[AsCallback(table: 'tl_consho_delivery_item', target: 'config.ondelete', priority: -32)]
    #[AsCallback(table: 'tl_consho_complaint', target: 'config.ondelete', priority: -32)]
    #[AsCallback(table: 'tl_consho_complaint_item', target: 'config.ondelete', priority: -32)]
    public function onDelete(DataContainer $dc, int|string $undoId): void
    {
        $this->underWay->about((string) $dc->table, (int) $dc->id);
    }

    /**
     * Once per restored row, all of them in one transaction.
     *
     * @param array<string, mixed> $row
     */
    #[AsCallback(table: 'tl_consho_payment', target: 'config.onundo', priority: -32)]
    #[AsCallback(table: 'tl_consho_delivery', target: 'config.onundo', priority: -32)]
    #[AsCallback(table: 'tl_consho_delivery_item', target: 'config.onundo', priority: -32)]
    #[AsCallback(table: 'tl_consho_complaint', target: 'config.onundo', priority: -32)]
    #[AsCallback(table: 'tl_consho_complaint_item', target: 'config.onundo', priority: -32)]
    public function onUndo(string $table, array $row, DataContainer $dc): void
    {
        $this->changed($table, (int) ($row['id'] ?? 0));
    }

    private function changed(string $table, int $id): void
    {
        $this->log->record($this->owner->object($table), $this->owner->owners($table, ['id' => $id]));
    }
}
