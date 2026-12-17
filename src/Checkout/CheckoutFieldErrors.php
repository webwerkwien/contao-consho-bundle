<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Checkout;

use Webwerkwien\ContaoConshoBundle\Address\Address;
use Webwerkwien\ContaoConshoBundle\Security\InsertTagGuard;

/**
 * Which checkout field a problem belongs to, and what to say at the field
 * (WCAG 3.3.1).
 *
 * The problems themselves stay as they are — one list, shown at the top of the
 * step in a region that is announced. This adds the other half of what
 * Contao's own form widgets do: the message right before the field, the field
 * marked as invalid, and the field described by its message, so whoever lands
 * on it hears what is wrong with it.
 *
 * Texts: an empty required field gets Contao's own "mandatory" message with
 * the field's label (`ERR.mandatory`), as every Contao form says it. The other
 * problems keep the checkout's own text, because Contao has none for them (a
 * country not delivered to, an invalid VAT ID, an insert tag, the age).
 *
 * Keys are the field's id without the `consho_` prefix and the element id:
 * `billing_lastname`, `shipping_city`, `vat_id`, `shipping_phone`,
 * `date_of_birth`. Problems that are no field's — an empty basket, a method
 * that is gone, the VAT service down — have no entry and stay in the list.
 */
final class CheckoutFieldErrors
{
    /**
     * @param list<CheckoutProblem> $problems
     *
     * @return array{
     *     fields: array<string, array{message: string, label: string|null}>,
     *     anchors: array<string, string>
     * } `fields`: field key => translation key of the message and, for
     *   "mandatory", that of the field's label (the message's `%s`).
     *   `anchors`: problem => the first field it marks, for a link from the
     *   list at the top.
     */
    public static function of(CheckoutData $data, array $problems): array
    {
        $fields = [];
        $anchors = [];

        foreach ($problems as $problem) {
            $marked = match ($problem) {
                CheckoutProblem::AddressIncomplete => self::missingAddress($data),
                CheckoutProblem::InsertTagInAddress => self::taggedAddress($data),
                CheckoutProblem::DeliveryCountryNotServed => [
                    ($data->separateShipping ? 'shipping' : 'billing').'_country' => self::own($problem),
                ],
                CheckoutProblem::VatIdInvalid => ['vat_id' => self::own($problem)],
                CheckoutProblem::PhoneMissing => ['shipping_phone' => self::mandatory('CONSHO.checkout.shippingPhone')],
                CheckoutProblem::InsertTagInPhone => ['shipping_phone' => self::own($problem)],
                CheckoutProblem::DateOfBirthMissing => ['date_of_birth' => self::mandatory('CONSHO.checkout.dateOfBirth')],
                CheckoutProblem::TooYoung => ['date_of_birth' => self::own($problem)],
                default => [],
            };

            foreach ($marked as $key => $error) {
                // The first problem at a field speaks for it: an empty field
                // is not also told about the tag it does not contain.
                $fields[$key] ??= $error;
                $anchors[$problem->value] ??= $key;
            }
        }

        return ['fields' => $fields, 'anchors' => $anchors];
    }

    /**
     * The same rule as CheckoutCalculator::addressIsComplete(): the required
     * fields of the billing address plus its e-mail, and those of a separate
     * delivery address.
     *
     * @return array<string, array{message: string, label: string|null}>
     */
    private static function missingAddress(CheckoutData $data): array
    {
        $fields = self::missing('billing', $data->billing, [...CheckoutCalculator::REQUIRED_ADDRESS_FIELDS, 'email']);

        if ($data->separateShipping) {
            $fields += self::missing('shipping', $data->shipping, CheckoutCalculator::REQUIRED_ADDRESS_FIELDS);
        }

        return $fields;
    }

    /**
     * @param list<string> $required
     *
     * @return array<string, array{message: string, label: string|null}>
     */
    private static function missing(string $prefix, Address $address, array $required): array
    {
        $fields = [];

        foreach ($required as $field) {
            if ('' === trim((string) $address->{$field})) {
                $fields[$prefix.'_'.$field] = self::mandatory('CONSHO.checkout.field.'.$field);
            }
        }

        return $fields;
    }

    /**
     * @return array<string, array{message: string, label: string|null}>
     */
    private static function taggedAddress(CheckoutData $data): array
    {
        $error = self::own(CheckoutProblem::InsertTagInAddress);
        $fields = [];
        $addresses = ['billing' => $data->billing];

        // An unused delivery address is stored empty (CheckoutData::withShipping()).
        if ($data->separateShipping) {
            $addresses['shipping'] = $data->shipping;
        }

        foreach ($addresses as $prefix => $address) {
            foreach (get_object_vars($address) as $field => $value) {
                if (\is_string($value) && InsertTagGuard::contains($value)) {
                    $fields[$prefix.'_'.$field] = $error;
                }
            }
        }

        if (InsertTagGuard::contains($data->vatId)) {
            $fields['vat_id'] = $error;
        }

        return $fields;
    }

    /**
     * @return array{message: string, label: string|null}
     */
    private static function mandatory(string $label): array
    {
        return ['message' => 'ERR.mandatory', 'label' => $label];
    }

    /**
     * @return array{message: string, label: string|null}
     */
    private static function own(CheckoutProblem $problem): array
    {
        return ['message' => 'CONSHO.checkout.problem.'.$problem->value, 'label' => null];
    }
}
