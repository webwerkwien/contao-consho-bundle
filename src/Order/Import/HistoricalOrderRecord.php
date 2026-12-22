<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order\Import;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Webwerkwien\ContaoConshoBundle\Catalog\ProductKind;
use Webwerkwien\ContaoConshoBundle\Order\OrderLineType;

/**
 * One order from an old system, as one line of the import file gives it —
 * read and checked on its own, before the shop is asked anything.
 *
 * What is checked here is whether the order adds up: every line comes to its
 * quantity times its net price plus tax, within a cent per piece (old systems
 * round a gross unit price, Consho keeps four places); the lines come to the
 * total exactly; net and tax come to the total exactly. An order that does not
 * add up would carry its error into every report that reads it.
 *
 * The figures stay as the old system had them. Nothing is priced again.
 */
final class HistoricalOrderRecord
{
    public const ADDRESS_FIELDS = ['company', 'firstname', 'lastname', 'street', 'postal', 'city', 'state', 'country', 'phone', 'email'];

    /**
     * @param array<string, string>                                                                                                                                                                     $billing
     * @param array<string, string>                                                                                                                                                                     $shipping empty where it went to the billing address
     * @param list<array{lineType: string, name: string, sku: string, quantity: string, unitPrice: string, taxRate: string, taxCountry: string, destinationCountry: string, kind: string, lineTotal: string, taxAmount: string}> $items
     */
    private function __construct(
        public readonly string $reference,
        public readonly string $orderNumber,
        public readonly int $createdAt,
        public readonly HistoricalOrderState $state,
        public readonly string $language,
        public readonly string $currency,
        public readonly int $status,
        public readonly string $oldStatus,
        public readonly string $invoiceNumber,
        public readonly string $invoiceFile,
        public readonly int $member,
        public readonly string $customerType,
        public readonly bool $businessCustomer,
        public readonly bool $pricesNet,
        public readonly string $vatId,
        public readonly int $withdrawalDays,
        public readonly int $withdrawalGraceDays,
        public readonly array $billing,
        public readonly array $shipping,
        public readonly string $shippingMethod,
        public readonly string $paymentMethod,
        public readonly string $netTotal,
        public readonly string $taxTotal,
        public readonly string $grandTotal,
        public readonly int $paidAt,
        public readonly int $shippedAt,
        public readonly int $cancelledAt,
        public readonly array $items,
    ) {
    }

    /**
     * The reference of a line that could not even be read, for the report:
     * its own if it has one, otherwise its line in the file.
     */
    public static function referenceOf(mixed $data, int $lineNumber): string
    {
        $reference = \is_array($data) ? self::scalar($data['reference'] ?? null) : '';

        return '' === $reference ? \sprintf('line %d', $lineNumber) : $reference;
    }

    /**
     * The order number of a line, '' where it has none — also of an order that
     * is not taken over.
     */
    public static function numberOf(mixed $data): string
    {
        return \is_array($data) ? self::scalar($data['orderNumber'] ?? null) : '';
    }

    /**
     * Still running in the old system. No state of its own: such an order is
     * not imported, and nothing else of its line has to be right.
     */
    public static function isOpen(mixed $data): bool
    {
        return \is_array($data) && 'open' === self::scalar($data['state'] ?? null);
    }

    /**
     * @throws HistoricalOrderRefused
     */
    public static function fromArray(mixed $data, int $now): self
    {
        if (!\is_array($data)) {
            throw new HistoricalOrderRefused('The line is not a JSON object.');
        }

        $reference = self::required($data, 'reference');
        $billing = self::address($data['billing'] ?? null, 'billing');

        foreach (['email', 'country'] as $field) {
            if ('' === $billing[$field]) {
                throw new HistoricalOrderRefused(\sprintf('"billing.%s" is missing.', $field));
            }
        }

        $state = HistoricalOrderState::tryFrom(self::scalar($data['state'] ?? null));

        if (null === $state) {
            throw new HistoricalOrderRefused('"state" is missing or unknown. States: completed, cancelled.');
        }

        $customerType = self::scalar($data['customerType'] ?? null);

        if (!\in_array($customerType, ['consumer', 'business'], true)) {
            throw new HistoricalOrderRefused('"customerType" is missing or unknown. Types: consumer, business.');
        }

        $createdAt = self::date($data, 'createdAt', $now, true);
        $currency = strtoupper(self::required($data, 'currency'));
        $shipping = self::address($data['shipping'] ?? null, 'shipping');
        $items = self::items($data['items'] ?? null, $billing, $shipping);

        $grandTotal = self::amount($data, 'grandTotal');
        $netTotal = self::amount($data, 'netTotal');
        $taxTotal = self::amount($data, 'taxTotal');
        self::addsUp($items, $netTotal, $taxTotal, $grandTotal);

        $paidAt = HistoricalOrderState::Completed === $state ? (self::date($data, 'paidAt', $now) ?: $createdAt) : 0;

        return new self(
            $reference,
            self::required($data, 'orderNumber'),
            $createdAt,
            $state,
            strtolower(self::scalar($data['language'] ?? null)),
            $currency,
            self::integer($data, 'status', 0),
            self::scalar($data['oldStatus'] ?? null),
            self::scalar($data['invoiceNumber'] ?? null),
            self::scalar($data['invoiceFile'] ?? null),
            self::integer($data, 'member', 0),
            $customerType,
            true === ($data['businessCustomer'] ?? false),
            true === ($data['pricesNet'] ?? false),
            self::scalar($data['vatId'] ?? null),
            self::integer($data, 'withdrawalDays'),
            self::integer($data, 'withdrawalGraceDays'),
            $billing,
            array_filter($shipping, static fn (string $value): bool => '' !== $value) ? $shipping : [],
            self::scalar($data['shippingMethod'] ?? null),
            self::scalar($data['paymentMethod'] ?? null),
            $netTotal,
            $taxTotal,
            $grandTotal,
            $paidAt,
            HistoricalOrderState::Completed === $state ? (self::date($data, 'shippedAt', $now) ?: $paidAt) : 0,
            HistoricalOrderState::Cancelled === $state ? (self::date($data, 'cancelledAt', $now) ?: $createdAt) : 0,
            $items,
        );
    }

    /**
     * @param array<string, string> $billing
     * @param array<string, string> $shipping
     *
     * @return list<array{lineType: string, name: string, sku: string, quantity: string, unitPrice: string, taxRate: string, taxCountry: string, destinationCountry: string, kind: string, lineTotal: string, taxAmount: string}>
     */
    private static function items(mixed $items, array $billing, array $shipping): array
    {
        if (!\is_array($items) || [] === $items || !array_is_list($items)) {
            throw new HistoricalOrderRefused('"items" needs at least one line.');
        }

        $deliveredTo = '' !== $shipping['country'] ? $shipping['country'] : $billing['country'];
        $lines = [];

        foreach ($items as $index => $item) {
            $at = \sprintf('items[%d]', $index);

            if (!\is_array($item)) {
                throw new HistoricalOrderRefused(\sprintf('"%s" is not an object.', $at));
            }

            $type = OrderLineType::tryFrom(self::scalar($item['type'] ?? null) ?: OrderLineType::Product->value);

            if (null === $type) {
                throw new HistoricalOrderRefused(\sprintf('"%s.type" is unknown. Types: %s.', $at, implode(', ', array_map(static fn (OrderLineType $case): string => $case->value, OrderLineType::cases()))));
            }

            $isProduct = OrderLineType::Product === $type;
            $kind = $isProduct ? (self::scalar($item['kind'] ?? null) ?: ProductKind::Physical->value) : '';

            if ($isProduct && null === ProductKind::tryFrom($kind)) {
                throw new HistoricalOrderRefused(\sprintf('"%s.kind" is unknown. Kinds: physical, digital, service, voucher.', $at));
            }

            $quantity = self::amount($item, 'quantity', $at, '1');
            $unitPrice = self::amount($item, 'unitPrice', $at);
            $taxRate = self::amount($item, 'taxRate', $at);
            $lineTotal = self::amount($item, 'lineTotal', $at);

            if ($isProduct && !BigDecimal::of($quantity)->isPositive()) {
                throw new HistoricalOrderRefused(\sprintf('"%s.quantity" must be more than 0.', $at));
            }

            if (BigDecimal::of($taxRate)->isNegative()) {
                throw new HistoricalOrderRefused(\sprintf('"%s.taxRate" is negative.', $at));
            }

            $net = BigDecimal::of($quantity)->multipliedBy($unitPrice);
            $expected = $net->multipliedBy(BigDecimal::of($taxRate)->dividedBy(100, 6)->plus(1));
            $tolerance = BigDecimal::of('0.01')->multipliedBy(BigDecimal::max(BigDecimal::one(), BigDecimal::of($quantity)->abs()));

            if ($expected->minus($lineTotal)->abs()->isGreaterThan($tolerance)) {
                throw new HistoricalOrderRefused(\sprintf('"%s" does not add up: %s × %s plus %s%% tax is %s, not %s.', $at, $quantity, $unitPrice, $taxRate, (string) $expected->toScale(2, RoundingMode::HalfUp), $lineTotal));
            }

            $taxAmount = isset($item['taxAmount']) ? self::amount($item, 'taxAmount', $at) : (string) BigDecimal::of($lineTotal)->minus($net)->toScale(4, RoundingMode::HalfUp);
            $taxCountry = strtoupper(self::scalar($item['taxCountry'] ?? null) ?: $deliveredTo);

            $lines[] = [
                'lineType' => $type->value,
                'name' => self::scalar($item['name'] ?? null),
                'sku' => self::scalar($item['sku'] ?? null),
                'quantity' => $quantity,
                'unitPrice' => $unitPrice,
                'taxRate' => $taxRate,
                'taxCountry' => $taxCountry,
                'destinationCountry' => strtoupper(self::scalar($item['destinationCountry'] ?? null) ?: $deliveredTo),
                'kind' => $kind,
                'lineTotal' => $lineTotal,
                'taxAmount' => $taxAmount,
            ];

            if ($isProduct && '' === $lines[array_key_last($lines)]['name']) {
                throw new HistoricalOrderRefused(\sprintf('"%s.name" is missing.', $at));
            }
        }

        return $lines;
    }

    /**
     * @param list<array{lineTotal: string}> $items
     */
    private static function addsUp(array $items, string $netTotal, string $taxTotal, string $grandTotal): void
    {
        $sum = BigDecimal::zero();

        foreach ($items as $item) {
            $sum = $sum->plus($item['lineTotal']);
        }

        if (!$sum->isEqualTo($grandTotal)) {
            throw new HistoricalOrderRefused(\sprintf('The lines come to %s, not to "grandTotal" %s.', (string) $sum, $grandTotal));
        }

        if (!BigDecimal::of($netTotal)->plus($taxTotal)->isEqualTo($grandTotal)) {
            throw new HistoricalOrderRefused(\sprintf('"netTotal" %s and "taxTotal" %s do not come to "grandTotal" %s.', $netTotal, $taxTotal, $grandTotal));
        }
    }

    /**
     * @return array<string, string>
     */
    private static function address(mixed $address, string $key): array
    {
        if (null !== $address && !\is_array($address)) {
            throw new HistoricalOrderRefused(\sprintf('"%s" is not an object.', $key));
        }

        $values = [];

        foreach (self::ADDRESS_FIELDS as $field) {
            $values[$field] = self::scalar($address[$field] ?? null);
        }

        $values['country'] = strtoupper($values['country']);
        $values['email'] = mb_strtolower($values['email']);

        return $values;
    }

    /**
     * @param array<mixed> $data
     */
    private static function required(array $data, string $key): string
    {
        $value = self::scalar($data[$key] ?? null);

        if ('' === $value) {
            throw new HistoricalOrderRefused(\sprintf('"%s" is missing.', $key));
        }

        return $value;
    }

    /**
     * @param array<mixed> $data
     */
    private static function amount(array $data, string $key, string $at = '', string|null $default = null): string
    {
        $name = '' === $at ? $key : $at.'.'.$key;
        $value = $data[$key] ?? $default;

        if (!\is_string($value) && !\is_int($value) && !\is_float($value)) {
            throw new HistoricalOrderRefused(\sprintf('"%s" is missing.', $name));
        }

        try {
            return (string) BigDecimal::of(trim((string) $value))->toScale(4, RoundingMode::HalfUp);
        } catch (MathException) {
            throw new HistoricalOrderRefused(\sprintf('"%s" is no amount: write it with a dot, e.g. 19.90.', $name));
        }
    }

    /**
     * @param array<mixed> $data
     */
    private static function integer(array $data, string $key, int|null $default = null): int
    {
        $value = $data[$key] ?? $default;

        if (\is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }

        if (!\is_int($value) || $value < 0) {
            throw new HistoricalOrderRefused(\sprintf('"%s" is missing or not a whole number.', $key));
        }

        return $value;
    }

    /**
     * A moment as ISO 8601 with its offset ("2024-03-01T10:15:00+01:00") or
     * as a Unix timestamp. Without an offset a date would depend on the
     * server's time zone; with one it does not.
     *
     * @param array<mixed> $data
     */
    private static function date(array $data, string $key, int $now, bool $required = false): int
    {
        $value = $data[$key] ?? null;

        if (null === $value || '' === $value) {
            if ($required) {
                throw new HistoricalOrderRefused(\sprintf('"%s" is missing.', $key));
            }

            return 0;
        }

        if (\is_int($value)) {
            $timestamp = $value;
        } else {
            $parsed = \is_string($value) ? \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $value) : false;

            if (false === $parsed) {
                throw new HistoricalOrderRefused(\sprintf('"%s" is no date: write it as 2024-03-01T10:15:00+01:00.', $key));
            }

            $timestamp = $parsed->getTimestamp();
        }

        if ($timestamp < 1) {
            throw new HistoricalOrderRefused(\sprintf('"%s" is no date: write it as 2024-03-01T10:15:00+01:00.', $key));
        }

        if ($timestamp > $now) {
            throw new HistoricalOrderRefused(\sprintf('"%s" lies in the future.', $key));
        }

        return $timestamp;
    }

    private static function scalar(mixed $value): string
    {
        return \is_string($value) || \is_int($value) ? trim((string) $value) : '';
    }
}
