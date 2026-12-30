<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\EventListener\DataContainer;

use Contao\CoreBundle\DependencyInjection\Attribute\AsCallback;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\DataContainer;
use Contao\Message;
use Contao\StringUtil;
use Symfony\Component\HttpFoundation\RequestStack;
use Webwerkwien\ContaoConshoBundle\Order\OrderAddressLock;
use Webwerkwien\ContaoConshoBundle\Order\OrderAddressState;

/**
 * Shows in the order's mask what OrderAddressLock allows, and refuses the
 * rest on save. The status itself always stays editable: a refund or
 * chargeback after the completion has to be followed by the status, and a
 * completion set by mistake has to be undone.
 *
 * Read-only rather than refused, as LockedRecordListener does it: a read-only
 * widget is not submitted, so nothing changes, and the status — the one field
 * the operator keeps maintaining — stays editable beside it.
 *
 * A select is disabled instead: browsers ignore read-only on it. Contao treats
 * both the same and does not submit the widget.
 *
 * The mask also says, on every open, what can be edited there and why the
 * rest is locked — everything else on an order is the state at the purchase
 * and read-only by definition, which a form of greyed fields does not explain.
 *
 * Contao honours read-only in every form, but the onload callback below sets
 * it for act=edit only — "edit multiple" and "override all" never got it.
 * So the save itself refuses a frozen field too —
 * onbeforesubmit, which every path runs, contao-ai's writer included.
 * DC_Table::save() hands over only values that differ from the stored one, so
 * a frozen value saved unchanged passes. The lock follows the status stored
 * before the save: a status changed in the same save takes effect afterwards,
 * as if the two had been saved one after the other.
 */
class OrderAddressLockListener
{
    public const CUSTOMER_FIELDS = OrderAddressLock::CUSTOMER_FIELDS;

    public const SHIPPING_FIELDS = OrderAddressLock::SHIPPING_FIELDS;

    /** Never editable here; the DCA marks them itself. */
    public const FIXED_FIELDS = OrderAddressLock::FIXED_FIELDS;

    public const REMAINDER_FIELD = OrderAddressLock::REMAINDER_FIELD;

    public function __construct(
        private readonly RequestStack $requests,
        private readonly ContaoFramework $framework,
        private readonly OrderAddressLock $lock,
    ) {
    }

    #[AsCallback(table: 'tl_consho_order', target: 'config.onload')]
    public function __invoke(DataContainer|null $dc = null): void
    {
        $request = $this->requests->getCurrentRequest();

        if (null === $dc || null === $request || 'edit' !== $request->query->get('act') || (int) $dc->id < 1) {
            return;
        }

        $state = $this->lock->state((int) $dc->id);

        foreach ($this->lock->locked($state) as $field) {
            if (isset($GLOBALS['TL_DCA']['tl_consho_order']['fields'][$field])) {
                $key = 'select' === ($GLOBALS['TL_DCA']['tl_consho_order']['fields'][$field]['inputType'] ?? null) ? 'disabled' : 'readonly';
                $GLOBALS['TL_DCA']['tl_consho_order']['fields'][$field]['eval'][$key] = true;
            }
        }

        $this->framework->getAdapter(Message::class)->addInfo($this->notice($state));
    }

    /**
     * @param array<string, mixed> $values the changed fields
     *
     * @return array<string, mixed>
     */
    #[AsCallback(table: 'tl_consho_order', target: 'config.onbeforesubmit')]
    public function refuseFrozen(array $values, DataContainer $dc): array
    {
        $fixed = array_values(array_intersect(array_keys($values), self::FIXED_FIELDS));

        if ([] !== $fixed) {
            throw new \RuntimeException(\sprintf('%s (%s)', $GLOBALS['TL_LANG']['tl_consho_order']['fieldsFixed'] ?? 'fieldsFixed', implode(', ', $fixed)));
        }

        $changed = (int) $dc->id < 1 ? [] : array_values(array_intersect(array_keys($values), $this->lock->locked($this->lock->state((int) $dc->id))));

        if ([] !== $changed) {
            throw new \RuntimeException(\sprintf('%s (%s)', $GLOBALS['TL_LANG']['tl_consho_order']['addressesFrozen'] ?? 'addressesFrozen', implode(', ', $changed)));
        }

        return $values;
    }

    /**
     * What the operator can still change on this order, and why the rest is
     * locked.
     */
    private function notice(OrderAddressState $state): string
    {
        $lang = $GLOBALS['TL_LANG']['tl_consho_order'] ?? [];
        $parts = $lang['editNoticeParts'] ?? [];
        $locked = $this->lock->locked($state);
        $editable = [$parts['status'] ?? 'status'];

        if (!\in_array(self::REMAINDER_FIELD, $locked, true)) {
            $editable[] = $parts['remainder'] ?? 'remainder';
        }

        if (!\in_array(self::CUSTOMER_FIELDS[0], $locked, true)) {
            $editable[] = $parts['customer'] ?? 'customer';
        }

        if (!\in_array(self::SHIPPING_FIELDS[0], $locked, true)) {
            $editable[] = $parts['shipping'] ?? 'shipping';
        }

        $last = array_pop($editable);
        // One item takes the singular ("ist" rather than "sind" in German).
        $notice = [] === $editable
            ? \sprintf($lang['editNoticeSingle'] ?? $lang['editNotice'] ?? '%s', $last)
            : \sprintf($lang['editNotice'] ?? '%s', implode(', ', $editable).($lang['editNoticeAnd'] ?? ' & ').$last);

        if (null !== $state->held) {
            // Shown as HTML; a status title is free text.
            return $notice.' '.\sprintf($lang['editNoticeHeld'] ?? '%s', StringUtil::specialchars($state->held));
        }

        if ($state->invoiced) {
            $notice .= ' '.($lang['editNoticeInvoice'] ?? 'editNoticeInvoice');
        }

        if ($state->delivered) {
            $notice .= ' '.($lang['editNoticeDelivery'] ?? 'editNoticeDelivery');
        } elseif ($state->noParcel) {
            $notice .= ' '.($lang['editNoticeNoParcel'] ?? 'editNoticeNoParcel');
        }

        if ($state->invoiced) {
            $notice .= ' '.($lang['editNoticeRemainderInvoiced'] ?? 'editNoticeRemainderInvoiced');
        } elseif ($state->complete) {
            $notice .= ' '.($lang['editNoticeRemainderComplete'] ?? 'editNoticeRemainderComplete');
        }

        return $notice;
    }
}
