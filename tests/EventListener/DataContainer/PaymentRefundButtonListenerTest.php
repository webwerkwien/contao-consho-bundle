<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\EventListener\DataContainer;

use Contao\CoreBundle\DataContainer\DataContainerOperation;
use Contao\DataContainer;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Webwerkwien\ContaoConshoBundle\EventListener\DataContainer\PaymentRefundButtonListener;
use Webwerkwien\ContaoConshoBundle\Payment\Refund\RefundPayout;
use Webwerkwien\ContaoConshoBundle\Security\AfterSalesPermission;

/**
 * Block Zahlung Mollie, 4.4: when "Erstatten", "Erneut auszahlen" and "Von
 * Hand erledigt" appear at a payment. Hidden means, in Contao: HTML ''.
 */
final class PaymentRefundButtonListenerTest extends TestCase
{
    private const NOW = 1_800_000_000;

    public function testErstattenAnJederZahlungMitRest(): void
    {
        $payout = $this->createMock(RefundPayout::class);
        $payout->method('remainder')->willReturnCallback(static fn (int $orderId, int $id): string|null => \in_array($id, [5, 7], true) ? '30.0000' : null);
        $listener = new PaymentRefundButtonListener($payout, $this->security(true));

        $shown = fn (array $record): bool => $this->shown(static fn (DataContainerOperation $o) => $listener->refund($o), $record);

        self::assertTrue($shown(['id' => 5, 'pid' => 1, 'amount' => '30.0000', 'attempt' => 10, 'reference' => 'tr_1']));
        self::assertTrue($shown(['id' => 7, 'pid' => 1, 'amount' => '30.0000', 'attempt' => null, 'reference' => 'Bar']), 'von Hand erfasst: auch');
        self::assertFalse($shown(['id' => 6, 'pid' => 1, 'amount' => '30.0000', 'attempt' => 11, 'reference' => 'tr_2']), 'schon ganz zurückgezahlt');
        self::assertFalse($shown(['id' => 5, 'pid' => 1, 'amount' => '-10.0000', 'attempt' => null, 'reference' => 'tr_1']), 'eine Erstattung');
        self::assertFalse($shown(['id' => 5, 'pid' => 1, 'amount' => '40.0000', 'refundOf' => 3]), 'eine aufgehobene Rückbuchung');
    }

    public function testKorrigierenNurAnEinerGesperrtenZahlungMitRest(): void
    {
        $payout = $this->createMock(RefundPayout::class);
        $payout->method('correctable')->willReturnCallback(static fn (int $id): string|null => 5 === $id ? '30.0000' : null);
        $listener = new PaymentRefundButtonListener($payout, $this->security(true));

        $shown = fn (array $record): bool => $this->shown(static fn (DataContainerOperation $o) => $listener->correct($o), $record);

        // Whether the payment is locked (lockedAt or a refund against it) is
        // decided by correctable(), see RefundPayoutCorrectionTest.
        self::assertTrue($shown(['id' => 5, 'amount' => '30.0000', 'lockedAt' => 100]));
        self::assertTrue($shown(['id' => 5, 'amount' => '30.0000', 'lockedAt' => null]), 'durch eine Erstattung gesperrt');
        self::assertFalse($shown(['id' => 8, 'amount' => '30.0000', 'lockedAt' => null]), 'ungesperrt: bearbeiten');
        self::assertFalse($shown(['id' => 5, 'amount' => '-10.0000', 'lockedAt' => 100]), 'eine Erstattung');
        self::assertFalse($shown(['id' => 6, 'amount' => '30.0000', 'lockedAt' => 100]), 'nichts mehr übrig');
    }

    public function testErneutAuszahlenNurNachEinerAblehnung(): void
    {
        $listener = new PaymentRefundButtonListener($this->createStub(RefundPayout::class), $this->security(true));
        $shown = fn (string $state): bool => $this->shown(static fn (DataContainerOperation $o) => $listener->retry($o), ['payoutState' => $state]);

        self::assertTrue($shown('failed'));

        foreach (['', 'requested', 'sending', 'done', 'manual'] as $state) {
            self::assertFalse($shown($state), $state);
        }
    }

    public function testVonHandErledigtWoEsWartetOderScheiterte(): void
    {
        $listener = new PaymentRefundButtonListener($this->createStub(RefundPayout::class), $this->security(true), static fn (): int => self::NOW);
        $shown = fn (string $state, int $tstamp = self::NOW): bool => $this->shown(static fn (DataContainerOperation $o) => $listener->manual($o), ['payoutState' => $state, 'tstamp' => $tstamp]);

        self::assertTrue($shown('failed'));
        self::assertTrue($shown('requested'));
        self::assertTrue($shown('sending', self::NOW - 7200), 'hängt');
        self::assertFalse($shown('sending', self::NOW - 10), 'die Anfrage läuft noch');
        self::assertFalse($shown('done'));
        self::assertFalse($shown('manual'));
        self::assertFalse($shown(''));
    }

    public function testOhneAfterSalesRechtAusgegrautNichtVerborgen(): void
    {
        // Block Rechte, RM3: where an operation applies, a user without the
        // permission sees it disabled (the icon greyed, no link); where it
        // does not apply, it stays hidden as before.
        $payout = $this->createMock(RefundPayout::class);
        $payout->method('remainder')->willReturnCallback(static fn (int $orderId, int $id): string|null => 5 === $id ? '30.0000' : null);
        $payout->method('correctable')->willReturn('30.0000');
        $listener = new PaymentRefundButtonListener($payout, $this->security(false), static fn (): int => self::NOW);

        foreach ([
            'refund' => ['id' => 5, 'pid' => 1, 'amount' => '30.0000', 'attempt' => 10, 'reference' => 'tr_1'],
            'correct' => ['id' => 5, 'amount' => '30.0000', 'lockedAt' => 100],
        ] as $method => $record) {
            $operation = $this->operation(static fn (DataContainerOperation $o) => $listener->$method($o), $record);
            self::assertNull($operation->getHtml(), $method.': nicht verborgen');
            self::assertFalse(isset($operation['href']), $method.': ohne Link');
            self::assertSame('ok--disabled.svg', $operation['icon'], $method.': ausgegraut');
        }

        // No disabled variant of their icons in Contao: hidden instead.
        foreach (['retry' => ['payoutState' => 'failed'], 'manual' => ['payoutState' => 'failed', 'tstamp' => self::NOW]] as $method => $record) {
            self::assertSame('', $this->operation(static fn (DataContainerOperation $o) => $listener->$method($o), $record)->getHtml(), $method);
        }

        self::assertSame('', $this->operation(static fn (DataContainerOperation $o) => $listener->retry($o), ['payoutState' => 'done'])->getHtml(), 'trifft nicht zu: verborgen');
    }

    /**
     * @param \Closure(DataContainerOperation): void $callback
     * @param array<string, mixed>                   $record
     */
    private function shown(\Closure $callback, array $record): bool
    {
        return '' !== $this->operation($callback, $record)->getHtml();
    }

    /**
     * @param \Closure(DataContainerOperation): void $callback
     * @param array<string, mixed>                   $record
     */
    private function operation(\Closure $callback, array $record): DataContainerOperation
    {
        $operation = new DataContainerOperation('op', ['href' => 'key=op', 'icon' => 'ok.svg', 'label' => ['op', '%s']], ['id' => 1, ...$record], $this->createStub(DataContainer::class));
        $callback($operation);

        return $operation;
    }

    private function security(bool $afterSales): Security
    {
        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturnCallback(static fn (string $attribute): bool => AfterSalesPermission::ATTRIBUTE === $attribute ? $afterSales : true);

        return $security;
    }
}
