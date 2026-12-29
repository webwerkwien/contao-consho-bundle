<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\EventListener\DataContainer;

use Contao\CoreBundle\DependencyInjection\Attribute\AsCallback;
use Contao\DataContainer;
use Doctrine\DBAL\Connection;
use Webwerkwien\ContaoConshoBundle\Change\ChangeLog;
use Webwerkwien\ContaoConshoBundle\Change\ChangeOwner;
use Webwerkwien\ContaoConshoBundle\Change\ChangesUnderWay;

/**
 * Logs what Contao itself writes to products and prices: their masks, the
 * toggle, "edit multiple", copy, move, delete, undo and restoring a version.
 *
 * Runs after the other callbacks (priority), some of which still write. What
 * the callbacks themselves write is logged by TrackedWrites.
 *
 * A new record is logged with its first save, not when the mask opens.
 */
class ProductChangeListener
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ChangeOwner $owner,
        private readonly ChangeLog $log,
        private readonly ChangesUnderWay $underWay,
    ) {
    }

    /**
     * The main product a variant leaves has changed as well. The save callback,
     * and not onbeforesubmit: a new parent may also be written as a move, which
     * runs the callbacks of the field and oncut, but none of the mask's.
     */
    #[AsCallback(table: 'tl_consho_product', target: 'fields.pid.save', priority: -32)]
    public function onSaveParent(mixed $value, DataContainer $dc): mixed
    {
        $id = (int) $dc->id;
        // Never saved, it was nobody's product or variant yet.
        $old = $this->connection->fetchOne('SELECT pid FROM tl_consho_product WHERE id = ? AND tstamp > 0', [$id]);

        if (false !== $old && (int) $old !== (int) $value) {
            $this->underWay->about('tl_consho_product', $id);
        }

        return $value;
    }

    // First as well: Contao stores the row without a transaction, and it stays
    // changed where a later callback throws.
    #[AsCallback(table: 'tl_consho_product', target: 'config.onsubmit', priority: 32)]
    #[AsCallback(table: 'tl_consho_product', target: 'config.onsubmit', priority: -32)]
    #[AsCallback(table: 'tl_consho_product', target: 'config.oncut', priority: -32)]
    public function onSubmitProduct(DataContainer $dc): void
    {
        $this->changed('tl_consho_product', (int) $dc->id);
    }

    #[AsCallback(table: 'tl_consho_price', target: 'config.onsubmit', priority: 32)]
    #[AsCallback(table: 'tl_consho_price', target: 'config.onsubmit', priority: -32)]
    public function onSubmitPrice(DataContainer $dc): void
    {
        $this->changed('tl_consho_price', (int) $dc->id);
    }

    #[AsCallback(table: 'tl_consho_product', target: 'config.oncopy', priority: -32)]
    public function onCopyProduct(int|string $insertId, DataContainer $dc): void
    {
        $this->changed('tl_consho_product', (int) $insertId);
    }

    #[AsCallback(table: 'tl_consho_price', target: 'config.oncopy', priority: -32)]
    public function onCopyPrice(int|string $insertId, DataContainer $dc): void
    {
        $this->changed('tl_consho_price', (int) $insertId);
    }

    #[AsCallback(table: 'tl_consho_product', target: 'config.ondelete', priority: -32)]
    public function onDeleteProduct(DataContainer $dc, int|string $undoId): void
    {
        $this->underWay->about('tl_consho_product', (int) $dc->id);
    }

    #[AsCallback(table: 'tl_consho_price', target: 'config.ondelete', priority: -32)]
    public function onDeletePrice(DataContainer $dc, int|string $undoId): void
    {
        $this->underWay->about('tl_consho_price', (int) $dc->id);
    }

    /**
     * Called once per restored row. Contao restores all of them in one
     * transaction, so the entry shows only when the last one is back.
     *
     * @param array<string, mixed> $row
     */
    #[AsCallback(table: 'tl_consho_product', target: 'config.onundo', priority: -32)]
    #[AsCallback(table: 'tl_consho_price', target: 'config.onundo', priority: -32)]
    public function onUndo(string $table, array $row, DataContainer $dc): void
    {
        $this->changed($table, (int) ($row['id'] ?? 0));
    }

    /**
     * @param array<string, mixed> $data
     */
    #[AsCallback(table: 'tl_consho_product', target: 'config.onrestore_version', priority: -32)]
    #[AsCallback(table: 'tl_consho_price', target: 'config.onrestore_version', priority: -32)]
    public function onRestoreVersion(string $table, int $id, int $version, array $data): void
    {
        $this->changed($table, $id);
    }

    private function changed(string $table, int $id): void
    {
        $this->log->record($this->owner->object($table), $this->owner->owners($table, ['id' => $id]));
    }
}
