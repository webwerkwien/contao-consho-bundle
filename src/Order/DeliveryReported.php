<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order;

use Brick\Math\BigDecimal;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Versions;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Webwerkwien\ContaoConshoBundle\Catalog\ProductKind;
use Webwerkwien\ContaoConshoBundle\Change\TrackedWrites;
use Webwerkwien\ContaoConshoBundle\Document\DeferredArchive;
use Webwerkwien\ContaoConshoBundle\Document\DeliveryNoteIssuer;
use Webwerkwien\ContaoConshoBundle\Document\DocumentArchiverInterface;
use Webwerkwien\ContaoConshoBundle\Document\DocumentIssuerInterface;
use Webwerkwien\ContaoConshoBundle\Document\DocumentRepositoryInterface;
use Webwerkwien\ContaoConshoBundle\Document\DocumentTrigger;
use Webwerkwien\ContaoConshoBundle\Document\DocumentType;
use Webwerkwien\ContaoConshoBundle\Notification\OrderEventMail;
use Webwerkwien\ContaoConshoBundle\Notification\OrderPageLink;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentHandlers;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentMethodLookupInterface;
use Webwerkwien\ContaoConshoBundle\Pricing\MoneyFormatter;
use Webwerkwien\ContaoConshoBundle\Stock\StockAllocation;

/**
 * "Als versandt melden" (D-1, spec D 5.4).
 *
 * An explicit action, not the save of the delivery: its items are child
 * records and exist only after the delivery is stored. Reporting is the
 * moment the parcel is final — from then on it counts in the balance, is
 * locked (A2), and the customer is told what is in it.
 *
 *  1. under lockOrder(): refused if already reported, if it carries nothing,
 *     or if an item exceeds what is still open
 *  2. reportedAt and lockedAt
 *  3. the invoice, if the payment method issues it on shipment (Z2) — with
 *     the FIRST reported delivery, over the whole order
 *  4. the automatic status change
 *  5. the delivery note of this parcel, where the shop issues them (dev#2)
 *  6. after the commit: archive, and the mail "Versendet" with this parcel's
 *     items and the invoice if it was issued now (Z4) — not the delivery
 *     note, which travels in the parcel
 *  7. notifiedAt once the mail left; NULL after a report says it failed
 *     (DeliveryNotSentIssueSource), 0 that none was due
 *
 * A replacement delivery for a complaint takes its own way from step 1 on,
 * see reportReplacement().
 */
class DeliveryReported
{
    public function __construct(
        private readonly Connection $connection,
        private readonly TrackedWrites $writes,
        private readonly PaymentChangeRepositoryInterface $orders,
        private readonly OrderBalanceReaderInterface $balances,
        private readonly PaymentMethodLookupInterface $methods,
        private readonly PaymentHandlers $handlers,
        private readonly DocumentIssuerInterface $documents,
        private readonly DocumentArchiverInterface $archiver,
        private readonly OrderStatusAdvancer $statuses,
        private readonly OrderPageLink $links,
        private readonly OrderEventMail $mail,
        private readonly MoneyFormatter $money,
        #[Autowire(service: 'monolog.logger.contao.error')]
        private readonly LoggerInterface $logger = new NullLogger(),
        // A version of the delivery, as the order gets one (Block D);
        // optional for tests that do not look at it.
        private readonly ContaoFramework|null $framework = null,
        private readonly UrlGeneratorInterface|null $router = null,
        // dev#2: the parcel's delivery note, archived when nothing can roll it
        // back. Optional for tests that do not look at it.
        private readonly DeliveryNoteIssuer|null $deliveryNotes = null,
        private readonly DeferredArchive|null $archive = null,
        // RK-5, S4: a replacement delivery's goods leave the stock when it is
        // reported. Optional for tests that do not look at it.
        private readonly StockAllocation|null $stock = null,
        // The invoice for "Benachrichtigung erneut senden". Optional for
        // tests that do not look at it.
        private readonly DocumentRepositoryInterface|null $documentRows = null,
    ) {
    }

    /**
     * @param bool $mail false for the electronic release (F-4): it rides on
     *                   a mail of its own, and "Versendet" would name a parcel
     *                   that does not exist
     * @param (\Closure(array<string, string>): void)|null $check asked with the locked order before anything is written, for a delivery not reported yet; throws to refuse
     */
    public function report(int $deliveryId, int $now, bool $mail = true, \Closure|null $check = null): DeliveryReport
    {
        $invoiceId = null;
        $deliveryNoteId = null;

        // Before the transaction: its first plain read fixes what it sees
        // (REPEATABLE READ), and that has to be the state after the lock.
        $orderId = (int) $this->connection->fetchOne('SELECT pid FROM tl_consho_delivery WHERE id = ?', [$deliveryId]);

        $this->connection->beginTransaction();

        try {
            $order = $orderId > 0 ? $this->orders->lockOrder($orderId) : null;

            // Read under the lock: two reports of the same delivery wait here.
            $delivery = null === $order ? false : $this->connection->fetchAssociative('SELECT * FROM tl_consho_delivery WHERE id = ?', [$deliveryId]);

            if (null === $order || false === $delivery) {
                $this->connection->commit();

                return DeliveryReport::unknown();
            }

            if (null !== $delivery['reportedAt']) {
                $this->connection->commit();

                return DeliveryReport::alreadyReported();
            }

            if (null !== $check) {
                $check($order);
            }

            $items = $this->itemsOf($deliveryId);

            if ([] === $items) {
                $this->connection->commit();

                return DeliveryReport::empty();
            }

            if ((int) ($delivery['complaint'] ?? 0) > 0) {
                return $this->reportReplacement($order, $delivery, $items, $now);
            }

            $before = $this->balances->of($orderId);
            $tooMuch = [];

            foreach ($items as $itemId => $quantity) {
                $open = $before?->openGoods[$itemId] ?? '0';

                if (BigDecimal::of($quantity)->isGreaterThan($open)) {
                    $tooMuch[] = $itemId;
                }
            }

            if ([] !== $tooMuch) {
                $this->connection->commit();

                return DeliveryReport::tooMuch($this->names($orderId, $tooMuch));
            }

            $versions = $this->versions($orderId, $deliveryId);
            $this->writes->update('tl_consho_delivery', ['reportedAt' => $now, 'lockedAt' => $now, 'tstamp' => $now], ['id' => $deliveryId]);
            $versions?->create();

            if (null === $before || !BigDecimal::of($before->claim)->isZero()) {
                if ($this->issuesOnShipment((int) $order['paymentMethod']) && !$this->documents->hasDocument($orderId, DocumentType::Invoice)) {
                    $invoiceId = $this->documents->issueOnce($orderId, (int) $order['shop'], DocumentType::Invoice);
                }
            }

            $this->statuses->advance($orderId, OrderEvent::DeliveryReported, $now);
            $after = $this->balances->of($orderId);

            // dev#2: with what is still open after THIS parcel, the same
            // balance that tells the mail whether the order is complete.
            $deliveryNoteId = $this->deliveryNotes?->issue($deliveryId, $after->openGoods ?? []);

            $this->connection->commit();
        } catch (\Throwable $e) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }

            throw $e;
        }

        /*
         * The PDF only once nothing can roll the invoice back (Abo-4). Called inside a caller's transaction — the electronic release,
         * a subscription's billing — the commit above only released a
         * savepoint: the invoice number is still locked, and a later rollback
         * would free it while the rendered file stays behind, so the next
         * invoice with that number could not be archived. The caller archives
         * after ITS commit, from the report.
         */
        $nested = $this->connection->getTransactionNestingLevel() > 0;

        if (null !== $invoiceId && !$nested) {
            $this->archiver->archive($invoiceId);
        }

        // Not handed to the caller like the invoice: the callers that report
        // inside their own transaction carry nothing physical, so they get no
        // note — and should one ever do, DeferredArchive waits for its commit.
        if (null !== $deliveryNoteId) {
            $this->archive?->after($deliveryNoteId);
        }

        if (!$mail) {
            // No mail of its own is due: 0, not the NULL that means "failed".
            $this->markNotified($deliveryId, 0, $order);

            return DeliveryReport::reported(false, $nested ? $invoiceId : null);
        }

        $sent = $this->sendShipped($order, $delivery, $items, $invoiceId, null !== $after && $after->deliverySettled());

        if ($sent) {
            $this->markNotified($deliveryId, $now, $order);
        }

        // Every "reported" hands a nested caller its invoice — whichever branch
        // it leaves by (Abo-4).
        return DeliveryReport::reported($sent, $nested ? $invoiceId : null);
    }

    /**
     * "Benachrichtigung erneut senden": the mail of a reported parcel once
     * more — the same mail as at the report, as the confirmation's "Erneut
     * senden" sends the same confirmation. Changes nothing but notifiedAt.
     *
     * The parcel whose first mail carried the invoice carries it again
     * (resentInvoice()): if that mail failed, the customer never got it.
     * Whether the order is complete is read as it stands now. A
     * replacement goes with its own mail, without an attachment.
     *
     * @return bool|null null where there is nothing to send — not reported, or
     *                   an electronic release, which has its own mail;
     *                   otherwise whether the mail left
     */
    public function resendNotification(int $deliveryId, int $now): bool|null
    {
        $delivery = $this->connection->fetchAssociative('SELECT * FROM tl_consho_delivery WHERE id = ?', [$deliveryId]);
        $order = false === $delivery ? false : $this->connection->fetchAssociative('SELECT * FROM tl_consho_order WHERE id = ?', [(int) $delivery['pid']]);

        if (false === $delivery || false === $order || null === $delivery['reportedAt'] || !self::isParcel($this->connection, $deliveryId)) {
            return null;
        }

        $orderId = (int) $order['id'];
        $items = $this->itemsOf($deliveryId);

        if ((int) ($delivery['complaint'] ?? 0) > 0) {
            $sent = $this->sendReplacement($order, $delivery, $items, (string) $this->connection->fetchOne('SELECT number FROM tl_consho_complaint WHERE id = ?', [(int) $delivery['complaint']]));
        } else {
            $invoiceId = $this->resentInvoice($order, $deliveryId);
            $sent = $this->sendShipped($order, $delivery, $items, $invoiceId, true === $this->balances->of($orderId)?->deliverySettled());
        }

        if ($sent) {
            $this->markNotified($deliveryId, $now, $order);
        }

        return $sent;
    }

    /**
     * The invoice a resent mail carries: the one the first mail carried. The
     * report issues it with the first parcel of the order (report()), so a
     * later parcel's mail had none and gets none. A cancelled invoice is not
     * sent again — the cancellation replaced it.
     *
     * @param array<string, mixed> $order
     */
    private function resentInvoice(array $order, int $deliveryId): int|null
    {
        $orderId = (int) $order['id'];

        if (!$this->issuesOnShipment((int) $order['paymentMethod'])) {
            return null;
        }

        $first = $this->connection->fetchOne(
            'SELECT id FROM tl_consho_delivery WHERE pid = ? AND complaint = 0 AND reportedAt IS NOT NULL ORDER BY reportedAt, id LIMIT 1',
            [$orderId],
        );

        if ((int) $first !== $deliveryId) {
            return null;
        }

        $invoiceId = $this->documentRows?->findIdByOrderAndType($orderId, DocumentType::Invoice);

        if (null === $invoiceId || false !== $this->connection->fetchOne('SELECT 1 FROM tl_consho_document WHERE type = ? AND relatedDocument = ?', [DocumentType::Cancellation->value, $invoiceId])) {
            return null;
        }

        return $invoiceId;
    }

    /**
     * Whether a delivery is a parcel — physical goods in it — and not an
     * electronic release, whose notice is the release mail.
     */
    public static function isParcel(Connection $connection, int $deliveryId): bool
    {
        // ProductKind::stored(): no or an unknown kind counts as physical.
        foreach ($connection->fetchFirstColumn(
            'SELECT i.kind FROM tl_consho_delivery_item di
              INNER JOIN tl_consho_order_item i ON i.id = di.orderItem
              WHERE di.pid = ?',
            [$deliveryId],
        ) as $kind) {
            if (ProductKind::stored((string) $kind)->isPhysical()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $order
     * @param array<string, mixed> $delivery
     * @param array<int, string>   $items
     */
    private function sendShipped(array $order, array $delivery, array $items, int|null $invoiceId, bool $complete): bool
    {
        $orderId = (int) $order['id'];
        $viewUrl = $this->links->forMail($order);

        if (null === $viewUrl) {
            $this->logger->warning(\sprintf('The "shipped" mail of order %s was not sent: the shop has no order page.', $order['orderNumber'] ?? $orderId));

            return false;
        }

        return $this->mail->shipped($orderId, [
            'carrier' => (string) $delivery['carrier'],
            'trackingNumber' => (string) $delivery['trackingNumber'],
            'items' => $this->mailItems($orderId, $items, (string) ($order['language'] ?? '')),
            'complete' => $complete,
        ], $invoiceId, $viewUrl);
    }

    /**
     * @param array<string, mixed> $order
     * @param array<string, mixed> $delivery
     * @param array<int, string>   $items
     */
    private function sendReplacement(array $order, array $delivery, array $items, string $complaintNumber): bool
    {
        $orderId = (int) $order['id'];
        $viewUrl = $this->links->forMail($order);

        if (null === $viewUrl) {
            $this->logger->warning(\sprintf('The "replacement shipped" mail of order %s was not sent: the shop has no order page.', $order['orderNumber'] ?? $orderId));

            return false;
        }

        return $this->mail->replacementShipped($orderId, [
            'carrier' => (string) $delivery['carrier'],
            'trackingNumber' => (string) $delivery['trackingNumber'],
            'items' => $this->mailItems($orderId, $items, (string) ($order['language'] ?? '')),
            'complaint' => $complaintNumber,
        ], $viewUrl);
    }

    /**
     * Sent, and only the record of it failed: its own message, as at the
     * confirmation — "not sent" would send the operator to "erneut senden",
     * and the customer would have it twice.
     *
     * @param array<string, mixed> $order
     */
    private function markNotified(int $deliveryId, int $at, array $order): void
    {
        try {
            $this->writes->update('tl_consho_delivery', ['notifiedAt' => $at], ['id' => $deliveryId]);
        } catch (\Throwable $e) {
            $this->logger->error(\sprintf('The shipping notice of a delivery of order %s was sent, but the time could not be recorded — do not resend it: %s', (string) ($order['orderNumber'] ?? ''), $e->getMessage()), ['exception' => $e]);
        }
    }

    /**
     * A replacement delivery (RK-5, S4–S6). Called inside report()'s
     * transaction, under the order's lock; commits or rolls back itself.
     *
     *  - capped by the complaint, not by the order: the goods were delivered
     *    once already and are not open any more
     *  - the stock goes out now, by the purchase click's rule — short stock
     *    without backorder refuses the report, and nothing stays booked
     *  - no invoice, no status change: the order's balance does not move
     *  - the delivery note says which complaint the parcel answers; what
     *    follows separately is still the order's
     *  - once the reported replacements cover every complained quantity, the
     *    complaint is resolved
     *  - the mail "Ersatzlieferung", without an attachment
     *
     * @param array<string, mixed> $order
     * @param array<string, mixed> $delivery
     * @param array<int, string>   $items
     */
    private function reportReplacement(array $order, array $delivery, array $items, int $now): DeliveryReport
    {
        $orderId = (int) $delivery['pid'];
        $deliveryId = (int) $delivery['id'];
        $complaintId = (int) $delivery['complaint'];

        $complaint = $this->connection->fetchAssociative('SELECT number, remedy, state FROM tl_consho_complaint WHERE id = ? AND pid = ?', [$complaintId, $orderId]);

        if (false === $complaint || 'replacement' !== $complaint['remedy'] || \in_array($complaint['state'], ['resolved', 'rejected'], true)) {
            $this->connection->commit();

            return DeliveryReport::notReplacement();
        }

        $contents = new DeliveryContents($this->connection, $this->writes, $this->balances);
        $left = $contents->replaceable($complaintId, $deliveryId);
        $tooMuch = [];

        foreach ($items as $itemId => $quantity) {
            if (BigDecimal::of($quantity)->isGreaterThan($left[$itemId] ?? '0')) {
                $tooMuch[] = $itemId;
            }
        }

        if ([] !== $tooMuch) {
            $this->connection->commit();

            return DeliveryReport::tooMuchForComplaint($this->names($orderId, $tooMuch));
        }

        $short =$this->stock?->bookReplacement($orderId, $deliveryId, $now) ?? [];

        if ([] !== $short) {
            // What was taken for the lines before the short one goes back.
            $this->connection->rollBack();

            return DeliveryReport::outOfStock($this->names($orderId, $short));
        }

        $versions = $this->versions($orderId, $deliveryId);
        $this->writes->update('tl_consho_delivery', ['reportedAt' => $now, 'lockedAt' => $now, 'tstamp' => $now], ['id' => $deliveryId]);
        $versions?->create();

        $after = $this->balances->of($orderId);
        $deliveryNoteId = $this->deliveryNotes?->issue($deliveryId, $after->openGoods ?? []);

        if ($contents->replaced($complaintId)) {
            $this->writes->update('tl_consho_complaint', ['state' => 'resolved', 'resolvedAt' => $now, 'tstamp' => $now], ['id' => $complaintId]);
        }

        $this->connection->commit();

        if (null !== $deliveryNoteId) {
            $this->archive?->after($deliveryNoteId);
        }

        $sent = $this->sendReplacement($order, $delivery, $items, (string) $complaint['number']);

        if ($sent) {
            $this->markNotified($deliveryId, $now, $order);
        }

        return DeliveryReport::reportedReplacement($sent);
    }

    /**
     * Initialized before the report is written, created after — like
     * ContaoOrderStatusWriter: named "Consho", since the electronic release
     * (F-4) has no back end user, and the edit link set by hand, since in a
     * cron there is no request to derive it from.
     */
    private function versions(int $orderId, int $deliveryId): Versions|null
    {
        if (null === $this->framework) {
            return null;
        }

        $this->framework->initialize();

        $versions = $this->framework->createInstance(Versions::class, ['tl_consho_delivery', $deliveryId]);
        $versions->setUsername(ContaoOrderStatusWriter::USERNAME);
        $versions->setUserId(0);

        if (null !== $this->router) {
            $versions->setEditUrl($this->router->generate('contao_backend', ['do' => 'consho_order', 'table' => 'tl_consho_delivery', 'act' => 'edit', 'id' => $deliveryId, 'pid' => $orderId]));
        }

        $versions->initialize();

        return $versions;
    }

    /**
     * @return array<int, string> order item id => quantity, positive only
     */
    private function itemsOf(int $deliveryId): array
    {
        $items = [];

        foreach ($this->connection->fetchAllAssociative('SELECT orderItem, quantity FROM tl_consho_delivery_item WHERE pid = ?', [$deliveryId]) as $row) {
            if (BigDecimal::of((string) $row['quantity'])->isPositive()) {
                $item = (int) $row['orderItem'];
                $items[$item] = (string) BigDecimal::of($items[$item] ?? '0')->plus((string) $row['quantity']);
            }
        }

        return $items;
    }

    /**
     * @param list<int> $itemIds
     *
     * @return list<string>
     */
    private function names(int $orderId, array $itemIds): array
    {
        $names = $this->connection->fetchAllKeyValue('SELECT id, productName FROM tl_consho_order_item WHERE pid = ?', [$orderId]);

        return array_map(static fn (int $id): string => (string) ($names[$id] ?? '#'.$id), $itemIds);
    }

    /**
     * @param array<int, string> $items
     *
     * @return list<array{quantity: string, name: string}>
     */
    private function mailItems(int $orderId, array $items, string $language): array
    {
        $names = $this->connection->fetchAllKeyValue('SELECT id, productName FROM tl_consho_order_item WHERE pid = ?', [$orderId]);
        $lines = [];

        foreach ($items as $itemId => $quantity) {
            $lines[] = ['quantity' => $this->money->quantity($quantity, $language), 'name' => (string) ($names[$itemId] ?? '')];
        }

        return $lines;
    }

    private function issuesOnShipment(int $methodId): bool
    {
        $method = $this->methods->byId($methodId);

        if (null === $method || !$this->handlers->has($method->type)) {
            return false;
        }

        return DocumentTrigger::OnShipment === $this->handlers->get($method->type)->documentTrigger($method->config);
    }
}
