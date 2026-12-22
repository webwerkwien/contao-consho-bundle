<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order\Manual;

/**
 * What the order comes to, before it is placed — the figures the operator
 * reads out to the customer. The basket stays, so that placing it orders
 * exactly this.
 */
final class ManualOrderQuote
{
    /**
     * @param list<array{sku: string, quantity: string, gross: string}> $lines
     * @param list<array{id: int, title: string}>                       $shippingOptions
     * @param list<array{id: int, title: string}>                       $paymentOptions  only those an order taken by phone can use
     */
    public function __construct(
        public readonly int $cartId,
        public readonly string $currency,
        public readonly array $lines,
        public readonly string $shippingTitle,
        public readonly string $paymentTitle,
        public readonly string $netTotal,
        public readonly string $grossTotal,
        public readonly array $shippingOptions,
        public readonly array $paymentOptions,
    ) {
    }
}
