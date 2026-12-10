<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Payment;

use PHPUnit\Framework\TestCase;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentInstrument;

final class PaymentInstrumentTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['TL_LANG']);
    }

    public function testDerCodeWirdKleinGeschriebenUndSonstVerworfen(): void
    {
        self::assertSame('creditcard', PaymentInstrument::normalize(' CreditCard '));
        self::assertSame('apple_pay.v2-x', PaymentInstrument::normalize('apple_pay.v2-x'));
        self::assertSame('', PaymentInstrument::normalize('kredit karte'));
        self::assertSame('', PaymentInstrument::normalize('<b>'));
        self::assertSame('', PaymentInstrument::normalize(str_repeat('a', 33)), 'zu lang: verworfen, nicht gekürzt');
        self::assertSame(str_repeat('a', 32), PaymentInstrument::normalize(str_repeat('a', 32)));
    }

    public function testDieWorteKommenAusDerSprachdatei(): void
    {
        $GLOBALS['TL_LANG']['CONSHO']['paymentInstrument']['eps'] = 'EPS-Überweisung';

        self::assertSame('EPS-Überweisung', PaymentInstrument::label('eps'));
        self::assertSame('', PaymentInstrument::label('creditcard'));
        self::assertSame('', PaymentInstrument::label(''));
    }
}
