<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\Versions;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Webwerkwien\ContaoConshoBundle\Change\TrackedWrites;
use Webwerkwien\ContaoConshoBundle\Security\InsertTagGuard;

/**
 * "E-Mail berichtigen": the customer mistyped the address in the checkout.
 *
 * Not a field of the order's mask, for two reasons. The mask locks the
 * customer once an invoice is issued, and with prepayment that is the moment
 * of the purchase — the mistake could never be put right. And the address is
 * more than a text: every mail so far went to a mailbox that may belong to
 * somebody else, with a link that opens the order. So the correction
 *
 *  - ends every link to the order issued so far; the next mail brings a new one;
 *  - takes back the confirmation of the address, which was given for the old one;
 *  - moves the order's discount codes to the new address, which is what the
 *    limit per customer counts a guest by.
 *
 * Allowed in every status and after every document: it changes where mail
 * goes, not what was agreed. Documents already issued keep the address they
 * were issued with, and the customer's account keeps its own.
 *
 * The version keeps the old address, the system log who corrected it and why.
 * The log names the order, not the addresses: it is not emptied when the
 * order is anonymised, the versions are.
 */
class OrderEmailCorrection
{
    private const REASON_LENGTH = 255;

    public function __construct(
        private readonly Connection $connection,
        private readonly TrackedWrites $writes,
        #[Autowire(service: 'monolog.logger.contao.general')]
        private readonly LoggerInterface $logger = new NullLogger(),
        // The version of the order. Optional for tests that do not look at it.
        private readonly ContaoFramework|null $framework = null,
        private readonly UrlGeneratorInterface|null $router = null,
    ) {
    }

    /**
     * An anonymised order has no customer left to write to.
     *
     * @param array<string, mixed> $order a row of tl_consho_order
     */
    public function isCorrectable(array $order): bool
    {
        return null === ($order['anonymizedAt'] ?? null);
    }

    /**
     * @return string|null null when corrected; otherwise the reason it was not: `notCorrectable`, `invalid`, `unchanged`, `noReason`
     */
    public function correct(int $orderId, string $email, string $reason, int $now, string $by = '', int $userId = 0): string|null
    {
        $order = $this->connection->fetchAssociative('SELECT * FROM tl_consho_order WHERE id = ?', [$orderId]);

        if (false === $order || !$this->isCorrectable($order)) {
            return 'notCorrectable';
        }

        // Lower case, as the checkout stores it (AddressNormalizer).
        $email = mb_strtolower(trim($email));

        // `{{…}}` is a valid local part to PHP, and Contao would run it.
        if (false === filter_var($email, \FILTER_VALIDATE_EMAIL) || InsertTagGuard::contains($email)) {
            return 'invalid';
        }

        if ($email === mb_strtolower(trim((string) $order['email']))) {
            return 'unchanged';
        }

        // One line: the log is read line by line.
        $reason = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $reason)), 0, self::REASON_LENGTH);

        if ('' === $reason) {
            return 'noReason';
        }

        $this->connection->transactional(function () use ($orderId, $email, $now, $by, $userId): void {
            $versions = $this->versions($orderId, $by, $userId);

            $this->writes->update('tl_consho_order', ['email' => $email, 'emailConfirmedAt' => null, 'tstamp' => $now], ['id' => $orderId]);
            $this->connection->delete('tl_consho_order_token', ['pid' => $orderId]);
            $this->connection->executeStatement(
                "UPDATE tl_consho_cart_rule_redemption SET email = ?, tstamp = ? WHERE orderId = ? AND email <> ''",
                [$email, $now, $orderId],
            );

            $versions?->create();
        });

        $this->logger->info(\sprintf(
            'E-mail address of order %s corrected%s: %s',
            (string) $order['orderNumber'],
            '' !== $by ? ' by '.$by : '',
            $reason,
        ));

        return null;
    }

    private function versions(int $orderId, string $by, int $userId): Versions|null
    {
        if (null === $this->framework) {
            return null;
        }

        $this->framework->initialize();

        $versions = $this->framework->createInstance(Versions::class, ['tl_consho_order', $orderId]);
        $versions->setUsername('' !== $by ? $by : ContaoOrderStatusWriter::USERNAME);
        $versions->setUserId($userId);

        // Otherwise Versions takes the running request, which is the form.
        if (null !== $this->router) {
            $versions->setEditUrl($this->router->generate('contao_backend', ['do' => 'consho_order', 'act' => 'edit', 'id' => $orderId]));
        }

        $versions->initialize();

        return $versions;
    }
}
