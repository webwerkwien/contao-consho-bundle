<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order\Manual;

final class ManualOrderPlaced
{
    /**
     * @param bool $wasAlreadyPlaced the basket had been ordered before; nothing new was written or sent
     * @param bool $confirmationSent whether the customer's confirmation left
     */
    public function __construct(
        public readonly int $orderId,
        public readonly string $orderNumber,
        public readonly string $grandTotal,
        public readonly string $currency,
        public readonly bool $wasAlreadyPlaced,
        public readonly bool $confirmationSent,
    ) {
    }
}
