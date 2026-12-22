<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Order;

use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Webwerkwien\ContaoConshoBundle\Digital\DigitalRelease;
use Webwerkwien\ContaoConshoBundle\Notification\OrderConfirmationInterface;
use Webwerkwien\ContaoConshoBundle\Order\AfterPurchase;

/**
 * What follows a placed order once its transaction is committed, the same for
 * the checkout and for an order placed for a customer who phoned: the
 * confirmation first, then the digital lines that are due.
 */
class AfterPurchaseTest extends TestCase
{
    public function testDieBestaetigungGehtMitDemLinkHinaus(): void
    {
        $confirmations = new RecordingConfirmations();

        $sent = (new AfterPurchase($confirmations))->complete(7, 3, 'https://example.org/bestellung?consho_order=abc', 1_757_000_000);

        self::assertTrue($sent);
        self::assertSame([[7, 3, 'https://example.org/bestellung?consho_order=abc', 1_757_000_000]], $confirmations->calls);
    }

    public function testEinMailfehlerWirdGemeldetNichtGeworfen(): void
    {
        $confirmations = new RecordingConfirmations(answer: false);

        self::assertFalse((new AfterPurchase($confirmations))->complete(7, 3, 'https://example.org/b', 1));
    }

    public function testErstDieBestaetigungDannDieFreigabe(): void
    {
        /** @var \ArrayObject<int, string> $log */
        $log = new \ArrayObject();
        $confirmations = new RecordingConfirmations(log: $log);
        $releases = $this->createMock(DigitalRelease::class);
        $releases->expects(self::once())->method('releaseDue')->with(7, 1)->willReturnCallback(static function () use ($log): int {
            $log[] = 'release';

            return 0;
        });

        (new AfterPurchase($confirmations, $releases))->complete(7, 3, 'https://example.org/b', 1);

        self::assertSame(['confirm', 'release'], $log->getArrayCopy());
    }

    public function testEineFehlgeschlageneFreigabeLandetImLog(): void
    {
        $releases = $this->createMock(DigitalRelease::class);
        $releases->method('releaseDue')->willThrowException(new \RuntimeException('disk full'));
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $messages = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };

        $sent = (new AfterPurchase(new RecordingConfirmations(), $releases, $logger))->complete(7, 3, 'https://example.org/b', 1);

        self::assertTrue($sent);
        self::assertSame(['Digital lines of order 7 could not be released: disk full'], $logger->messages);
    }
}
