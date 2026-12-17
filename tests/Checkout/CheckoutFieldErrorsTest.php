<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Checkout;

use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Address\Address;
use Webwerkwien\ContaoConshoBundle\Checkout\CheckoutData;
use Webwerkwien\ContaoConshoBundle\Checkout\CheckoutFieldErrors;
use Webwerkwien\ContaoConshoBundle\Checkout\CheckoutProblem;

/**
 * Which field a checkout problem marks, and with which text.
 */
final class CheckoutFieldErrorsTest extends TestCase
{
    public function testLeerePflichtfelderBekommenContaosMeldungMitIhremLabel(): void
    {
        $data = (new CheckoutData())->withBilling(new Address(firstname: 'Erika', lastname: 'Muster', country: 'AT'));

        $errors = CheckoutFieldErrors::of($data, [CheckoutProblem::AddressIncomplete]);

        self::assertSame(['billing_street', 'billing_postal', 'billing_city', 'billing_email'], array_keys($errors['fields']));
        self::assertSame(['message' => 'ERR.mandatory', 'label' => 'CONSHO.checkout.field.street'], $errors['fields']['billing_street']);
        self::assertSame(['addressIncomplete' => 'billing_street'], $errors['anchors']);
    }

    public function testLeerzeichenZaehltAlsLeer(): void
    {
        $data = (new CheckoutData())->withBilling($this->complete()->with(['city' => '  ']));

        self::assertSame(['billing_city'], array_keys(CheckoutFieldErrors::of($data, [CheckoutProblem::AddressIncomplete])['fields']));
    }

    public function testEigeneLieferadresseOhneEmail(): void
    {
        $data = (new CheckoutData())
            ->withBilling($this->complete())
            ->withShipping(new Address(lastname: 'Beschenkt', country: 'AT'));

        self::assertSame(
            ['shipping_street', 'shipping_postal', 'shipping_city'],
            array_keys(CheckoutFieldErrors::of($data, [CheckoutProblem::AddressIncomplete])['fields']),
        );
    }

    public function testOhneProblemKeineFeldmeldung(): void
    {
        // An empty field alone is no error: on the first visit to the step,
        // nothing has been asked yet. Only a problem the calculator found
        // marks a field.
        self::assertSame(['fields' => [], 'anchors' => []], CheckoutFieldErrors::of(new CheckoutData(), []));
    }

    public function testLandWirdDortMarkiertWoEsGewaehltWurde(): void
    {
        $billing = (new CheckoutData())->withBilling($this->complete());
        $separate = $billing->withShipping($this->complete());

        self::assertSame(['billing_country'], array_keys(CheckoutFieldErrors::of($billing, [CheckoutProblem::DeliveryCountryNotServed])['fields']));
        self::assertSame(
            ['message' => 'CONSHO.checkout.problem.deliveryCountryNotServed', 'label' => null],
            CheckoutFieldErrors::of($separate, [CheckoutProblem::DeliveryCountryNotServed])['fields']['shipping_country'],
        );
    }

    public function testInsertTagMarkiertGenauDieFelderMitTag(): void
    {
        $data = (new CheckoutData())
            ->withBilling($this->complete()->with(['company' => '{{env::host}}']))
            ->withVatId('ATU{{date}}');

        $fields = CheckoutFieldErrors::of($data, [CheckoutProblem::InsertTagInAddress])['fields'];

        self::assertSame(['billing_company', 'vat_id'], array_keys($fields));
        self::assertSame('CONSHO.checkout.problem.insertTagInAddress', $fields['vat_id']['message']);
    }

    public function testUidTelefonUndGeburtsdatum(): void
    {
        $errors = CheckoutFieldErrors::of(new CheckoutData(), [
            CheckoutProblem::VatIdInvalid,
            CheckoutProblem::PhoneMissing,
            CheckoutProblem::DateOfBirthMissing,
        ]);

        self::assertSame('CONSHO.checkout.problem.vatIdInvalid', $errors['fields']['vat_id']['message']);
        self::assertSame(['message' => 'ERR.mandatory', 'label' => 'CONSHO.checkout.shippingPhone'], $errors['fields']['shipping_phone']);
        self::assertSame(['message' => 'ERR.mandatory', 'label' => 'CONSHO.checkout.dateOfBirth'], $errors['fields']['date_of_birth']);
        self::assertSame(['vatIdInvalid' => 'vat_id', 'phoneMissing' => 'shipping_phone', 'dateOfBirthMissing' => 'date_of_birth'], $errors['anchors']);
    }

    public function testProblemeOhneFeldBleibenNurInDerListe(): void
    {
        $errors = CheckoutFieldErrors::of(new CheckoutData(), [
            CheckoutProblem::BasketEmpty,
            CheckoutProblem::ShippingMethodGone,
            CheckoutProblem::VatServiceUnavailable,
            CheckoutProblem::AgeNotVerifiable,
        ]);

        self::assertSame(['fields' => [], 'anchors' => []], $errors);
    }

    public function testErstesProblemAmFeldGilt(): void
    {
        $data = (new CheckoutData())->withShippingPhone('{{x}}');

        $fields = CheckoutFieldErrors::of($data, [CheckoutProblem::InsertTagInPhone, CheckoutProblem::PhoneMissing])['fields'];

        self::assertSame('CONSHO.checkout.problem.insertTagInPhone', $fields['shipping_phone']['message']);
    }

    private function complete(): Address
    {
        return new Address(lastname: 'Muster', street: 'Gasse 1', postal: '1010', city: 'Wien', country: 'AT', email: 'kunde@example.com');
    }
}
