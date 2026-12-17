<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Cancellation;

use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Cancellation\CancellationForm;

/**
 * Which fields of the cancellation form an error marks.
 */
final class CancellationFieldErrorsTest extends TestCase
{
    private const EMPTY = ['subscriptionNumber' => '', 'email' => '', 'kind' => 'ordinary', 'reason' => '', 'name' => '', 'date' => ''];

    public function testFehlendeAngabenMarkierenNurDieLeerenFelderInFormularreihenfolge(): void
    {
        $fields = CancellationForm::fieldErrors('missing', [...self::EMPTY, 'email' => 'a@b.c'], true);

        self::assertSame(['name', 'subscriptionNumber'], array_keys($fields));
        self::assertSame(['message' => 'ERR.mandatory', 'label' => 'CONSHO.cancellation.name'], $fields['name']);
    }

    public function testOhneIdentifizierungNurDieErklaerung(): void
    {
        self::assertSame(['name'], array_keys(CancellationForm::fieldErrors('missing', self::EMPTY, false)));
    }

    public function testUnbekannteArtIstLeer(): void
    {
        self::assertSame(['kind', 'name'], array_keys(CancellationForm::fieldErrors('missing', [...self::EMPTY, 'kind' => 'irgendwas'], false)));
    }

    public function testGrundUndDatumMitEigenemText(): void
    {
        self::assertSame(
            ['reason' => ['message' => 'CONSHO.cancellation.error.reasonMissing', 'label' => null]],
            CancellationForm::fieldErrors('reasonMissing', self::EMPTY, true),
        );
        self::assertSame(['date'], array_keys(CancellationForm::fieldErrors('dateInvalid', self::EMPTY, true)));
    }

    public function testInsertTagMarkiertGenauDieFelderMitTag(): void
    {
        $fields = CancellationForm::fieldErrors('insertTag', [...self::EMPTY, 'name' => '{{env::host}}', 'email' => 'x{{date}}'], true);

        self::assertSame(['name', 'email'], array_keys($fields));
        self::assertSame('CONSHO.cancellation.error.insertTag', $fields['email']['message']);

        // Without identification the address is no field of the form.
        self::assertSame(['name'], array_keys(CancellationForm::fieldErrors('insertTag', [...self::EMPTY, 'name' => '{{x}}', 'email' => '{{y}}'], false)));
    }

    public function testVertragsfehlerMarkierenKeinFeld(): void
    {
        foreach (['notFound', 'tooMany', 'alreadyEnding', 'ended', null] as $error) {
            self::assertSame([], CancellationForm::fieldErrors($error, self::EMPTY, true));
        }
    }
}
