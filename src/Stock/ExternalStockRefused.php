<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Stock;

final class ExternalStockRefused extends \RuntimeException
{
    public function __construct(public readonly ExternalStockRefusal $refusal)
    {
        parent::__construct($refusal->value);
    }
}
