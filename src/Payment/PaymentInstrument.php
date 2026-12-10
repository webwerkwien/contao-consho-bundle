<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Payment;

/**
 * How the customer actually paid within a payment method — the provider's
 * code for it: `creditcard`, `eps`, `paybybank` at Mollie. A method such as
 * "Karte, EPS oder Pay by Bank" covers several; bookkeeping and the invoice
 * want the one that was used.
 *
 * The module reports the code with the payment (NotificationResult::paid(),
 * ChargeResult::paid()), the core keeps it on the payment row (`instrument`)
 * and shows it where it names the payment: the back end list, the invoice,
 * the mails about money received. The words come from the module's language
 * file, `$GLOBALS['TL_LANG']['CONSHO']['paymentInstrument'][<code>]`; a code
 * without them is not shown, and the method's title stands alone as before.
 */
final class PaymentInstrument
{
    public const MAX_LENGTH = 32;

    /**
     * The code as stored: lower case, letters, digits, `_`, `-` and `.`, at
     * most 32 characters. Anything else is dropped rather than shortened — a
     * cut code would name another method or none.
     */
    public static function normalize(string $code): string
    {
        $code = strtolower(trim($code));

        return 1 === preg_match('/^[a-z0-9][a-z0-9_.-]{0,'.(self::MAX_LENGTH - 1).'}$/', $code) ? $code : '';
    }

    /**
     * The words for a code from the loaded language files, '' if there are
     * none. For the back end; documents and mails translate in their own
     * language (the templates).
     */
    public static function label(string $code): string
    {
        if ('' === $code) {
            return '';
        }

        $label = $GLOBALS['TL_LANG']['CONSHO']['paymentInstrument'][$code] ?? null;

        return \is_string($label) ? trim($label) : '';
    }
}
