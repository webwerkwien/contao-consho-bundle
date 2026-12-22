<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Webwerkwien\ContaoConshoBundle\Digital\DigitalRelease;
use Webwerkwien\ContaoConshoBundle\Notification\OrderConfirmationInterface;

/**
 * What follows a placed order once its transaction is committed (C-9, F-4):
 * the confirmation, then the digital lines that are due.
 *
 * One place for both ways an order is placed — the checkout and an order
 * taken by phone. A distance contract has to be confirmed on a durable
 * medium whichever way it came about (§ 7 Abs. 3 FAGG, § 312f Abs. 2 BGB),
 * and two copies of this step would drift apart.
 *
 * Starting the payment is not part of it: the checkout sends the buyer to the
 * provider, an order taken by phone has no buyer at the screen to send.
 *
 * Never throws. A mail server that is down leaves confirmationSentAt empty for
 * the back end to warn about; a release that fails is caught up by the cron.
 */
final class AfterPurchase
{
    public function __construct(
        private readonly OrderConfirmationInterface $confirmations,
        // Optional for tests; the container always wires it.
        private readonly DigitalRelease|null $releases = null,
        #[Autowire(service: 'monolog.logger.contao.error')]
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @param int    $rootId  the start point the order belongs to
     * @param string $mailUrl the order page with the mail's own token — only a
     *                        click that came through the mail proves the address
     *
     * @return bool whether the customer's confirmation left
     */
    public function complete(int $orderId, int $rootId, string $mailUrl, int $now): bool
    {
        $sent = $this->confirmations->send($orderId, $rootId, $mailUrl, $now);

        /*
         * After the confirmation, which records the consent on a durable
         * medium before anything is supplied. A failure here costs the
         * customer nothing but time: the cron releases what is due.
         */
        try {
            $this->releases?->releaseDue($orderId, $now);
        } catch (\Throwable $e) {
            $this->logger->error(\sprintf('Digital lines of order %d could not be released: %s', $orderId, $e->getMessage()), ['exception' => $e]);
        }

        return $sent;
    }
}
