<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Payment;

/**
 * Whether a payment method is paid before the goods go out: every one but a
 * purchase on account and cash on delivery.
 *
 * The invoice asks (L-1: issued before shipping, it then covers an advance
 * payment), and so does a shipment reported by another system (block RA).
 */
final class PaidBeforeShipping
{
    /**
     * @param string $type the type of the payment method; '' or an unknown one counts as paid before
     */
    public static function appliesTo(string $type): bool
    {
        return !\in_array($type, [InvoicePaymentHandler::getType(), CashOnDeliveryHandler::getType()], true);
    }
}
