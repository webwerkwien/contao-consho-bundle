<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order;

final class ExternalShipmentRefused extends \RuntimeException
{
    /**
     * @param list<int> $items the lines it is about, where it is about lines
     */
    public function __construct(
        public readonly ExternalShipmentRefusal $refusal,
        public readonly array $items = [],
    ) {
        parent::__construct($refusal->value);
    }
}
