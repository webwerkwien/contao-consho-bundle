<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Customer;

use Contao\StringUtil;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Webwerkwien\ContaoConshoBundle\Cart\ShopPageUrls;
use Webwerkwien\ContaoConshoBundle\Mail\MailTransportFactoryInterface;
use Webwerkwien\ContaoConshoBundle\Mail\SenderAddress;
use Webwerkwien\ContaoConshoBundle\Notification\MailFrames;
use Webwerkwien\ContaoConshoBundle\Notification\MailRenderer;
use Webwerkwien\ContaoConshoBundle\Notification\MailText;
use Webwerkwien\ContaoConshoBundle\Notification\OrderConfirmationSourceInterface;
use Webwerkwien\ContaoConshoBundle\Notification\RecipientResolver;

/**
 * The mails of a registration that a shop activates at once.
 *
 * Contao's own notice to the administrator does not fit such a registration.
 * It lists the form data as submitted, before the activation: "disabled" and
 * without the customer group the account is given right after. And it sends
 * a stranger's data to the administrator whether anyone asked for it or not —
 * a registration is no order, nothing requires the operator to learn of it.
 * So Consho mutes it for these modules (RegistrationActivation) and sends its
 * own, only where the module asks for it, with only what the operator needs
 * to recognise the account: name, company, e-mail, groups, a link into the
 * back end.
 *
 * The customer, for their part, always hears of it (toCustomer()): without an
 * activation mail an account would come into being unannounced — for whoever
 * owns the address too, if someone else typed it in.
 */
final class RegistrationMail
{
    public const OPERATOR_TEMPLATE = '@Contao/mail/consho_registration_operator.html.twig';

    public const CUSTOMER_TEMPLATE = '@Contao/mail/consho_registration_confirmation.html.twig';

    public function __construct(
        private readonly Connection $connection,
        private readonly OrderConfirmationSourceInterface $shops,
        private readonly MailRenderer $renderer,
        private readonly RecipientResolver $recipients,
        private readonly MailTransportFactoryInterface $transports,
        private readonly UrlGeneratorInterface $router,
        #[Autowire(service: 'monolog.logger.contao.error')]
        private readonly LoggerInterface $logger = new NullLogger(),
        // Links into the shop. Optional for the tests: without, none.
        private readonly ShopPageUrls|null $pageUrls = null,
        // The shop's logo and footer. Optional for the tests.
        private readonly MailFrames|null $frames = null,
    ) {
    }

    /**
     * The confirmation to the customer: the account exists, under which
     * name, where to sign in and close it, whom to write to if it was not
     * them. In the language of the start point. Without a shop or a mail
     * configuration nothing goes out; a failure is logged and never stops
     * the registration.
     */
    public function toCustomer(int $memberId, int $rootId): void
    {
        try {
            $member = $this->member($memberId);
            $root = $rootId < 1 ? false : $this->connection->fetchAssociative('SELECT consho_shop, language FROM tl_page WHERE id = ?', [$rootId]);
            $shop = null === $member || false === $root || (int) $root['consho_shop'] < 1 ? null : $this->shops->shop((int) $root['consho_shop']);

            if (null === $member || false === $root || null === $shop || null === $shop['transport'] || '' === $member['email']) {
                return;
            }

            $language = '' !== (string) $root['language'] ? (string) $root['language'] : $shop['fallbackLanguage'];
            $from = SenderAddress::of($shop['transport']);
            $frame = $this->frames?->of((int) $root['consho_shop'], $language);
            $name = trim($member['firstname'].' '.$member['lastname']);
            $pages = new StartPointPage($this->connection);

            $mail = $this->renderer->render(self::CUSTOMER_TEMPLATE, [
                'customer' => ['name' => $name, 'username' => $member['username']],
                'links' => [
                    // Only pages that open: the login for a guest, as on the
                    // product page and in the checkout; closing the account for
                    // a customer, as the note closeAccountPageMissing asks.
                    'account' => $this->link($pages->reachable($rootId, 'consho_loginPage') ?? 0),
                    'close' => $this->link($pages->openToMembers($rootId, 'consho_closeAccountPage') ?? 0),
                    // Whoever owns the address but did not register does not
                    // know the password: "Lost password" proves the mailbox,
                    // then the account can be closed.
                    'password' => $this->link((new AccountPasswordPage($this->connection))->of($rootId) ?? 0),
                ],
                'contact' => $from->getAddress(),
            ], $language, $frame);

            $email = (new Email())
                ->from($from)
                ->to(new Address($member['email'], $name))
                ->subject($mail->subject)
                ->html($mail->body)
                ->text(MailText::fromHtml($mail->body));
            $frame?->embedInto($email);

            $this->transports->create($shop['transport'])->send($email);
        } catch (\Throwable $e) {
            $this->logger->error(\sprintf('The confirmation of registration %d could not be sent: %s', $memberId, $e->getMessage()), ['exception' => $e]);
        }
    }

    /**
     * The notice to the shop's operator address. Without a shop, an operator
     * address or a mail configuration nothing goes out; a failure is logged
     * and never stops the registration.
     */
    public function toOperator(int $memberId, int $rootId): void
    {
        try {
            $member = $this->member($memberId);
            $shopId = $this->shopOf($rootId);
            $shop = null === $member || $shopId < 1 ? null : $this->shops->shop($shopId);

            if (null === $member || null === $shop || null === $shop['transport']) {
                return;
            }

            $recipient = $this->recipients->forOperator($shop, $shop['fallbackLanguage'])[0] ?? null;

            if (null === $recipient) {
                return;
            }

            $mail = $this->renderer->render(self::OPERATOR_TEMPLATE, [
                'member' => [
                    'name' => trim($member['firstname'].' '.$member['lastname']),
                    'company' => $member['company'],
                    'email' => $member['email'],
                    'groups' => $this->groupNames($member['groups']),
                    'active' => !$member['disable'],
                ],
                'link' => $this->router->generate('contao_backend', ['do' => 'member', 'act' => 'edit', 'id' => $memberId], UrlGeneratorInterface::ABSOLUTE_URL),
            ], $recipient->language);

            $email = (new Email())
                ->from(SenderAddress::of($shop['transport']))
                ->to(new Address($recipient->email, $recipient->name))
                ->subject($mail->subject)
                ->html($mail->body)
                ->text(MailText::fromHtml($mail->body));

            $this->transports->create($shop['transport'])->send($email);
        } catch (\Throwable $e) {
            $this->logger->error(\sprintf('The operator notice of registration %d could not be sent: %s', $memberId, $e->getMessage()), ['exception' => $e]);
        }
    }

    /**
     * @return array{username: string, firstname: string, lastname: string, company: string, email: string, groups: mixed, disable: bool}|null
     */
    private function member(int $memberId): array|null
    {
        $row = $this->connection->fetchAssociative('SELECT username, firstname, lastname, company, email, '.$this->connection->quoteIdentifier('groups').' AS memberGroups, disable FROM tl_member WHERE id = ?', [$memberId]);

        if (false === $row) {
            return null;
        }

        return [
            'username' => (string) $row['username'],
            'firstname' => (string) $row['firstname'],
            'lastname' => (string) $row['lastname'],
            'company' => (string) $row['company'],
            'email' => (string) $row['email'],
            'groups' => $row['memberGroups'],
            'disable' => (bool) $row['disable'],
        ];
    }

    /**
     * @return list<string>
     */
    private function groupNames(mixed $groups): array
    {
        $ids = array_values(array_filter(array_map('intval', StringUtil::deserialize($groups, true)), static fn (int $id): bool => $id > 0));

        if ([] === $ids) {
            return [];
        }

        return array_map(
            static fn (mixed $name): string => html_entity_decode((string) $name, \ENT_QUOTES | \ENT_HTML5, 'UTF-8'),
            $this->connection->fetchFirstColumn('SELECT name FROM tl_member_group WHERE id IN (?) ORDER BY name', [$ids], [ArrayParameterType::INTEGER]),
        );
    }

    private function link(int $pageId): string|null
    {
        return $pageId > 0 ? $this->pageUrls?->ofPageId($pageId) : null;
    }

    private function shopOf(int $rootId): int
    {
        return $rootId < 1 ? 0 : (int) $this->connection->fetchOne('SELECT consho_shop FROM tl_page WHERE id = ?', [$rootId]);
    }
}
