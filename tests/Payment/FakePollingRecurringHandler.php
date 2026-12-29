<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Payment;

use Symfony\Component\HttpFoundation\Request;
use Webwerkwien\ContaoConshoBundle\Document\DocumentTrigger;
use Webwerkwien\ContaoConshoBundle\Payment\AttemptState;
use Webwerkwien\ContaoConshoBundle\Payment\ChargeResult;
use Webwerkwien\ContaoConshoBundle\Payment\NotificationResult;
use Webwerkwien\ContaoConshoBundle\Payment\OrderView;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentAdjustment;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentAttempt;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentContext;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentStart;
use Webwerkwien\ContaoConshoBundle\Payment\PollingPaymentHandlerInterface;
use Webwerkwien\ContaoConshoBundle\Payment\RecurringPaymentHandlerInterface;

/**
 * FakeRecurringHandler that can also be asked about an attempt
 * (PollingPaymentHandlerInterface): answers what the test tells it to.
 */
final class FakePollingRecurringHandler implements RecurringPaymentHandlerInterface, PollingPaymentHandlerInterface
{
    public NotificationResult|\Throwable $poll;

    /** @var list<int> */
    public array $polled = [];

    public function __construct(public readonly FakeRecurringHandler $inner)
    {
        $this->poll = NotificationResult::ignored();
    }

    public static function getType(): string
    {
        return FakeRecurringHandler::TYPE;
    }

    public function poll(PaymentAttempt $attempt, array $config): NotificationResult
    {
        $this->polled[] = $attempt->id;

        if ($this->poll instanceof \Throwable) {
            throw $this->poll;
        }

        return $this->poll;
    }

    public function isAvailable(PaymentContext $context, array $config): bool
    {
        return $this->inner->isAvailable($context, $config);
    }

    public function adjustment(PaymentContext $context, array $config): PaymentAdjustment|null
    {
        return $this->inner->adjustment($context, $config);
    }

    public function documentTrigger(array $config): DocumentTrigger
    {
        return $this->inner->documentTrigger($config);
    }

    public function start(PaymentAttempt $attempt, OrderView $order, array $config): PaymentStart
    {
        return $this->inner->start($attempt, $order, $config);
    }

    public function handleReturn(Request $request, PaymentAttempt $attempt, array $config): AttemptState
    {
        return $this->inner->handleReturn($request, $attempt, $config);
    }

    public function handleNotification(Request $request, PaymentAttempt $attempt, array $config): NotificationResult
    {
        return $this->inner->handleNotification($request, $attempt, $config);
    }

    public function cancel(PaymentAttempt $attempt, array $config): void
    {
        $this->inner->cancel($attempt, $config);
    }

    public function charge(PaymentAttempt $attempt, OrderView $order, string $mandate, array $config): ChargeResult
    {
        return $this->inner->charge($attempt, $order, $mandate, $config);
    }
}
