<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Controller\Backend;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Contao\BackendUser;
use Contao\CoreBundle\Exception\RedirectResponseException;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\CoreBundle\Security\ContaoCorePermissions;
use Contao\CoreBundle\Security\DataContainer\UpdateAction;
use Contao\DataContainer;
use Contao\Message;
use Contao\StringUtil;
use Contao\System;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;
use Webwerkwien\ContaoConshoBundle\Complaint\ComplaintDeliveryDates;
use Webwerkwien\ContaoConshoBundle\Order\OrderLineType;
use Webwerkwien\ContaoConshoBundle\Pricing\MoneyFormatter;
use Webwerkwien\ContaoConshoBundle\Security\AfterSalesPermission;
use Webwerkwien\ContaoConshoBundle\Withdrawal\ProcessingResult;
use Webwerkwien\ContaoConshoBundle\Withdrawal\ValueCompensation;
use Webwerkwien\ContaoConshoBundle\Withdrawal\WithdrawalAssignment;
use Webwerkwien\ContaoConshoBundle\Withdrawal\WithdrawalProcessing;
use Webwerkwien\ContaoConshoBundle\Withdrawal\WithdrawalSignals;
use Webwerkwien\ContaoConshoBundle\Withdrawal\WithdrawalWindowReader;

/**
 * The page "Widerruf entscheiden" (D-3, spec 6.3): the declaration as it
 * arrived, the dates that matter, and the operator's actions — accept or
 * reject, record the return, book the refund. Laid out like "Reklamation
 * entscheiden": the decision as tiles, then one section per step.
 *
 * A page of its own rather than an editable mask: the declaration must never
 * change (it is the proof of the confirmation of receipt), and a DC_Table mask
 * half readonly and half editable, per state, would be a lock to get right in
 * every corner (versions, "Mehrere bearbeiten", copy). Here nothing edits the
 * declaration, because nothing on the page can.
 *
 * Like "Testmail senden": GET renders inside the back end frame, POST acts,
 * reports through Message and redirects to the same page (POST, redirect,
 * GET). Contao's RequestTokenListener checks the POST; the order's
 * UpdateAction guards every action.
 *
 * Operator input that reaches a message is escaped — Contao prints messages as
 * HTML (see MailTransportTestController).
 */
#[Autoconfigure(public: true)]
final class WithdrawalBackendController
{
    public const TEMPLATE = '@Contao/backend/consho_withdrawal_process.html.twig';
    public const ASSIGN_TEMPLATE = '@Contao/backend/consho_withdrawal_assign.html.twig';

    /** Query key: the refund made at the provider to tick (Geldflüsse H1). */
    public const FOREIGN = 'consho_foreign';

    public function __construct(
        private readonly Connection $connection,
        private readonly Security $security,
        private readonly ContaoFramework $framework,
        private readonly RequestStack $requests,
        private readonly WithdrawalProcessing $processing,
        private readonly WithdrawalWindowReader $windows,
        private readonly MoneyFormatter $money,
        private readonly Environment $twig,
        private readonly WithdrawalSignals $signals,
        private readonly UrlGeneratorInterface $router,
        private readonly ValueCompensation $compensations,
        private readonly WithdrawalAssignment $assignment,
        private readonly ComplaintDeliveryDates $deliveryDates,
    ) {
    }

    public function __invoke(DataContainer $dc): string
    {
        $id = (int) $dc->id;
        $withdrawal = $id > 0 ? $this->connection->fetchAssociative('SELECT * FROM tl_consho_withdrawal WHERE id = ?', [$id]) : false;

        // WA, A4: no order yet — the declaration and "Bestellung zuordnen".
        if (false !== $withdrawal && 0 === (int) $withdrawal['pid']) {
            return $this->unassigned($withdrawal);
        }

        $order = false === $withdrawal ? false : $this->connection->fetchAssociative('SELECT * FROM tl_consho_order WHERE id = ?', [(int) $withdrawal['pid']]);

        if (false === $withdrawal || false === $order) {
            throw new NotFoundHttpException();
        }

        // Every action changes the order's balance — an update of the order.
        if (!$this->security->isGranted(ContaoCorePermissions::DC_PREFIX.'tl_consho_order', new UpdateAction('tl_consho_order', $order)) || !(new AfterSalesPermission($this->security))->isGranted()) {
            throw new AccessDeniedHttpException();
        }

        $request = $this->requests->getCurrentRequest();
        $lang = $GLOBALS['TL_LANG']['tl_consho_withdrawal'] ?? [];

        if (null !== $request && $request->isMethod('POST')) {
            $post = $request->request;
            $now = time();
            $action = $post->getString('consho_action');
            $close = false;

            // The decision form: one tile, saved with Contao's own buttons —
            // as on "Reklamation entscheiden".
            if ('' === $action && ($post->has('save') || $post->has('saveNclose'))) {
                $choice = $post->getString('consho_choice');
                $action = \in_array($choice, ['accept', 'reject'], true) ? $choice : 'choiceMissing';
                $close = $post->has('saveNclose');
            }

            $result = match ($action) {
                'accept' => $this->processing->accept($id, self::strings($post->all('accepted')), $now),
                'reject' => $this->processing->reject($id, $post->getString('reason'), $now),
                'return' => $this->processing->recordReturn($id, self::date($post->getString('returnReceivedAt')), self::strings($post->all('returned')), $now, self::restock($post->all('restockShown'), $post->all('restock')), $this->userId()),
                'refund' => $this->processing->refund($id, $post->getString('shipping'), $now, $post->has('compensation') ? $post->getString('compensation') : null, $post->has('throughProvider'), $post->has('consho_confirmed') ? $post->getString('consho_confirmed') : null, self::ids($post->all()['foreign'] ?? []), $this->userName()),
                'choiceMissing' => ProcessingResult::refused('choiceMissing'),
                default => ProcessingResult::refused('unknown'),
            };

            // R5: through a provider, the amount is confirmed before anything
            // is booked — the same inputs again, with the amount shown.
            if ('confirmPayout' === $result->key) {
                return $this->confirmation($withdrawal, $order, $result, $request->getUri(), [
                    'shipping' => $post->getString('shipping'),
                    'compensation' => $post->has('compensation') ? $post->getString('compensation') : null,
                ], self::ids($post->all()['foreign'] ?? []));
            }

            $params = $result->params;

            // The range as the mask names it ("Rechnungskorrektur-Nummer"),
            // not its key.
            if ('numberRangeMissing' === $result->key) {
                $params = array_map(static fn (string $type): string => (string) ($GLOBALS['TL_LANG']['CONSHO']['numberRangeTypes'][$type] ?? $type), $params);
            }

            // "11,25 €" in a German backend, not "11.25".
            $language = (string) ($GLOBALS['TL_LANGUAGE'] ?? 'de');

            foreach ($result->kinds as $position => $kind) {
                if (isset($params[$position])) {
                    $params[$position] = ProcessingResult::MONEY === $kind
                        ? $this->money->format($params[$position], (string) $order['currency'], $language)
                        : $this->money->quantity($params[$position], $language);
                }
            }

            $text = \sprintf(
                (string) ($lang['result'][$result->key] ?? $result->key),
                ...array_map(static fn (string $p): string => StringUtil::specialchars($p), $params),
            );

            $message = $this->framework->getAdapter(Message::class);
            $result->done ? $message->addConfirmation($text) : $message->addError($text);

            throw new RedirectResponseException($close && $result->done ? $this->framework->getAdapter(System::class)->getReferer() : $request->getUri());
        }

        return $this->twig->render(self::TEMPLATE, [
            'messages' => (string) $this->framework->getAdapter(Message::class)->generate(),
            'action' => null === $request ? '' : $request->getUri(),
            'back' => $this->framework->getAdapter(System::class)->getReferer(),
            'lang' => $lang,
            ...$this->view($withdrawal, $order),
        ]);
    }

    /**
     * "Jetzt zurückzahlen" (R5): what goes back through the provider, what
     * stays to pay back by hand, and the inputs to book it with.
     *
     * @param array<string, mixed>       $withdrawal
     * @param array<string, mixed>       $order
     * @param array<string, string|null> $inputs
     * @param list<int>                  $foreign the refunds made at the provider that are part of it
     */
    private function confirmation(array $withdrawal, array $order, ProcessingResult $result, string $action, array $inputs, array $foreign): string
    {
        $language = (string) ($GLOBALS['TL_LANGUAGE'] ?? 'de');
        $currency = (string) $order['currency'];
        [$provider, $manual, $recorded] = $result->params + [2 => '0'];

        return $this->twig->render(self::TEMPLATE, [
            'messages' => '',
            'action' => $action,
            'back' => $this->framework->getAdapter(System::class)->getReferer(),
            'lang' => $GLOBALS['TL_LANG']['tl_consho_withdrawal'] ?? [],
            ...$this->view($withdrawal, $order),
            'confirm' => [
                'amount' => $provider,
                'amountLabel' => $this->money->format($provider, $currency, $language),
                'manualLabel' => BigDecimal::of($manual)->isPositive() ? $this->money->format($manual, $currency, $language) : '',
                'recordedLabel' => BigDecimal::of($recorded)->isPositive() ? $this->money->format($recorded, $currency, $language) : '',
                'inputs' => array_filter($inputs, static fn (string|null $value): bool => null !== $value),
                'foreign' => $foreign,
            ],
        ]);
    }

    /**
     * A withdrawal from the form that matched no order (WA, A4). Whoever may
     * open the list "Widerrufe" sees it — there is no order yet whose rights
     * could decide; assigning it is an update of the order it goes to, the
     * same check as every action on the page "Widerruf entscheiden".
     *
     * @param array<string, mixed> $withdrawal
     */
    private function unassigned(array $withdrawal): string
    {
        if (!$this->security->isGranted(ContaoCorePermissions::USER_CAN_ACCESS_MODULE, 'consho_withdrawal') || !(new AfterSalesPermission($this->security))->isGranted()) {
            throw new AccessDeniedHttpException();
        }

        $request = $this->requests->getCurrentRequest();
        $lang = $GLOBALS['TL_LANG']['tl_consho_withdrawal'] ?? [];
        $id = (int) $withdrawal['id'];

        if (null !== $request && $request->isMethod('POST')) {
            $action = $request->request->getString('consho_action');
            $order = 'assign' === $action ? $this->assignment->findOrder($id, $request->request->getString('orderNumber')) : null;

            $result = match (true) {
                // The same answer for "no such order" and "not yours to edit":
                // a separate one told who may not edit it that the number
                // exists in the shop (WA).
                'assign' === $action && (null === $order || !$this->security->isGranted(ContaoCorePermissions::DC_PREFIX.'tl_consho_order', new UpdateAction('tl_consho_order', $order))) => ProcessingResult::refused('assignNotFound'),
                'assign' === $action => $this->assignment->assign($id, (int) $order['id']),
                // WA: the module right is the gate, as for seeing
                // it: there is no order whose rights could decide, and the
                // table is notEditable, so an UpdateAction on it is always no.
                'dismiss' === $action => $this->assignment->dismiss($id, $request->request->getString('reason'), time()),
                default => ProcessingResult::refused('unknown'),
            };

            $text = \sprintf(
                (string) ($lang['result'][$result->key] ?? $result->key),
                ...array_map(static fn (string $p): string => StringUtil::specialchars($p), $result->params),
            );

            $message = $this->framework->getAdapter(Message::class);
            $result->done ? $message->addConfirmation($text) : $message->addError($text);

            throw new RedirectResponseException($request->getUri());
        }

        $language = (string) ($GLOBALS['TL_LANGUAGE'] ?? 'de');
        $received = (int) $withdrawal['receivedAt'];

        return $this->twig->render(self::ASSIGN_TEMPLATE, [
            'messages' => (string) $this->framework->getAdapter(Message::class)->generate(),
            'action' => null === $request ? '' : $request->getUri(),
            'back' => $this->framework->getAdapter(System::class)->getReferer(),
            'lang' => $lang,
            'withdrawal' => [
                'number' => (string) $withdrawal['number'],
                'receivedAt' => $this->moment($received, $language),
                'source' => (string) ($lang['sources'][$withdrawal['source']] ?? $withdrawal['source']),
                'orderReference' => (string) $withdrawal['orderReference'],
                'name' => (string) $withdrawal['name'],
                'email' => (string) $withdrawal['email'],
                'scope' => (string) $withdrawal['scope'],
                'part' => (string) ($withdrawal['part'] ?? ''),
                'message' => (string) ($withdrawal['message'] ?? ''),
                // WA: dismissed, it shows the decision instead of the actions.
                'dismissed' => 'rejected' === $withdrawal['state'],
                'decidedAt' => null === $withdrawal['decidedAt'] ? '' : $this->moment((int) $withdrawal['decidedAt'], $language),
                'reason' => (string) ($withdrawal['reason'] ?? ''),
            ],
            // The refund falls due from receipt, assigned or not (§ 357 Abs. 1 BGB).
            'refundDueAt' => $this->day(WithdrawalSignals::refundDue($received), $language),
        ]);
    }

    /**
     * @param array<string, mixed> $withdrawal
     * @param array<string, mixed> $order
     *
     * @return array<string, mixed>
     */
    private function view(array $withdrawal, array $order): array
    {
        $language = (string) ($GLOBALS['TL_LANGUAGE'] ?? 'de');
        $currency = (string) $order['currency'];
        $orderId = (int) $order['id'];
        $withdrawalId = (int) $withdrawal['id'];

        // Block G: stockBooked says whether "ins Lager" applies to a line at all.
        $items = $this->connection->fetchAllAssociative('SELECT w.*, (SELECT i.stockBooked FROM tl_consho_order_item i WHERE i.id = w.orderItem) AS stockBooked FROM tl_consho_withdrawal_item w WHERE w.pid = ? ORDER BY w.id', [$withdrawalId]);
        $declared = [];

        foreach ($items as $item) {
            if ((bool) $item['declared']) {
                $declared[(int) $item['orderItem']] = (string) $item['quantity'];
            }
        }

        $elsewhere = array_map(strval(...), $this->connection->fetchAllKeyValue(
            "SELECT wi.orderItem, SUM(wi.acceptedQuantity) FROM tl_consho_withdrawal_item wi
               JOIN tl_consho_withdrawal w ON w.id = wi.pid
              WHERE w.pid = ? AND w.id != ? AND w.state = 'accepted'
              GROUP BY wi.orderItem",
            [$orderId, $withdrawalId],
        ));

        $goods = [];
        $names = [];
        $delivered = $this->deliveryDates->forOrder($orderId);

        foreach ($this->connection->fetchAllAssociative('SELECT id, productName, quantity, lineType, kind FROM tl_consho_order_item WHERE pid = ? ORDER BY id', [$orderId]) as $row) {
            $names[(int) $row['id']] = (string) $row['productName'];

            if (!OrderLineType::stored((string) $row['lineType'])->isGoods()) {
                continue;
            }

            $itemId = (int) $row['id'];
            $left = BigDecimal::of((string) $row['quantity'])->minus($elsewhere[$itemId] ?? '0');

            // Prefilled with what the customer named; with everything left for
            // "the whole order"; with nothing for a part in free text — there
            // the operator reads the text and decides.
            $proposed = match ((string) $withdrawal['scope']) {
                'items' => $declared[$itemId] ?? '0',
                'all' => (string) $left,
                default => '0',
            };

            $goods[] = [
                'id' => $itemId,
                'name' => (string) $row['productName'],
                'ordered' => $this->money->quantity((string) $row['quantity'], $language),
                'declared' => isset($declared[$itemId]) ? $this->money->quantity($declared[$itemId], $language) : '',
                'left' => $this->money->quantity((string) BigDecimal::max(BigDecimal::zero(), $left), $language),
                'proposed' => (string) BigDecimal::of($proposed)->strippedOfTrailingZeros(),
                // When it was shipped, and how long before the declaration —
                // the window runs from receipt, so the operator weighs it.
                'delivered' => array_map(fn (int $day): string => $this->deliveredLabel($day, (int) $withdrawal['receivedAt'], $language), $delivered[$itemId] ?? []),
                'deliveryWords' => ComplaintDeliveryDates::words((string) ($row['kind'] ?? ''), $GLOBALS['TL_LANG']['tl_consho_withdrawal'] ?? []),
            ];
        }

        $rows = array_map(fn (array $item): array => [
            'id' => (int) $item['id'],
            'name' => $names[(int) $item['orderItem']] ?? '',
            'accepted' => $this->money->quantity((string) $item['acceptedQuantity'], $language),
            'returned' => (string) BigDecimal::of((string) $item['returnedQuantity'])->strippedOfTrailingZeros(),
            // Block G (G9): only a line the purchase took out of stock can go back.
            'restockable' => BigDecimal::of((string) ($item['stockBooked'] ?? '0'))->isPositive(),
            'restock' => (bool) ($item['restock'] ?? true),
            // Only what left the shop can come back: no return for a line
            // never shipped (a withdrawal before shipping ends in a cancellation).
            'shipped' => isset($delivered[(int) $item['orderItem']]),
        ], array_values(array_filter($items, static fn (array $item): bool => BigDecimal::of((string) $item['acceptedQuantity'])->isPositive())));

        $window = $this->windows->of($orderId);
        $signals = $this->signals->of($withdrawal, time());
        $received = (int) $withdrawal['receivedAt'];
        $proposal = $this->processing->proposal($withdrawalId);
        $state = (string) $withdrawal['state'];

        // Abo-8, P80: the subscriptions bought with this order, and the
        // calculation behind the value compensation (P79).
        $this->framework->getAdapter(System::class)->loadLanguageFile('tl_consho_subscription');
        $subscriptions = array_map(
            fn (array $row): array => [
                'number' => (string) $row['subscriptionNumber'],
                'state' => (string) ($GLOBALS['TL_LANG']['tl_consho_subscription']['states'][$row['state']] ?? $row['state']),
                'url' => $this->router->generate('contao_backend', ['do' => 'consho_subscription', 'act' => 'show', 'id' => (int) $row['id']]),
            ],
            $this->connection->fetchAllAssociative('SELECT id, subscriptionNumber, state FROM tl_consho_subscription WHERE firstOrder = ? ORDER BY id', [$orderId]),
        );

        $compensation = $this->compensations->proposal($withdrawalId);
        $compensationLines = array_map(
            fn (array $line): array => [
                'name' => $line['name'],
                'text' => '' !== $line['reason']
                    ? (string) ($GLOBALS['TL_LANG']['tl_consho_withdrawal']['compensationReasons'][$line['reason']] ?? $line['reason'])
                    : \sprintf(
                        (string) ($GLOBALS['TL_LANG']['tl_consho_withdrawal']['compensationLine'] ?? '%1$s × %2$d / %3$d = %4$s'),
                        $this->money->format($line['gross'], $currency, $language),
                        $line['days'],
                        $line['periodDays'],
                        $this->money->format($line['amount'], $currency, $language),
                    ),
            ],
            $compensation['lines'],
        );

        return [
            'withdrawal' => [
                'number' => (string) $withdrawal['number'],
                'orderNumber' => (string) $order['orderNumber'],
                'receivedAt' => $this->moment($received, $language),
                // WA, B3: received after the window's estimated end — a hint.
                'afterWindow' => (bool) ($withdrawal['afterWindow'] ?? false),
                'source' => (string) ($GLOBALS['TL_LANG']['tl_consho_withdrawal']['sources'][$withdrawal['source']] ?? $withdrawal['source']),
                'name' => (string) $withdrawal['name'],
                'email' => (string) $withdrawal['email'],
                'scope' => (string) $withdrawal['scope'],
                'part' => (string) ($withdrawal['part'] ?? ''),
                'message' => (string) ($withdrawal['message'] ?? ''),
                'state' => $state,
                'reason' => (string) ($withdrawal['reason'] ?? ''),
                'decidedAt' => null === $withdrawal['decidedAt'] ? '' : $this->moment((int) $withdrawal['decidedAt'], $language),
                'returnReceivedAt' => null === $withdrawal['returnReceivedAt'] ? '' : date('Y-m-d', (int) $withdrawal['returnReceivedAt']),
                'returnReceivedAtText' => null === $withdrawal['returnReceivedAt'] ? '' : $this->day((int) $withdrawal['returnReceivedAt'], $language),
                'refunded' => null !== $withdrawal['refundedAt'],
                'refundedAt' => null === $withdrawal['refundedAt'] ? '' : $this->moment((int) $withdrawal['refundedAt'], $language),
                'refundAmount' => null === $withdrawal['refundAmount'] ? '' : $this->money->format((string) $withdrawal['refundAmount'], $currency, $language),
                'refundDocument' => (int) $withdrawal['refundDocument'] > 0 ? (string) $this->connection->fetchOne('SELECT documentNumber FROM tl_consho_document WHERE id = ?', [(int) $withdrawal['refundDocument']]) : (null === ($withdrawal['refundLines'] ?? null) ? '' : (string) ($GLOBALS['TL_LANG']['tl_consho_withdrawal']['refundElsewhere'] ?? '')),
            ],
            'dates' => [
                // A hint, not a judgement (spec 6.3): the operator weighs it.
                'windowClosesAt' => null === $window?->closesAt ? '' : $this->moment($window->closesAt, $language),
                // Rejected, nothing falls due — like the list (D-3).
                'refundDueAt' => 'rejected' === $state ? '' : $this->day(WithdrawalSignals::refundDue($received), $language),
                'overdue' => 'attention' === $signals['state'][0]->value,
            ],
            'signals' => WithdrawalSignals::html($signals),
            'orderUrl' => $this->router->generate('contao_backend', ['do' => 'consho_order', 'act' => 'edit', 'id' => $orderId]),
            // Where the dates of the column "Lieferinformationen" come from.
            'deliveriesUrl' => $this->router->generate('contao_backend', ['do' => 'consho_order', 'table' => 'tl_consho_delivery', 'id' => $orderId]),
            'subscriptions' => $subscriptions,
            'goods' => $goods,
            'rows' => $rows,
            'refund' => [
                'goods' => $this->money->format($proposal['goods'], $currency, $language),
                'shipping' => null === $withdrawal['refundShipping'] ? '0' : (string) BigDecimal::of((string) $withdrawal['refundShipping'])->toScale(2),
                'shippingLeft' => $this->money->format($proposal['shippingLeft'], $currency, $language),
                'returned' => null !== $withdrawal['returnReceivedAt'],
                // DL4 (Abo-8): only goods come back — the hint that the
                // goods are not back yet only where a physical line is
                // accepted that was shipped; unshipped, nothing is to come back.
                'physical' => false !== $this->connection->fetchOne(
                    "SELECT 1 FROM tl_consho_withdrawal_item wi
                       JOIN tl_consho_order_item i ON i.id = wi.orderItem
                      WHERE wi.pid = ? AND wi.acceptedQuantity > 0 AND i.kind = 'physical'
                        AND EXISTS (SELECT 1 FROM tl_consho_delivery_item di JOIN tl_consho_delivery d ON d.id = di.pid
                                     WHERE di.orderItem = wi.orderItem AND d.reportedAt IS NOT NULL AND d.complaint = 0)
                      LIMIT 1",
                    [$withdrawalId],
                ),
                // Shown where a service is withdrawn or an amount is set.
                'compensation' => [] !== $compensationLines || BigDecimal::of((string) ($withdrawal['valueCompensation'] ?? '0'))->isPositive()
                    ? (string) BigDecimal::of((string) ($withdrawal['valueCompensation'] ?? '0'))->toScale(2, RoundingMode::HalfUp)
                    : null,
                'compensationLines' => $compensationLines,
                // WG11: shown where vouchers paid; the refund goes back onto
                // them first, at most that — a fixed split, not a form value.
                'vouchers' => BigDecimal::of($proposal['vouchers'])->isPositive() ? (string) BigDecimal::of($proposal['vouchers'])->toScale(2, RoundingMode::Down) : null,
                'vouchersMax' => $this->money->format($proposal['vouchers'], $currency, $language),
                // Block Zahlung Mollie (R2): the option, preselected, where a
                // provider can pay back — with the most and the methods.
                'provider' => BigDecimal::of($proposal['provider'])->isPositive() ? $this->money->format($proposal['provider'], $currency, $language) : null,
                'providerMethods' => implode(', ', $proposal['providerMethods']),
                // Spec 9.6 B, Geldflüsse T5: open refunds made at the provider,
                // "2,00 € (ID)", to tick as part of this refund. While one is
                // open, the provider is not preselected — it may be this money.
                // Geldflüsse H1: coming from "Nachträge", the refund chosen
                // there is ticked — through the decision too, as the page
                // posts back to its own address.
                'outside' => array_map(fn (array $refund): array => [
                    'id' => $refund['id'],
                    'label' => \sprintf('%s (%s)', $this->money->format($refund['amount'], $refund['currency'], $language), $refund['reference']),
                    'chosen' => $refund['id'] === $this->requests->getCurrentRequest()?->query->getInt(self::FOREIGN),
                ], $proposal['outside']),
            ],
        ];
    }

    /**
     * @param array<mixed> $values
     *
     * @return array<int, string>
     */
    /**
     * "ins Lager" per line (Block G, G9). A checkbox that is not ticked is not
     * sent at all, so the form names every line it showed one for in
     * `restockShown` — only those are decided here, the others keep theirs.
     *
     * @param array<mixed> $shown
     * @param array<mixed> $ticked
     *
     * @return array<int, bool>
     *
     * @internal public for the test only
     */
    public static function restock(array $shown, array $ticked): array
    {
        $restock = [];

        foreach (array_keys($shown) as $id) {
            $restock[(int) $id] = isset($ticked[$id]);
        }

        return $restock;
    }

    private function userId(): int
    {
        $user = $this->security->getUser();

        return $user instanceof BackendUser ? (int) $user->id : 0;
    }

    private function userName(): string
    {
        $user = $this->security->getUser();

        return $user instanceof BackendUser ? (string) $user->username : '';
    }

    private static function strings(array $values): array
    {
        $strings = [];

        foreach ($values as $key => $value) {
            if (\is_scalar($value)) {
                $strings[(int) $key] = (string) $value;
            }
        }

        return $strings;
    }

    /**
     * The ticked refunds made at the provider, as IDs. Which of them are
     * this order's and still open, RefundPayout checks under the lock.
     *
     * @return list<int>
     */
    private static function ids(mixed $values): array
    {
        if (!\is_array($values)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(static fn (mixed $value): int => \is_scalar($value) ? (int) $value : 0, $values), static fn (int $id): bool => $id > 0)));
    }

    private static function date(string $value): int
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return false === $date ? 0 : $date->getTimestamp();
    }

    private function moment(int $timestamp, string $language): string
    {
        return (string) (new \IntlDateFormatter(str_replace('-', '_', $language), \IntlDateFormatter::MEDIUM, \IntlDateFormatter::SHORT, date_default_timezone_get()))->format($timestamp);
    }

    /**
     * "03.11.2026, 2 Tage vor Eingang", as on "Reklamation entscheiden".
     */
    private function deliveredLabel(int $day, int $received, string $language): string
    {
        $date = $this->day($day, $language);
        $text = ComplaintDeliveryDates::gap($day, $received, $GLOBALS['TL_LANG']['tl_consho_withdrawal']['deliveredGap'] ?? []);

        return '' === $text ? $date : $date.', '.$text;
    }

    private function day(int $timestamp, string $language): string
    {
        return (string) (new \IntlDateFormatter(str_replace('-', '_', $language), \IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE, date_default_timezone_get()))->format($timestamp);
    }
}
