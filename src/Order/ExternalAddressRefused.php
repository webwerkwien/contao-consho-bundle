<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order;

/**
 * Nothing was written, not even the fields that could have been.
 */
final class ExternalAddressRefused extends \RuntimeException
{
    /**
     * @param array<string, OrderAddressRefusal> $refusals by column
     */
    public function __construct(public readonly array $refusals)
    {
        parent::__construct(implode(', ', array_map(static fn (string $field, OrderAddressRefusal $refusal): string => $field.': '.$refusal->value, array_keys($refusals), $refusals)));
    }
}
