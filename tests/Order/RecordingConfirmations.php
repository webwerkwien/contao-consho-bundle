<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Order;

use Webwerkwien\ContaoConshoBundle\Notification\OrderConfirmationInterface;

/**
 * Records the confirmations asked for and answers as told.
 */
final class RecordingConfirmations implements OrderConfirmationInterface
{
    /** @var list<array{int, int, string, int}> */
    public array $calls = [];

    /**
     * @param \ArrayObject<int, string>|null $log
     */
    public function __construct(private readonly bool $answer = true, private readonly \ArrayObject|null $log = null)
    {
    }

    public function send(int $orderId, int $rootId, string $viewUrl, int $now, bool $copyOperator = true): bool
    {
        $this->calls[] = [$orderId, $rootId, $viewUrl, $now];
        $this->log?->append('confirm');

        return $this->answer;
    }
}
