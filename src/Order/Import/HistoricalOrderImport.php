<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order\Import;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Webwerkwien\ContaoConshoBundle\Catalog\ProductKind;
use Webwerkwien\ContaoConshoBundle\Order\OrderLineType;
use Webwerkwien\ContaoConshoBundle\Order\OrderOrigin;
use Webwerkwien\ContaoConshoBundle\Order\OrderOriginVia;
use Webwerkwien\ContaoConshoBundle\Privacy\RetentionPolicy;
use Webwerkwien\ContaoConshoBundle\Shop\ShopCurrencies;

/**
 * Takes orders over from a previous shop, as they were: their numbers, their
 * amounts, their dates. A snapshot, not a purchase — nothing is priced again,
 * no stock is booked, no document is issued, no mail is sent.
 *
 * Not through OrderFactory: the factory prices every line from today's
 * catalogue and allocates a Consho number, which is right for a purchase and
 * wrong for an order of 2019.
 *
 * What it writes depends on how far the order had got:
 *  - completed: the order, its lines, one locked payment over the total and
 *    every line delivered as Consho delivers it — physical lines in a
 *    reported, locked delivery on the shipping date, digital lines, vouchers
 *    and services in one on the payment date (as DigitalRelease reports
 *    them), services also marked performed — so it shows as neither unpaid nor
 *    unshipped, and counts for OSS from its payment and delivery dates like
 *    any other;
 *  - cancelled: the order with cancelledAt;
 *  An order still open is refused: it is finished or cancelled where its
 *  payment and invoice are, and imported by a later run. Its number is
 *  checked all the same, so that the shop does not issue it meanwhile.
 *
 * Each order in a transaction of its own: one that is refused takes nothing
 * with it, and the others go on. An order is recognised by its shop and number;
 * one this import wrote before is left alone (or replaced with --replace, if
 * nothing happened to it since), one that came any other way is refused.
 */
final class HistoricalOrderImport
{
    // Rows the import writes besides the order — and the only ones a replace
    // or rollback may take away with it.
    private const OWN_TABLES = ['tl_consho_order_item', 'tl_consho_payment', 'tl_consho_delivery'];

    // Rows that only exist because something happened to the order in Consho.
    private const LATER_TABLES = ['tl_consho_document', 'tl_consho_withdrawal', 'tl_consho_complaint', 'tl_consho_payment_attempt', 'tl_consho_entitlement', 'tl_consho_order_legal'];

    public function __construct(
        private readonly Connection $connection,
        private readonly ShopCurrencies $currencies,
        #[Autowire(service: 'monolog.logger.contao.general')]
        private readonly LoggerInterface $logger = new NullLogger(),
        #[Autowire(service: 'monolog.logger.contao.error')]
        private readonly LoggerInterface $errors = new NullLogger(),
    ) {
    }

    /**
     * @param iterable<string> $lines the import file, one JSON object per line
     *
     * @throws HistoricalOrderRefused where the shop or the source cannot be used at all
     */
    public function import(int $shopId, string $source, iterable $lines, bool $write, bool $replace, int $now): HistoricalOrderReport
    {
        $shop = $this->shop($shopId);
        $source = trim($source);

        if ('' === $source) {
            throw new HistoricalOrderRefused('Name the old system as the source, e.g. "xtcommerce": it is how a rollback finds these orders.');
        }

        $report = new HistoricalOrderReport($write);
        $range = $this->orderRange($shopId);
        $lineNumber = 0;
        $seen = [];

        foreach ($lines as $line) {
            ++$lineNumber;

            if ('' === trim($line)) {
                continue;
            }

            try {
                $data = json_decode($line, true, 16, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            } catch (\JsonException) {
                $report->refuse(\sprintf('line %d', $lineNumber), 'The line is no valid JSON.');

                continue;
            }

            $reference = HistoricalOrderRecord::referenceOf($data, $lineNumber);
            $number = HistoricalOrderRecord::numberOf($data);

            // Every number of the file, whatever becomes of its order: the
            // counter has to lie above all of them.
            if (null !== $range && null !== $counter = self::aboveCounter($number, $range)) {
                $report->orderCounter = [...$range, 'raiseTo' => max($counter, $report->orderCounter['raiseTo'] ?? 0)];
            }

            if (HistoricalOrderRecord::isOpen($data)) {
                $report->refuse($reference, $this->openReason($shopId, $number, $range));

                continue;
            }

            try {
                $record = HistoricalOrderRecord::fromArray($data, $now);

                // The same order twice in one file: the second would replace
                // the first or be counted as unchanged, and neither is what
                // the file means.
                if (isset($seen[$record->orderNumber])) {
                    throw new HistoricalOrderRefused(\sprintf('The order number %s appears twice in the file (line %d).', $record->orderNumber, $seen[$record->orderNumber]));
                }

                $seen[$record->orderNumber] = $lineNumber;
                $this->one($shop, $source, $record, $range, $write, $replace, $now, $report);
            } catch (HistoricalOrderRefused $e) {
                $report->refuse($reference, $e->getMessage());
            }
        }

        if ($write) {
            $this->logger->info(\sprintf('Orders imported into shop %d from "%s": %d added, %d replaced, %d unchanged, %d past retention, %d refused.', $shopId, $source, $report->added, $report->replaced, $report->unchanged, $report->expired, \count($report->refused)));
        }

        return $report;
    }

    /**
     * Takes away every order this import wrote from $source into the shop,
     * with the rows it wrote — as long as nothing happened to it in Consho
     * since. One that something did happen to stays and is named.
     */
    public function rollback(int $shopId, string $source, bool $write, int $now): HistoricalOrderReport
    {
        $this->shop($shopId);
        $source = trim($source);
        $report = new HistoricalOrderReport($write);

        foreach ($this->connection->fetchAllAssociative('SELECT id, orderNumber, origin FROM tl_consho_order WHERE shop = ? AND origin IS NOT NULL ORDER BY id', [$shopId]) as $row) {
            $origin = OrderOrigin::fromJson((string) $row['origin']);

            if (OrderOriginVia::Import !== $origin?->via || $origin->source !== $source) {
                continue;
            }

            $reason = $this->touchedSinceImport((int) $row['id'], $origin);

            if (null !== $reason) {
                $report->refuse($origin->reference, \sprintf('Order %s stays: %s', $row['orderNumber'], $reason));

                continue;
            }

            if ($write) {
                $this->connection->transactional(fn () => $this->remove((int) $row['id']));
            }

            ++$report->removed;
        }

        if ($write) {
            $this->logger->info(\sprintf('Imported orders from "%s" removed from shop %d: %d removed, %d kept.', $source, $shopId, $report->removed, \count($report->refused)));
        }

        return $report;
    }

    /**
     * @param array<string, mixed>                     $shop
     * @param array{prefix: string, current: int}|null $range
     */
    private function one(array $shop, string $source, HistoricalOrderRecord $record, array|null $range, bool $write, bool $replace, int $now, HistoricalOrderReport $report): void
    {
        $shopId = (int) $shop['id'];
        $origin = $this->origin($source, $record, $now);

        $years = (int) ($shop['retentionYears'] ?? 0);

        if ($years > 0 && RetentionPolicy::endOf($record->createdAt, $years) < $now) {
            ++$report->expired;

            return;
        }

        $existing = $this->connection->fetchAssociative('SELECT id, origin FROM tl_consho_order WHERE shop = ? AND orderNumber = ?', [$shopId, $record->orderNumber]);

        if (false !== $existing) {
            $before = OrderOrigin::fromJson(null === $existing['origin'] ? null : (string) $existing['origin']);

            if (OrderOriginVia::Import !== $before?->via) {
                throw new HistoricalOrderRefused(\sprintf('Shop %d already has an order %s that was not imported. Give the old order another number.', $shopId, $record->orderNumber));
            }

            if (!$replace) {
                ++$report->unchanged;

                return;
            }

            $reason = $this->touchedSinceImport((int) $existing['id'], $before);

            if (null !== $reason) {
                throw new HistoricalOrderRefused(\sprintf('Order %s cannot be replaced: %s', $record->orderNumber, $reason));
            }
        } else {
            $this->checkNumber($record->orderNumber, $range);
        }

        // Only for an order about to be written: one imported before stays
        // unchanged even where the shop has since dropped its status.
        $this->checkAgainstShop($shop, $record);

        if ($write) {
            try {
                $this->connection->transactional(function () use ($existing, $shop, $record, $origin, $now): void {
                    if (false !== $existing) {
                        $this->remove((int) $existing['id']);
                    }

                    $this->write($shop, $record, $origin, $now);
                });
            } catch (\Doctrine\DBAL\Exception $e) {
                // The message may quote a value of the order; it goes to the
                // log, the report only says that the database refused.
                $this->errors->error(\sprintf('Imported order %s could not be written: %s', $record->orderNumber, $e->getMessage()), ['exception' => $e]);

                throw new HistoricalOrderRefused('The database refused the order — a value longer than its field? Details are in the system log.');
            }
        }

        false === $existing ? ++$report->added : ++$report->replaced;
    }

    private function origin(string $source, HistoricalOrderRecord $record, int $now): OrderOrigin
    {
        try {
            return OrderOrigin::import($source, $record->reference, $record->invoiceNumber, $record->invoiceFile, $record->oldStatus, $now);
        } catch (\InvalidArgumentException $e) {
            throw new HistoricalOrderRefused($e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $shop
     */
    private function checkAgainstShop(array $shop, HistoricalOrderRecord $record): void
    {
        $shopId = (int) $shop['id'];
        $accepted = $this->currencies->of($shopId);

        if (!\in_array($record->currency, $accepted, true)) {
            throw new HistoricalOrderRefused(\sprintf('Shop %d does not take %s. Currencies: %s.', $shopId, $record->currency, implode(', ', $accepted) ?: 'none'));
        }

        if ($record->status > 0 && false === $this->connection->fetchOne('SELECT id FROM tl_consho_order_status WHERE id = ? AND pid = ?', [$record->status, $shopId])) {
            $statuses = $this->connection->fetchAllKeyValue('SELECT id, title FROM tl_consho_order_status WHERE pid = ? ORDER BY sorting, id', [$shopId]);
            $list = implode(', ', array_map(static fn ($id, $title): string => \sprintf('%d (%s)', $id, $title), array_keys($statuses), $statuses));

            throw new HistoricalOrderRefused(\sprintf('Status %d is not one of shop %d. Statuses: %s.', $record->status, $shopId, '' === $list ? 'none' : $list));
        }

        if ($record->member > 0 && false === $this->connection->fetchOne('SELECT id FROM tl_member WHERE id = ?', [$record->member])) {
            throw new HistoricalOrderRefused(\sprintf('There is no member %d. Leave "member" out to import it as a guest order.', $record->member));
        }
    }

    /**
     * Why an open order is not taken over — and, where the shop would issue
     * its number itself in the meantime or already has, what to do about that.
     *
     * @param array{prefix: string, current: int}|null $range
     */
    private function openReason(int $shopId, string $orderNumber, array|null $range): string
    {
        $reason = 'The order is still open. Finish or cancel it in the previous shop, then import it with a later run.';

        if ('' === $orderNumber) {
            return $reason.' It names no "orderNumber", so whether the shop would issue its number is not checked.';
        }

        $existing = $this->connection->fetchAssociative('SELECT origin FROM tl_consho_order WHERE shop = ? AND orderNumber = ?', [$shopId, $orderNumber]);

        if (false !== $existing && OrderOriginVia::Import !== OrderOrigin::fromJson(null === $existing['origin'] ? null : (string) $existing['origin'])?->via) {
            return $reason.\sprintf(' Shop %d already has an order %s of its own: give the old order another number then.', $shopId, $orderNumber);
        }

        $counter = self::aboveCounter($orderNumber, $range);

        return null === $counter ? $reason : $reason.\sprintf(' Until then the shop would issue %s itself: raise its order counter to at least %d.', $orderNumber, $counter);
    }

    /**
     * An old number in the shape of Consho's own, above its counter, would be
     * issued a second time by a later purchase.
     *
     * @param array{prefix: string, current: int}|null $range
     */
    private function checkNumber(string $orderNumber, array|null $range): void
    {
        $counter = self::aboveCounter($orderNumber, $range);

        if (null !== $range && null !== $counter) {
            throw new HistoricalOrderRefused(\sprintf('%s has the prefix "%s" of the shop\'s order numbers and lies above their counter (%d): the shop would issue it again. Raise the counter to at least %d first, or import with another prefix.', $orderNumber, $range['prefix'], $range['current'], $counter));
        }
    }

    /**
     * The counter a number stands for, where the shop has not come to it yet.
     *
     * @param array{prefix: string, current: int}|null $range
     */
    private static function aboveCounter(string $orderNumber, array|null $range): int|null
    {
        if (null === $range) {
            return null;
        }

        $prefix = mb_strtolower($range['prefix']);
        $lower = mb_strtolower($orderNumber);
        $rest = substr($lower, \strlen($prefix));

        return str_starts_with($lower, $prefix) && ctype_digit($rest) && (int) $rest > $range['current'] ? (int) $rest : null;
    }

    /**
     * @return array{prefix: string, current: int}|null
     */
    private function orderRange(int $shopId): array|null
    {
        $range = $this->connection->fetchAssociative("SELECT prefix, current FROM tl_consho_number_range WHERE pid = ? AND type = 'order'", [$shopId]);

        return false === $range ? null : ['prefix' => (string) $range['prefix'], 'current' => (int) $range['current']];
    }

    /**
     * Why an imported order can no longer be replaced or removed, or null.
     */
    private function touchedSinceImport(int $orderId, OrderOrigin $origin): string|null
    {
        foreach (self::LATER_TABLES as $table) {
            if ((int) $this->connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE pid = ?', $table), [$orderId]) > 0) {
                return \sprintf('it has rows in %s since the import.', $table);
            }
        }

        $order = $this->connection->fetchAssociative('SELECT tstamp, cancelledAt, paymentSettledAt FROM tl_consho_order WHERE id = ?', [$orderId]);

        if (false === $order) {
            return 'it is gone.';
        }

        $importedAt = $origin->importedAt;

        // A status set, a payment date deferred, a confirmation sent, the
        // mask saved: each moves the order's tstamp.
        if ((int) $order['tstamp'] !== $importedAt) {
            return 'it was changed in Consho since the import.';
        }

        if ((int) $order['cancelledAt'] > $importedAt || (int) $order['paymentSettledAt'] > $importedAt) {
            return 'it was cancelled or paid in Consho since the import.';
        }

        foreach (['tl_consho_payment' => 'a payment', 'tl_consho_delivery' => 'a delivery'] as $table => $what) {
            $later = $this->connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE pid = ? AND tstamp <> ?', $table), [$orderId, $importedAt]);

            if ((int) $later > 0) {
                return \sprintf('%s was added in Consho since the import.', $what);
            }
        }

        // A line can be marked performed, or changed, while the order is not.
        $items = $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_order_item WHERE pid = ? AND tstamp <> ?', [$orderId, $importedAt]);

        if ((int) $items > 0) {
            return 'a line was changed in Consho since the import.';
        }

        // A line of a delivery can change while the delivery itself does not.
        $lines = $this->connection->fetchOne('SELECT COUNT(*) FROM tl_consho_delivery_item i INNER JOIN tl_consho_delivery d ON d.id = i.pid WHERE d.pid = ? AND i.tstamp <> ?', [$orderId, $importedAt]);

        if ((int) $lines > 0) {
            return 'a delivery was changed in Consho since the import.';
        }

        return null;
    }

    /**
     * Only what the import wrote: the guard above made sure there is nothing else.
     */
    private function remove(int $orderId): void
    {
        $deliveries = $this->connection->fetchFirstColumn('SELECT id FROM tl_consho_delivery WHERE pid = ?', [$orderId]);

        if ([] !== $deliveries) {
            $this->connection->executeStatement('DELETE FROM tl_consho_delivery_item WHERE pid IN (?)', [$deliveries], [ArrayParameterType::INTEGER]);
        }

        foreach (self::OWN_TABLES as $table) {
            $this->connection->delete($table, ['pid' => $orderId]);
        }

        // A view link the old customer may have been sent in the meantime.
        $this->connection->delete('tl_consho_order_token', ['pid' => $orderId]);
        $this->connection->delete('tl_consho_order', ['id' => $orderId]);
    }

    /**
     * @param array<string, mixed> $shop
     */
    private function write(array $shop, HistoricalOrderRecord $record, OrderOrigin $origin, int $now): void
    {
        $billing = $record->billing;
        $shipping = $record->shipping;

        $this->connection->insert('tl_consho_order', [
            'tstamp' => $now,
            'createdAt' => $record->createdAt,
            // 0, not NULL: the old shop confirmed it, or nobody can now. NULL
            // would list every imported order as "confirmation not sent", and
            // its resend would mail customers about orders long done.
            'confirmationSentAt' => 0,
            'language' => '' !== $record->language ? $record->language : (string) ($shop['fallbackLanguage'] ?? ''),
            'shop' => (int) $shop['id'],
            'orderNumber' => $record->orderNumber,
            'orderStatus' => $record->status,
            'member' => $record->member,
            'currency' => $record->currency,
            'netTotal' => $record->netTotal,
            'taxTotal' => $record->taxTotal,
            'grandTotal' => $record->grandTotal,
            'shippingMethodTitle' => $record->shippingMethod,
            'paymentMethodTitle' => $record->paymentMethod,
            'cancelledAt' => $record->cancelledAt ?: null,
            'paymentSettledAt' => $record->paidAt ?: null,
            'businessCustomer' => $record->businessCustomer ? 1 : 0,
            'pricesNet' => $record->pricesNet ? 1 : 0,
            'customerType' => $record->customerType,
            // From the old order, never from today's shop: the period it was
            // sold with is the one that applied (§ 11 FAGG, § 355 BGB).
            'withdrawalDays' => $record->withdrawalDays,
            'withdrawalGraceDays' => $record->withdrawalGraceDays,
            'vatId' => $record->vatId,
            'origin' => $origin->toJson(),

            'firstname' => $billing['firstname'],
            'lastname' => $billing['lastname'],
            'email' => $billing['email'],
            'phone' => $billing['phone'],
            'company' => $billing['company'],
            'billingStreet' => $billing['street'],
            'billingPostal' => $billing['postal'],
            'billingCity' => $billing['city'],
            'billingState' => $billing['state'],
            'billingCountry' => $billing['country'],
            'shippingCompany' => $shipping['company'] ?? '',
            'shippingFirstname' => $shipping['firstname'] ?? '',
            'shippingLastname' => $shipping['lastname'] ?? '',
            'shippingStreet' => $shipping['street'] ?? '',
            'shippingPostal' => $shipping['postal'] ?? '',
            'shippingCity' => $shipping['city'] ?? '',
            'shippingState' => $shipping['state'] ?? '',
            'shippingCountry' => $shipping['country'] ?? '',
            'shippingPhone' => $shipping['phone'] ?? '',
        ]);

        $orderId = (int) $this->connection->lastInsertId();
        // What a completed order delivered, by when: order item id => quantity.
        // Electronic as DigitalRelease reports a release — services too, which
        // then also carry performedAt ("Leistung erbracht"). Without
        // a delivery DigitalReleaseCron would select the order every hour,
        // only to find nothing open: performedAt counts as delivered.
        $parcel = [];
        $electronic = [];

        foreach ($record->items as $sorting => $item) {
            $this->connection->insert('tl_consho_order_item', [
                'pid' => $orderId,
                'sorting' => ($sorting + 1) * 128,
                'tstamp' => $now,
                'lineType' => $item['lineType'],
                'product' => $this->productOf($item),
                'productName' => $item['name'],
                'sku' => $item['sku'],
                'quantity' => $item['quantity'],
                'unitPrice' => $item['unitPrice'],
                'taxRate' => $item['taxRate'],
                'taxCountry' => $item['taxCountry'],
                'destinationCountry' => $item['destinationCountry'],
                'taxAmount' => $item['taxAmount'],
                'lineTotal' => $item['lineTotal'],
                'kind' => $item['kind'],
                'stockBooked' => '0.0000',
                'performedAt' => HistoricalOrderState::Completed === $record->state && ProductKind::Service->value === $item['kind'] ? $record->shippedAt : null,
            ]);

            if (OrderLineType::Product->value !== $item['lineType']) {
                continue;
            }

            $itemId = (int) $this->connection->lastInsertId();

            match (ProductKind::tryFrom($item['kind'])) {
                ProductKind::Physical => $parcel[$itemId] = $item['quantity'],
                default => $electronic[$itemId] = $item['quantity'],
            };
        }

        if (HistoricalOrderState::Completed !== $record->state) {
            return;
        }

        $this->connection->insert('tl_consho_payment', [
            'pid' => $orderId,
            'tstamp' => $now,
            'receivedAt' => $record->paidAt,
            'amount' => $record->grandTotal,
            'method' => mb_substr($record->paymentMethod, 0, 64),
            'reference' => mb_substr('Import '.$origin->source.' '.$origin->reference, 0, 255),
            'lockedAt' => $now,
        ]);

        $this->deliver($orderId, $parcel, $record->shippedAt, $now);
        $this->deliver($orderId, $electronic, $record->paidAt, $now);
    }

    /**
     * @param array<int, string> $lines order item id => quantity
     */
    private function deliver(int $orderId, array $lines, int $at, int $now): void
    {
        if ([] === $lines) {
            return;
        }

        $this->connection->insert('tl_consho_delivery', [
            'pid' => $orderId,
            'tstamp' => $now,
            'shippedAt' => $at,
            'carrier' => '',
            'trackingNumber' => '',
            'reportedAt' => $at,
            // 0, not NULL: no mail was recorded, and none failed
            // (DeliveryNotSentIssueSource reads NULL as a failure).
            'notifiedAt' => 0,
            'lockedAt' => $now,
        ]);

        $deliveryId = (int) $this->connection->lastInsertId();

        foreach ($lines as $itemId => $quantity) {
            $this->connection->insert('tl_consho_delivery_item', ['pid' => $deliveryId, 'tstamp' => $now, 'orderItem' => $itemId, 'quantity' => $quantity]);
        }
    }

    /**
     * The Consho product an old line names by its SKU — only where exactly
     * one product has it. A guess would tie a sale to the wrong product.
     *
     * @param array{lineType: string, sku: string} $item
     */
    private function productOf(array $item): int
    {
        if (OrderLineType::Product->value !== $item['lineType'] || '' === $item['sku']) {
            return 0;
        }

        $ids = $this->connection->fetchFirstColumn('SELECT id FROM tl_consho_product WHERE sku = ? LIMIT 2', [$item['sku']]);

        return 1 === \count($ids) ? (int) $ids[0] : 0;
    }

    /**
     * @return array<string, mixed>
     */
    private function shop(int $shopId): array
    {
        $shop = $this->connection->fetchAssociative('SELECT * FROM tl_consho_shop WHERE id = ?', [$shopId]);

        if (false === $shop) {
            $known = $this->connection->fetchAllKeyValue('SELECT id, title FROM tl_consho_shop ORDER BY id');
            $list = implode(', ', array_map(static fn ($id, $title): string => \sprintf('%d (%s)', $id, $title), array_keys($known), $known));

            throw new HistoricalOrderRefused(\sprintf('There is no shop %d. Shops: %s.', $shopId, '' === $list ? 'none' : $list));
        }

        return $shop;
    }
}
