<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order\Manual;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Webwerkwien\ContaoConshoBundle\Address\Address;
use Webwerkwien\ContaoConshoBundle\Address\AddressNormalizer;
use Webwerkwien\ContaoConshoBundle\Cart\CartAgeLimit;
use Webwerkwien\ContaoConshoBundle\Cart\CartItemRow;
use Webwerkwien\ContaoConshoBundle\Cart\DbalCartRepository;
use Webwerkwien\ContaoConshoBundle\Catalog\ProductKind;
use Webwerkwien\ContaoConshoBundle\Checkout\CheckoutCalculator;
use Webwerkwien\ContaoConshoBundle\Checkout\CheckoutData;
use Webwerkwien\ContaoConshoBundle\Checkout\CheckoutProblem;
use Webwerkwien\ContaoConshoBundle\Checkout\CheckoutState;
use Webwerkwien\ContaoConshoBundle\Checkout\MethodOption;
use Webwerkwien\ContaoConshoBundle\Checkout\MethodSettings;
use Webwerkwien\ContaoConshoBundle\Notification\OrderPageLink;
use Webwerkwien\ContaoConshoBundle\Order\AfterPurchase;
use Webwerkwien\ContaoConshoBundle\Order\OrderOrigin;
use Webwerkwien\ContaoConshoBundle\Order\OrderOriginVia;
use Webwerkwien\ContaoConshoBundle\Order\PurchaseHandlerInterface;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentMethodRepositoryInterface;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentStarter;
use Webwerkwien\ContaoConshoBundle\Pricing\PriceAudienceResolver;
use Webwerkwien\ContaoConshoBundle\Shop\ShopCurrencies;
use Webwerkwien\ContaoConshoBundle\Translation\ShopLanguages;

/**
 * An order taken by phone or e-mail, placed as a guest order through the
 * checkout's own rules.
 *
 * Not beside the checkout but through it: a basket is filled, the checkout's
 * calculator prices it, and PurchaseHandler places it — prices, rules, tax,
 * the order number, stock, the frozen legal texts and the invoice by the
 * payment method's trigger are what a purchase in the shop gets. Then the
 * confirmation, which a distance contract needs on a durable medium however it
 * was concluded (§ 7 Abs. 3 FAGG, § 312f Abs. 2 BGB).
 *
 * Two steps. quote() fills a basket of its own and answers with the figures;
 * place() orders that basket if it still comes to the figure the customer was
 * told. A second place() of the same basket answers with the same order —
 * a converted basket says which order it became.
 *
 * What it refuses, and why:
 *  - a shop without guest checkout: it takes no orders without an account;
 *  - digital content: the right of withdrawal lapses only with the customer's
 *    own consent and acknowledgement (§ 18 Abs. 1 Z 11 FAGG, § 356 Abs. 6
 *    BGB), which nobody can give on their behalf;
 *  - vouchers, an age limit and subscriptions: they need what the customer
 *    does at the screen (a code, a date of birth, an account);
 *  - a payment method with a provider: nobody is at the screen to be sent
 *    there, and the order page offers no first payment of its own.
 *
 * The terms tick, the consent to digital content and the date of birth stay
 * empty. How general terms become part of a contract made by phone is the
 * operator's matter.
 */
final class ManualOrder implements ManualOrderInterface
{
    /**
     * Payment methods whose start sends nobody anywhere: the core's own
     * methods without a provider. A module's method is left out even if it
     * would qualify — there is no way to ask a handler whether it redirects
     * before it is started.
     */
    public const PAYMENT_TYPES = ['prepayment', 'invoice', 'cod'];

    public function __construct(
        private readonly Connection $connection,
        private readonly DbalCartRepository $carts,
        private readonly ManualOrderArticlesInterface $articles,
        private readonly CheckoutCalculator $calculator,
        private readonly CartAgeLimit $ageLimits,
        private readonly ShopLanguages $languages,
        private readonly ShopCurrencies $currencies,
        private readonly PriceAudienceResolver $audiences,
        private readonly AddressNormalizer $addresses,
        private readonly PaymentMethodRepositoryInterface $paymentMethods,
        private readonly PurchaseHandlerInterface $purchases,
        private readonly OrderPageLink $links,
        private readonly AfterPurchase $afterPurchase,
        private readonly PaymentStarter $payments,
        #[Autowire(service: 'monolog.logger.contao.error')]
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @throws ManualOrderRefused
     */
    public function quote(ManualOrderRequest $request, int $now): ManualOrderQuote
    {
        $shop = $this->shop($request->shopId);
        $language = $this->language($request->shopId, $request->language);
        $currency = $this->currency($request->shopId, $request->currency);

        if ([] === $request->items) {
            throw new ManualOrderRefused('An order needs at least one product: give its SKU and quantity.');
        }

        $fallback = $this->languages->fallbackOf($request->shopId);
        $lines = [];

        foreach ($request->items as $item) {
            $lines[] = $this->articles->resolve($request->shopId, $item['sku'], $item['quantity'], $language, $fallback, $now) + ['sku' => trim($item['sku'])];
        }

        $billing = $this->addresses->normalize($request->billing);
        $shipping = null === $request->shipping ? new Address() : $this->addresses->normalize($request->shipping);

        if ('' === $billing->email) {
            throw new ManualOrderRefused('The billing address needs an e-mail address: the confirmation goes there.');
        }

        $data = new CheckoutData(
            billing: $billing,
            shipping: $shipping,
            separateShipping: null !== $request->shipping,
            shippingMethod: $request->shippingMethod,
            paymentMethod: $request->paymentMethod,
            shippingPhone: null === $request->shipping ? $billing->phone : $shipping->phone,
        );

        // A basket of its own: no token, no member. The checkout's guest
        // baskets always carry a token while open, so place() can tell this
        // one from a customer's.
        $cartId = $this->carts->create(null, 0, $request->shopId, $now);

        foreach ($lines as $line) {
            $this->carts->addItem($cartId, $line['id'], $line['quantity'], $now);
        }

        $this->carts->saveCheckoutData($cartId, $data, $now);

        $state = $this->stateOf($cartId, $shop, $currency, $language, $fallback, $now);
        $this->refuseWhatThePhoneCannotDo($state);
        $payments = $this->paymentOptions($request->shopId, $state, $language, $fallback);

        $skus = [];

        foreach ($lines as $line) {
            $skus[$line['id']] = $line['sku'];
        }

        return new ManualOrderQuote(
            $cartId,
            $state->currency,
            array_map(static fn ($line): array => [
                'sku' => $skus[$line->articleId] ?? '',
                'quantity' => self::quantity($line->quantity),
                'gross' => self::amount($line->lineGross, $state->currency),
            ], $state->cart->lines),
            $state->shipping->title ?? '',
            $state->payment->title ?? '',
            $state->netTotal,
            $state->grossTotal,
            self::options($state->shippingOptions),
            $payments,
        );
    }

    /**
     * @param int    $shopId        the shop the caller was allowed in for; a basket of another is refused
     * @param string $expectedTotal the total of the quote, as told to the customer
     * @param string $language      the language of the quote — a basket keeps none
     * @param string $currency      the currency of the quote, empty for the shop's first
     *
     * @throws ManualOrderRefused
     */
    public function place(int $shopId, int $cartId, string $expectedTotal, string $language, string $currency, int $now): ManualOrderPlaced
    {
        $cart = $this->connection->fetchAssociative(
            \sprintf('SELECT shop, member, tokenHash, state, %s AS orderId FROM tl_consho_cart WHERE id = ?', $this->connection->quoteIdentifier('order')),
            [$cartId],
        );

        if (false === $cart) {
            throw new ManualOrderRefused(\sprintf('There is no basket %d. Ask for a quote first; it names the basket.', $cartId));
        }

        // The caller was allowed in for this shop, not for the basket's.
        if ($shopId !== (int) $cart['shop']) {
            throw new ManualOrderRefused(\sprintf('Basket %d belongs to another shop. Give the shop of the quote.', $cartId));
        }

        if ('converted' === $cart['state']) {
            return $this->alreadyPlaced((int) $cart['orderId'], $cartId);
        }

        if (null !== $cart['tokenHash'] || 0 !== (int) $cart['member'] || 'open' !== $cart['state']) {
            throw new ManualOrderRefused(\sprintf('Basket %d is a customer\'s basket, not one of a quote. Ask for a quote first; it names the basket.', $cartId));
        }

        $shop = $this->shop($shopId);
        $language = $this->language($shopId, $language);
        $fallback = $this->languages->fallbackOf($shopId);
        $currency = $this->currency($shopId, $currency);
        $rootId = (int) $this->links->rootWithOrderPage($shopId, $language);

        $state = $this->stateOf($cartId, $shop, $currency, $language, $fallback, $now);
        $this->refuseWhatThePhoneCannotDo($state);
        // The basket may have been changed between the two steps.
        $this->paymentOptions($shopId, $state, $language, $fallback);

        try {
            $agrees = BigDecimal::of($expectedTotal)->isEqualTo(BigDecimal::of($state->grossTotal));
        } catch (MathException) {
            throw new ManualOrderRefused(\sprintf('"%s" is no amount. Give the total of the quote, e.g. %s.', $expectedTotal, $state->grossTotal));
        }

        if (!$agrees) {
            throw new ManualOrderRefused(\sprintf('The order now comes to %s %s, not %s. Tell the customer and confirm the new total.', $state->grossTotal, $state->currency, $expectedTotal));
        }

        $audience = $this->audiences->forShop($shopId);

        $placed = $this->purchases->place(
            $cartId,
            $rootId,
            $shopId,
            (string) $shop['country'],
            $language,
            $fallback,
            0,
            $audience->groups,
            $state,
            $now,
            (string) $shop['vatId'],
            $audience->netPriceGroup,
            $audience->showsNet,
            OrderOrigin::connect(),
        );

        if ($placed->wasAlreadyPlaced) {
            return $this->alreadyPlaced($placed->orderId, $cartId);
        }

        $order = $this->order($placed->orderId);
        $link = $this->links->forMail($order);
        $sent = false;

        if (null === $link) {
            $this->logger->error(\sprintf('Order %d was placed without a confirmation: its start point has no order page.', $placed->orderId));
        } else {
            $sent = $this->afterPurchase->complete($placed->orderId, $rootId, $link, $now);
        }

        // The methods allowed here send nobody to a provider; start() opens
        // the attempt the order page and the reminders read.
        try {
            $this->payments->start($placed->orderId, $now);
        } catch (\Throwable $e) {
            $this->logger->error(\sprintf('The payment of order %d could not be started: %s', $placed->orderId, $e->getMessage()), ['exception' => $e]);
        }

        return new ManualOrderPlaced($placed->orderId, (string) $order['orderNumber'], self::amount((string) $order['grandTotal'], (string) $order['currency']), (string) $order['currency'], false, $sent);
    }

    /**
     * The checkout shows these in its own words at the screen; a caller here
     * has no screen, and "unpricedLine" tells nobody on the phone what to do.
     */
    private static function problem(CheckoutProblem $problem): string
    {
        return match ($problem) {
            CheckoutProblem::BasketEmpty => 'there is nothing in the basket that can be bought',
            CheckoutProblem::UnpricedLine => 'a product has no price in this currency',
            CheckoutProblem::AddressIncomplete => 'the address is incomplete',
            CheckoutProblem::DeliveryCountryNotServed => 'the shop does not deliver to this country',
            CheckoutProblem::VatIdInvalid => 'the VAT ID is not valid',
            CheckoutProblem::VatServiceUnavailable => 'the VAT ID could not be checked',
            CheckoutProblem::NoShippingMethod => 'no shipping method is chosen',
            CheckoutProblem::ShippingMethodGone => 'the chosen shipping method is not available for this order',
            CheckoutProblem::NoPaymentMethod => 'no payment method is chosen',
            CheckoutProblem::PaymentMethodGone => 'the chosen payment method is not available for this order',
            CheckoutProblem::AgeNotVerifiable, CheckoutProblem::DateOfBirthMissing, CheckoutProblem::TooYoung => 'a product has an age limit',
            CheckoutProblem::PhoneMissing => 'the shipping method needs the recipient\'s phone in the shipping address',
            CheckoutProblem::StockShort => 'more is ordered than is in stock',
            CheckoutProblem::InsertTagInAddress => 'the address contains an insert tag',
            CheckoutProblem::InsertTagInPhone => 'the phone number contains an insert tag',
        };
    }

    private function alreadyPlaced(int $orderId, int $cartId): ManualOrderPlaced
    {
        $order = $this->order($orderId);

        // A converted basket of the checkout is not ours to answer for.
        if (OrderOriginVia::Connect !== OrderOrigin::fromJson($order['origin'] ?? null)?->via) {
            throw new ManualOrderRefused(\sprintf('Basket %d is a customer\'s basket, not one of a quote. Ask for a quote first; it names the basket.', $cartId));
        }

        return new ManualOrderPlaced($orderId, (string) $order['orderNumber'], self::amount((string) $order['grandTotal'], (string) $order['currency']), (string) $order['currency'], true, false);
    }

    /**
     * @return array<string, mixed>
     */
    private function order(int $orderId): array
    {
        $order = $this->connection->fetchAssociative('SELECT * FROM tl_consho_order WHERE id = ?', [$orderId]);

        if (false === $order) {
            throw new ManualOrderRefused(\sprintf('Order %d is gone.', $orderId));
        }

        return $order;
    }

    private function refuseWhatThePhoneCannotDo(CheckoutState $state): void
    {
        foreach ($state->cart->lines as $line) {
            if (ProductKind::Voucher === $line->kind) {
                throw new ManualOrderRefused('Vouchers cannot be ordered by phone. The customer buys them in the shop.');
            }
        }

        if ($state->hasDigitalLines) {
            throw new ManualOrderRefused('Digital content cannot be ordered by phone: the right of withdrawal lapses only with the customer\'s own consent, given in the shop.');
        }

        if ($state->minimumAge > 0) {
            throw new ManualOrderRefused(\sprintf('A product has an age limit of %d. Its buyer confirms the date of birth in the shop.', $state->minimumAge));
        }

        $blocking = array_values(array_filter($state->problems, static fn ($problem): bool => $problem->blocks()));

        if ([] !== $blocking) {
            $names = implode('; ', array_map(self::problem(...), $blocking));
            $hint = [];

            if (null === $state->shipping && $state->needsShipping) {
                $hint[] = 'shipping methods: '.self::sentence(self::options($state->shippingOptions));
            }

            if (null === $state->payment) {
                $hint[] = 'payment methods: '.self::sentence(self::options($state->paymentOptions));
            }

            throw new ManualOrderRefused(\sprintf('The order cannot be placed: %s.%s', $names, [] === $hint ? '' : ' Available '.implode('; ', $hint).'.'));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function shop(int $shopId): array
    {
        $shop = $this->connection->fetchAssociative('SELECT * FROM tl_consho_shop WHERE id = ?', [$shopId]);

        if (false === $shop) {
            $known = $this->connection->fetchAllKeyValue('SELECT id, title FROM tl_consho_shop ORDER BY id');
            $list = implode(', ', array_map(static fn ($id, $title): string => \sprintf('%d (%s)', $id, $title), array_keys($known), $known));

            throw new ManualOrderRefused(\sprintf('There is no shop %d. Shops: %s.', $shopId, '' === $list ? 'none' : $list));
        }

        if (!(bool) $shop['guestCheckout']) {
            throw new ManualOrderRefused(\sprintf('Shop %d takes no orders without an account (guest checkout is off), so none by phone either.', $shopId));
        }

        return $shop;
    }

    private function language(int $shopId, string $language): string
    {
        $language = strtolower(trim($language));

        if (null === $this->links->rootWithOrderPage($shopId, $language)) {
            throw new ManualOrderRefused(\sprintf('Shop %d has no start point with an order page in "%s". Languages: %s.', $shopId, $language, implode(', ', $this->languages->of($shopId)) ?: 'none'));
        }

        return $language;
    }

    private function currency(int $shopId, string $currency): string
    {
        $accepted = $this->currencies->of($shopId);
        $currency = strtoupper(trim($currency));

        if ('' === $currency && [] !== $accepted) {
            return $accepted[0];
        }

        if (!\in_array($currency, $accepted, true)) {
            throw new ManualOrderRefused(\sprintf('Shop %d does not take "%s". Currencies: %s.', $shopId, $currency, implode(', ', $accepted) ?: 'none'));
        }

        return $currency;
    }

    private function stateOf(int $cartId, array $shop, string $currency, string $language, string $fallback, int $now): CheckoutState
    {
        $shopId = (int) $shop['id'];
        $items = $this->carts->itemsOf($cartId);
        $audience = $this->audiences->forShop($shopId);

        return $this->calculator->calculate(
            $shopId,
            $items,
            $currency,
            (string) $shop['country'],
            self::deliveryCountries($shop['deliveryCountries'] ?? null),
            $audience->groups,
            $this->carts->checkoutDataOf($cartId),
            $now,
            $this->ageLimits->of(array_map(static fn (CartItemRow $item): int => $item->articleId, $items)),
            MethodSettings::selectedIds($shop['ageVerifiedGroups'] ?? null),
            $language,
            $fallback,
            (string) ($shop['vatId'] ?? ''),
            $audience->showsNet,
            taxAtDestination: (bool) ($shop['taxAtDestination'] ?? false),
        );
    }

    /**
     * The payment methods the calculator offers that an order taken by phone
     * can use (PAYMENT_TYPES). A chosen method outside them is refused here.
     *
     * @return list<array{id: int, title: string}>
     */
    private function paymentOptions(int $shopId, CheckoutState $state, string $language, string $fallback): array
    {
        $types = [];

        foreach ($this->paymentMethods->forShop($shopId, $language, $fallback) as $method) {
            $types[$method->id] = $method->type;
        }

        $usable = array_values(array_filter(
            self::options($state->paymentOptions),
            static fn (array $option): bool => \in_array($types[$option['id']] ?? '', self::PAYMENT_TYPES, true),
        ));

        if (null !== $state->payment && !\in_array($types[$state->payment->id] ?? '', self::PAYMENT_TYPES, true)) {
            throw new ManualOrderRefused(\sprintf('"%s" pays through a provider, and nobody is at the screen to be sent there. Payment methods: %s.', $state->payment->title, self::sentence($usable)));
        }

        return $usable;
    }

    /**
     * An amount as the customer is told it: in the currency's minor units.
     * decimal(10,4) columns come back as "126.0000" from MySQL and "126" from
     * SQLite; neither is what an operator reads out.
     */
    private static function amount(string $amount, string $currency): string
    {
        return (string) BigDecimal::of('' === $amount ? '0' : $amount)->toScale(Currencies::exists($currency) ? Currencies::getFractionDigits($currency) : 2, RoundingMode::HalfUp);
    }

    /**
     * "2", not "2.0000" — and the same on both databases.
     */
    private static function quantity(string $quantity): string
    {
        return (string) BigDecimal::of($quantity)->strippedOfTrailingZeros();
    }

    /**
     * @param list<MethodOption> $options
     *
     * @return list<array{id: int, title: string}>
     */
    private static function options(array $options): array
    {
        return array_values(array_map(
            static fn (MethodOption $option): array => ['id' => $option->id, 'title' => $option->title],
            array_filter($options, static fn (MethodOption $option): bool => $option->available),
        ));
    }

    /**
     * @param list<array{id: int, title: string}> $options
     */
    private static function sentence(array $options): string
    {
        return [] === $options ? 'none' : implode(', ', array_map(static fn (array $option): string => \sprintf('%d (%s)', $option['id'], $option['title']), $options));
    }

    /**
     * @return list<string>
     */
    private static function deliveryCountries(mixed $stored): array
    {
        $countries = \is_string($stored) ? (unserialize($stored, ['allowed_classes' => false]) ?: []) : $stored;

        if (!\is_array($countries)) {
            return [];
        }

        return array_values(array_map(static fn (mixed $code): string => strtoupper(trim((string) $code)), $countries));
    }
}
