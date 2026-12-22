<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order\Manual;

use Webwerkwien\ContaoConshoBundle\Address\Address;

/**
 * An order taken by phone or e-mail, as the operator was told it.
 */
final class ManualOrderRequest
{
    /**
     * @param list<array{sku: string, quantity: string}> $items
     * @param string                                     $currency empty for the shop's first currency
     * @param Address|null                               $shipping null to deliver to the billing address
     */
    public function __construct(
        public readonly int $shopId,
        public readonly string $language,
        public readonly array $items,
        public readonly Address $billing,
        public readonly Address|null $shipping = null,
        public readonly int $shippingMethod = 0,
        public readonly int $paymentMethod = 0,
        public readonly string $currency = '',
    ) {
    }
}
