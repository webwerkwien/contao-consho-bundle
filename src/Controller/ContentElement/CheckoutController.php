<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Controller\ContentElement;

use Brick\Math\BigDecimal;
use Contao\ContentModel;
use Contao\CoreBundle\Controller\ContentElement\AbstractContentElementController;
use Contao\CoreBundle\DependencyInjection\Attribute\AsContentElement;
use Contao\CoreBundle\Exception\RedirectResponseException;
use Contao\CoreBundle\Exception\ResponseException;
use Contao\CoreBundle\Twig\FragmentTemplate;
use Contao\PageModel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Webwerkwien\ContaoConshoBundle\Address\Address;
use Webwerkwien\ContaoConshoBundle\Address\AddressNormalizer;
use Webwerkwien\ContaoConshoBundle\Address\PhoneNormalizer;
use Webwerkwien\ContaoConshoBundle\Address\VatIdCheckResult;
use Webwerkwien\ContaoConshoBundle\Address\VatIdStatus;
use Webwerkwien\ContaoConshoBundle\Address\VatIdValidatorInterface;
use Webwerkwien\ContaoConshoBundle\Cart\Cart;
use Webwerkwien\ContaoConshoBundle\Cart\CartAgeLimit;
use Webwerkwien\ContaoConshoBundle\Cart\CartItemRow;
use Webwerkwien\ContaoConshoBundle\Cart\CartResolver;
use Webwerkwien\ContaoConshoBundle\Cart\CartTitles;
use Webwerkwien\ContaoConshoBundle\Catalog\DurabilityLabelImages;
use Webwerkwien\ContaoConshoBundle\Cart\CartToken;
use Webwerkwien\ContaoConshoBundle\Cart\DbalCartRepository;
use Webwerkwien\ContaoConshoBundle\Cart\Discount\CartRuleExhaustedAtPurchase;
use Webwerkwien\ContaoConshoBundle\Cart\Discount\CodeStatus;
use Webwerkwien\ContaoConshoBundle\Cart\ShopPageUrls;
use Webwerkwien\ContaoConshoBundle\Checkout\BuyButtonLabel;
use Webwerkwien\ContaoConshoBundle\Checkout\CheckoutBlock;
use Webwerkwien\ContaoConshoBundle\Checkout\CheckoutCalculator;
use Webwerkwien\ContaoConshoBundle\Checkout\CheckoutFieldErrors;
use Webwerkwien\ContaoConshoBundle\Checkout\CheckoutData;
use Webwerkwien\ContaoConshoBundle\Checkout\CheckoutFingerprint;
use Webwerkwien\ContaoConshoBundle\Checkout\CheckoutProblem;
use Webwerkwien\ContaoConshoBundle\Checkout\CheckoutReadiness;
use Webwerkwien\ContaoConshoBundle\Checkout\CheckoutState;
use Webwerkwien\ContaoConshoBundle\Checkout\DbalLegalTextSource;
use Webwerkwien\ContaoConshoBundle\Checkout\LegalText;
use Webwerkwien\ContaoConshoBundle\Checkout\MemberCheckoutDefaults;
use Webwerkwien\ContaoConshoBundle\Checkout\MethodOption;
use Webwerkwien\ContaoConshoBundle\Checkout\MethodSettings;
use Webwerkwien\ContaoConshoBundle\Checkout\PurchaseProblem;
use Webwerkwien\ContaoConshoBundle\Customer\CustomerType;
use Webwerkwien\ContaoConshoBundle\Config\ConfigurationFinding;
use Webwerkwien\ContaoConshoBundle\Customer\MemberVatId;
use Webwerkwien\ContaoConshoBundle\Order\BasketGoneAtPurchase;
use Webwerkwien\ContaoConshoBundle\Order\LegalTextGoneAtPurchase;
use Webwerkwien\ContaoConshoBundle\Order\NumberRangeNotConfigured;
use Webwerkwien\ContaoConshoBundle\Order\PaymentMethodGoneAtPurchase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentStarter;
use Webwerkwien\ContaoConshoBundle\Payment\PaymentStartOutcome;
use Webwerkwien\ContaoConshoBundle\Payment\ProviderRedirect;
use Webwerkwien\ContaoConshoBundle\Order\ProductGoneFromCatalogue;
use Webwerkwien\ContaoConshoBundle\Order\StockShortAtPurchase;
use Webwerkwien\ContaoConshoBundle\Digital\DigitalRelease;
use Webwerkwien\ContaoConshoBundle\Notification\OrderConfirmationInterface;
use Webwerkwien\ContaoConshoBundle\Order\PurchaseHandlerInterface;
use Webwerkwien\ContaoConshoBundle\Order\TotalDisagreesWithCheckout;
use Webwerkwien\ContaoConshoBundle\Pricing\MoneyFormatter;
use Webwerkwien\ContaoConshoBundle\Pricing\PriceAudienceResolver;
use Webwerkwien\ContaoConshoBundle\Pricing\PriceNotFound;
use Webwerkwien\ContaoConshoBundle\Security\InsertTagGuard;
use Webwerkwien\ContaoConshoBundle\Shipping\ShippingCountryCoverage;
use Webwerkwien\ContaoConshoBundle\Shop\ShopResolver;
use Webwerkwien\ContaoConshoBundle\Subscription\SubscriptionLineTerms;
use Webwerkwien\ContaoConshoBundle\Subscription\SubscriptionRenewal;
use Webwerkwien\ContaoConshoBundle\Subscription\SubscriptionRenewalRefused;
use Webwerkwien\ContaoConshoBundle\Subscription\SubscriptionRuleGoneAtPurchase;
use Webwerkwien\ContaoConshoBundle\Subscription\SubscriptionWithoutAccount;
use Webwerkwien\ContaoConshoBundle\Tax\CountryProvider;
use Webwerkwien\ContaoConshoBundle\Tax\TaxPlace;
use Webwerkwien\ContaoConshoBundle\Translation\ShopLanguages;
use Webwerkwien\ContaoConshoBundle\Voucher\VoucherChangedAtPurchase;
use Webwerkwien\ContaoConshoBundle\Tax\NotTaxableArticles;

/**
 * The checkout (C13): four fixed building blocks over one to four steps, the
 * step in the address.
 *
 * ── Why the step is in the address and not in the session ─────────────────
 *
 * The same reason CheckoutData lives on the basket row (C9): a session makes
 * every further page private for this visitor. `?consho_step=` costs nothing,
 * survives a reload, can be linked, and the back button does what it looks
 * like it does. It is also the only way the step could work without
 * JavaScript, which 15.5 requires.
 *
 * ── Every submit is POST then redirect ────────────────────────────────────
 *
 * A step saves and answers 303, never renders the next step directly. Reload
 * after an address then re-renders, it does not re-submit; and the address bar
 * matches what is on the screen, which it would not after a render-on-POST.
 *
 * ── The only side effect in the whole checkout ────────────────────────────
 *
 * The VIES call, and it happens HERE, in the address submit, never in the
 * calculator. A calculation runs on every page view and has to be repeatable;
 * a request to the EU is neither free nor reliable enough for that.
 */
#[AsContentElement(type: 'consho_checkout', category: 'consho')]
class CheckoutController extends AbstractContentElementController
{
    /**
     * The address fields a form may set. Not `country` alone: everything here
     * is read through this list, so a field nobody listed cannot be smuggled
     * in by name.
     *
     * No salutation: nothing needs it — invoice, order and mails address the
     * customer by name — and a field nobody needs is one more in the way of
     * buying. Consho keeps none, neither on the address nor on the order.
     */
    /**
     * Set on the redirect back to a submitted step that has problems: only
     * then do its fields show their messages (fieldErrors()).
     */
    public const FIELD_ERRORS_PARAM = 'consho_check';

    private const ADDRESS_FIELDS = [
        'company', 'firstname', 'lastname',
        'street', 'postal', 'city', 'state', 'country', 'phone', 'email',
    ];

    /**
     * The delivery address asks only for what the order keeps of it
     * (OrderFactory::frozenAddresses). It used to repeat every billing field,
     * and the e-mail and phone typed there went nowhere, so they went in
     * C-10. The
     * contact details of the order are the billing address's. A recipient's
     * phone for the carrier is block E, with the carrier that needs it.
     */
    private const SHIPPING_FIELDS = [
        'company', 'firstname', 'lastname',
        'street', 'postal', 'city', 'state', 'country',
    ];

    public function __construct(
        private readonly CartResolver $carts,
        private readonly DbalCartRepository $repository,
        private readonly CheckoutCalculator $calculator,
        private readonly ShopResolver $shops,
        private readonly ShopLanguages $languages,
        private readonly PriceAudienceResolver $audiences,
        private readonly CartAgeLimit $ageLimits,
        private readonly MoneyFormatter $money,
        private readonly AddressNormalizer $addresses,
        private readonly CountryProvider $countries,
        private readonly VatIdValidatorInterface $vatIds,
        private readonly CheckoutReadiness $readiness,
        private readonly DbalLegalTextSource $legalTexts,
        private readonly CheckoutFingerprint $fingerprints,
        private readonly ShopPageUrls $pageUrls,
        private readonly CartTitles $titles,
        private readonly PurchaseHandlerInterface $orders,
        private readonly MemberCheckoutDefaults $memberDefaults,
        private readonly OrderConfirmationInterface $confirmations,
        private readonly PaymentStarter $payments,
        private readonly ProviderRedirect $provider,
        #[Autowire(service: 'monolog.logger.contao.error')]
        private readonly LoggerInterface $logger = new NullLogger(),
        // Optional for the tests that build the controller by hand (E-5).
        private readonly ShippingCountryCoverage|null $shippingCountries = null,
        private readonly PhoneNormalizer $phones = new PhoneNormalizer(),
        // Optional for the tests that build the controller by hand (F-4).
        private readonly DigitalRelease|null $releases = null,
        // The conditions of a subscription line on the review (Abo-2, A10).
        private readonly SubscriptionLineTerms|null $lineTerms = null,
        // "Lizenz verlängern" (Abo-7b, P70): asked before the button.
        private readonly SubscriptionRenewal|null $renewals = null,
        // WG-7: the total of an order of vouchers only carries no
        // "inkl. USt." label.
        private readonly NotTaxableArticles|null $notTaxable = null,
        // Block GARAN: the label before the button. Optional like the above.
        private readonly DurabilityLabelImages|null $durability = null,
        // The VIES result kept on the member, reused for the same VAT ID.
        private readonly MemberVatId|null $memberVatIds = null,
        private readonly InsertTagGuard $insertTags = new InsertTagGuard(),
    ) {
    }

    /**
     * Which step this request is on, 1-based and clamped into range.
     *
     * @internal public for the test only
     */
    public static function stepOf(Request $request, int $count): int
    {
        $step = (int) $request->query->getString('consho_step', '1');

        return max(1, min($count, $step));
    }

    protected function getResponse(FragmentTemplate $template, ContentModel $model, Request $request): Response
    {
        $page = $request->attributes->get('pageModel');
        $shop = $page instanceof PageModel ? $this->shops->resolveForPage($page) : null;
        $currency = $page instanceof PageModel ? $this->shops->currencyOfPage($page) : '';

        if (!$page instanceof PageModel || null === $shop || '' === $currency) {
            // No shop on this site, or no currency on this start point — the
            // same guard, and the same reasons, as the basket element.
            return new Response('');
        }

        $shopId = (int) $shop->id;
        $fallback = $this->languages->fallbackOf($shopId);
        $language = (string) $page->language;

        if ('' === $language) {
            $language = $fallback;
        }

        /*
         * The readiness check (11.2), BEFORE anything else happens — not at
         * the buy click. Refusing an order after the visitor typed an address,
         * chose a method and read the legal texts is the expensive way to say
         * the same thing.
         *
         * The blockers themselves are not shown: they are the operator's
         * business, and naming a missing payment method to a customer helps
         * nobody. The back end has had them as warnings all along.
         */
        $blockers = $this->readiness->blockers($shopId);

        if ([] !== $blockers) {
            $template->set('blockers', array_map(static fn (ConfigurationFinding $f): string => $f->value, $blockers));

            $response = $template->getResponse();
            $response->setPrivate();
            $response->headers->addCacheControlDirective('no-store');

            return $response;
        }

        $cart = $this->carts->resolve($request, $shopId);
        $steps = CheckoutBlock::steps((int) ($model->conshoSteps ?? 3));

        /*
         * C14: with guest orders switched off at the shop, signing in is all
         * that is left. That is a BLOCK, not a hint — it once was a mere template
         * flag while the address form beside it kept taking input. The sign-in
         * element is Contao's own and stands on the same page.
         */
        // CartResolver already answers "who is this", with the same rule as
        // the cart — a second source for it would be one more place where the
        // answer can drift apart.
        /*
         * P12 (Abo-2; A10, F9): a subscription needs an account, whatever the
         * shop says about guests — it runs on, and "Meine Abos" is where it is
         * changed and cancelled. The same lock as C14, over the stored lines:
         * an unpriced subscription line still is one.
         */
        $hasSubscription = null !== $cart && [] !== array_filter(
            $this->repository->itemsOf($cart->id),
            static fn (CartItemRow $item): bool => $item->subscriptionRule > 0,
        );
        $guestsWelcome = ((bool) $shop->guestCheckout && !$hasSubscription) || $this->carts->memberId() > 0;

        if (!$guestsWelcome) {
            $template->set('login_required', true);
            // Why, in the visitor's words (Abo-2): "this shop
            // requires an account" is untrue in a shop that welcomes guests —
            // there it is the subscription that asks for one.
            $template->set('login_reason', (bool) $shop->guestCheckout ? 'subscription' : 'shop');
            // The shop's login page with the way back here, where set; the
            // operator may also have put the login module on this page. The
            // way back is the address the installation generates for this
            // page, not the request's: the URL gets signed, and a host header
            // the visitor sent would otherwise become a redirect the login
            // module trusts. The step is dropped; the checkout starts anew.
            $template->set('login_url', $this->pageUrls->loginOfPage($page, $this->pageUrls->ofPageId((int) $page->id) ?? ''));

            $response = $template->getResponse();
            $response->setPrivate();
            $response->headers->addCacheControlDirective('no-store');

            return $response;
        }

        /*
         * "Lizenz verlängern" (Abo-7b, P70): a renewal line that has stopped
         * being one — renewed in another basket meanwhile, an invoice fallen
         * overdue, a resting licence. Said before the address form, like the
         * account; the purchase refuses it again under its transaction
         * (SubscriptionRecorder). The customer removes the line on the basket
         * page; the sentence says so.
         */
        $refused = null === $cart || null === $this->renewals ? '' : $this->refusedRenewal($cart->id, $this->carts->memberId(), $shopId);

        if ('' !== $refused) {
            $template->set('renewal_refused', $refused);

            $response = $template->getResponse();
            $response->setPrivate();
            $response->headers->addCacheControlDirective('no-store');

            return $response;
        }

        /*
         * The buy click (7.3, step 1). Its own branch, because it is the only
         * submit that does not save anything: it checks, and then either
         * orders (C-7) or sends the visitor back with a reason.
         */
        /*
         * 🔴 **The LATE double click** (F2; F5 was the attempt).
         *
         * OrderPlacer catches the second request that still waited at the row lock
         * BEFORE the commit: it finds `converted` and gets the same order. Whoever
         * arrives only AFTERWARDS — back in the browser, the form sent again — does
         * not get that far: markConverted() sets `tokenHash` to NULL and the state to
         * `converted`, and CartResolver only looks for `open`. The condition below is
         * then false, and the checkout renders with an empty basket.
         *
         * Nothing is ordered twice, but "Ihr Warenkorb ist leer" is the wrong answer
         * for someone who has just bought. The notice travels in the address, like
         * the refusals: POST → redirect → GET, so that a reload does not land here
         * again.
         *
         * The basket itself is not touched. Keeping it findable would mean saving the
         * hash into a column of its own and letting the basket cookie point at an old
         * order for good.
         */
        if (
            null === $cart
            && $request->isMethod('POST')
            && CheckoutBlock::Review->value === $request->request->getString('consho_checkout_block')
        ) {
            throw new RedirectResponseException(
                (strtok($request->getUri(), '?') ?: $request->getUri()).'?consho_ordered=1',
            );
        }

        if (
            null !== $cart
            && $request->isMethod('POST')
            && CheckoutBlock::Review->value === $request->request->getString('consho_checkout_block')
        ) {
            $this->refreshStoredForReverseCharge($cart, (string) $shop->vatId, (string) $shop->country);
            $state = $this->stateOf($cart, $shop, $currency, $language, $fallback);

            $target = $this->purchase($request, $page, $cart, $shop, $state, $language, $fallback, \count($steps));
            $redirect = $target instanceof ResponseException ? $target : new RedirectResponseException($target);

            /*
             * The basket cookie goes once nothing hangs on it any more (C-12).
             *
             * Every page with a shared cache sends
             * `Vary: Cookie` (Contao's AbstractController::setCacheHeaders),
             * so a visitor carrying consho_cart is served every page freshly —
             * for the cookie's 30 days, and after the purchase too, since
             * nothing cleared it. The people who buy got the shop without its
             * cache.
             *
             * Only when no OPEN basket is left on the token: since C-3b one
             * cookie holds a basket per shop, and a purchase in one must not
             * throw away the other. The bought basket lost its hash in the
             * transaction (markConverted); a purchase that was refused kept
             * it, so this finds it and the cookie stays. The next "add to
             * basket" sets a fresh one.
             */
            $token = CartToken::fromRequest($request);

            if (null !== $token && [] === $this->repository->findAllByToken($token)) {
                $redirect->getResponse()->headers->setCookie(CartToken::clearCookie($request->isSecure()));
            }

            throw $redirect;
        }

        if (null !== $cart && $request->isMethod('POST') && '' !== $request->request->getString('consho_checkout_block')) {
            $this->apply($request, $cart, (string) $shop->vatId, (string) $shop->country);

            // POST/redirect/GET, and the target is decided AFTER saving — the
            // freshly calculated state may well send the visitor back rather
            // than on (C2, C13).
            $redirect = new RedirectResponseException($this->nextAddress($request, $cart, $shop, $currency, $steps));

            /*
             * A guest's address goes in under a token nobody else can know
             * (DbalCartRepository::rotateToken()): a basket found under a
             * token someone planted in the browser would otherwise show them
             * everything typed here.
             */
            if (0 === $cart->memberId && \in_array(CheckoutBlock::Address, self::postedBlocks($request), true)) {
                $token = $this->repository->rotateToken(CartToken::fromRequest($request));
                $redirect->getResponse()->headers->setCookie(CartToken::cookie($token, $request->isSecure(), time()));
            }

            throw $redirect;
        }

        $state = $this->stateOf($cart, $shop, $currency, $language, $fallback);
        $step = self::stepOf($request, \count($steps));

        $blocks = $this->applicable($steps[$step - 1], $state);

        $template->set('blocks', array_map(static fn (CheckoutBlock $block): string => $block->value, $blocks));
        $template->set('step', $step);
        $template->set('step_count', \count($steps));
        // Absolute, as the redirects below: Contao's <base href> would send a bare "?consho_step=" to the site root.
        $template->set('step_url', strtok($request->getUri(), '?') ?: $request->getUri());

        /*
         * The names of the steps, formed from their blocks. Not from the
         * number: with three steps the third would otherwise be called
         * "Versand und Zahlung", although that is where the purchase happens.
         */
        $template->set('step_labels', array_map(
            /*
             * Over the FILTERED blocks: when shipping drops out (4.3), a step
             * would otherwise still be called "Versand und Zahlung" although only
             * payment is left there. In C this cannot be reached — everything
             * ships —, in Block F it can.
             */
            fn (array $blocks): string => CheckoutBlock::labelOf($this->applicable($blocks, $state)),
            $steps,
        ));
        $template->set('state', $state);
        $template->set('checkout', $state->data);
        $template->set('address_fields', self::ADDRESS_FIELDS);
        $template->set('shipping_fields', self::SHIPPING_FIELDS);
        $template->set('guest_checkout', $guestsWelcome);
        $template->set('total', $this->money->format($state->grossTotal, $state->currency, $language));
        $template->set('net_total', $this->money->format($state->netTotal, $state->currency, $language));
        // Everything not taxable, and no tax from shipping or a fee either.
        $template->set('untaxed', $state->netTotal === $state->grossTotal && ($this->notTaxable?->all(array_map(static fn ($line): int => $line->articleId, $state->cart->lines)) ?? false));
        $template->set('problems', array_map(static fn ($problem): string => $problem->value, $state->problems));
        $template->set('field_errors', $this->fieldErrors($request, $state, $blocks));
        $template->set('blocked_at', $state->blockedAt()?->value);
        $template->set('is_ready', $state->isReady());
        // Delivery: only where a shipping method goes (E-5). Billing: the
        // shop's list as before — the calculator checks the DELIVERY country,
        // and a German invoice to an Austrian parcel is an ordinary case
        // (E).
        $template->set('countries', $this->countriesFor($shop, $language));
        $template->set('billing_countries', $this->countriesFor($shop, $language, false));

        /*
         * The button solution (§ 8 FAGG, § 312j BGB) and what belongs beside
         * it. The legal texts are read for every step, not only the last one:
         * they are cheap, and the step a visitor is on is not the template's
         * only decision about them.
         */
        $root = $this->shops->rootOf($page);

        $template->set('legal_texts', $this->legalLinks($root));
        $template->set('privacy_url', $this->pageUrls->privacyOfPage($page));
        // The guarantee notice is owed to consumers only (§ 1 Abs 1 FAGG):
        // no link in a shop selling to businesses only, even where a page is set.
        $template->set('warranty_url', CustomerType::Business === CustomerType::of($shop->customerType) ? null : $this->pageUrls->warrantyOfPage($page));
        $template->set('terms_required', (bool) $shop->termsRequired);
        $template->set('digital_consent', $this->asksDigitalConsent($shop, $state));
        // Which sentences the box carries (Abo-2, P14): content, service, or both.
        $template->set('digital_consent_kinds', $this->asksDigitalConsent($shop, $state) ? $state->withdrawalKinds : []);
        /*
         * A renewal in the basket (Abo-7b), and the checkout says so: without
         * the consent the
         * licence moves over only after the withdrawal period — if the old
         * subscription ends before, there is none until then. Said beside the
         * box, only where the box is asked.
         */
        $template->set('renewal_consent_hint', $this->asksDigitalConsent($shop, $state) && [] !== array_filter($state->cart->lines, static fn ($line): bool => $line->renews > 0));
        $template->set('buy_label', BuyButtonLabel::stored($shop->buyButtonLabel ?? null)->translationKey());
        $template->set('fingerprint', $this->fingerprints->of($state, $this->legalChecksums($root)));
        $template->set('review_lines', $this->reviewLines(
            $state,
            $language,
            $fallback,
            // The country the lines are taxed in, as the calculator reads it:
            // the delivery country, the shop's until one is given.
            '' !== $state->data->deliveryCountry() ? $state->data->deliveryCountry() : (string) $shop->country,
            $this->audiences->forShop((int) $shop->id)->groups,
            $this->audiences->forShop((int) $shop->id)->showsNet,
        ));
        // The lines above are net (P75) — said at each, as product page and
        // basket do (Abo-Nachlese). Not under reverse charge: no
        // VAT comes on top there.
        $template->set('review_net', $this->audiences->forShop((int) $shop->id)->showsNet && !$state->reverseCharge);
        // H: shipping,
        // payment and discount the way the goods above them read — net for
        // the net group as under reverse charge. Until then a net customer
        // read −1,60 in the basket and −1,92 on this page.
        $shownNet = $state->reverseCharge || $this->audiences->forShop((int) $shop->id)->showsNet;
        // The amount beside each option where there is one — the cash on
        // delivery fee must not first show up on the review page.
        $template->set('option_amounts', [
            'shipping' => $this->optionAmounts($state->shippingOptions, $state, $language, $shownNet),
            'payment' => $this->optionAmounts($state->paymentOptions, $state, $language, $shownNet),
        ]);
        $template->set('review_shipping', $this->methodLine($state->needsShipping ? $state->shipping : null, $state, $language, $shownNet));
        $template->set('review_payment', $this->methodLine($state->payment, $state, $language, $shownNet));
        $template->set('review_discount', $this->discountLine($state, $language, $shownNet));
        /*
         * Block Wertgutscheine (WG-5, E3): what each voucher takes off the
         * total, and what is left to pay — below the total, as payments
         * are, not as a discount. Changed in the basket, where they were
         * typed.
         */
        $template->set('review_vouchers', array_map(fn ($voucher): array => [
            'code' => $voucher->masked(),
            'status' => $voucher->status->value,
            'balance' => $this->money->format($voucher->balance, $state->currency, $language),
            'amount' => $this->money->format((string) BigDecimal::of($voucher->applied)->negated(), $state->currency, $language),
            'after' => $this->money->format($voucher->after, $state->currency, $language),
            'pays' => BigDecimal::of($voucher->applied)->isPositive(),
        ], $state->vouchers));
        $template->set('payable', $this->money->format($state->toPay(), $state->currency, $language));
        $template->set('cart_url', $this->pageUrls->ofPage($page));
        // The typed code for the message beside it (block H, H-4).
        $template->set('discount_code', null === $cart ? '' : $this->repository->discountCodeOf($cart->id));
        $template->set('purchase_problem', PurchaseProblem::tryFrom(
            $request->query->getString('consho_purchase'),
        )?->value);

        /*
         * F2: the late double click, passed on from above. Not a case of
         * PurchaseProblem — that one says why NO order was placed, and here
         * an order was placed. The template shows the sentence where
         * "Ihr Warenkorb ist leer" would otherwise stand.
         */
        $template->set('already_ordered', '1' === $request->query->getString('consho_ordered'));

        // As a flag rather than letting the template reach for the enum case
        // through constant(): a template that names a PHP class by string is
        // one rename away from silently rendering nothing.
        $template->set('vat_unavailable', $state->has(CheckoutProblem::VatServiceUnavailable));

        /*
         * Private, and not because of a cookie: this page shows one visitor's
         * address and basket. Same as the basket element — it is not an ESI
         * fragment, so this travels up to the page through
         * SubrequestCacheSubscriber, which is the point.
         */
        $response = $template->getResponse();
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    /**
     * The blocks of a step that apply to THIS cart: without anything to
     * ship, "Versand" drops out (4.3).
     *
     * @param list<CheckoutBlock> $blocks
     *
     * @return list<CheckoutBlock>
     */
    private function applicable(array $blocks, CheckoutState $state): array
    {
        return array_values(array_filter(
            $blocks,
            static fn (CheckoutBlock $block): bool => CheckoutBlock::Shipping !== $block || $state->needsShipping,
        ));
    }

    /**
     * Saves one block's submit. Nothing here decides where to go next — that
     * is the freshly calculated state's business, one method down.
     */
    /**
     * The method, and the recipient's phone where the form asked for it (E-6,
     * V6): normalised like the billing phone, to the delivery country. A form
     * without the field leaves a stored phone alone — it is kept only on an
     * order whose carrier needs it (PurchaseHandler).
     */
    /**
     * Whether the buyer counts as a business (F-3): a net price group of the
     * shop or a verified VAT ID — not the net display itself, which a shop
     * for businesses only gives a guest as well. Both are the shop's own evidence; a company name typed into the
     * address is not.
     *
     * Treating a consumer as a business would skip a consent they are owed;
     * the reverse only asks a business for a tick it may leave empty — and
     * then waits for a period it does not have. The first is the error to
     * avoid, so anything short of that evidence is a consumer.
     */
    private function isBusiness(object $shop, CheckoutState $state): bool
    {
        return $this->audiences->forShop((int) $shop->id)->netPriceGroup || $state->data->hasVerifiedVatId();
    }

    /**
     * The consent box: digital lines, and a consumer (F-3, F15).
     */
    private function asksDigitalConsent(object $shop, CheckoutState $state): bool
    {
        return $state->hasDigitalLines && !$this->isBusiness($shop, $state);
    }

    private function applyShipping(Request $request, CheckoutData $data): CheckoutData
    {
        /*
         * Only what came along: with one form per step a click may carry the
         * shipping block without a choice in it — no radio ticked, or the
         * ticked one disabled since (a browser does not send those). That is
         * no decision to drop the stored method; the calculator says whether
         * it still holds.
         */
        if ($request->request->has('consho_shipping_method')) {
            $data = $data->withShippingMethod((int) $request->request->getString('consho_shipping_method'));
        }

        // Shown only where the method asks (AgeGate::asksDateOfBirth()). A
        // date that is no calendar date is kept as none, and the age check
        // then says so instead of reading it as some other day.
        if ($request->request->has('consho_date_of_birth')) {
            $data = $data->withDateOfBirth(self::dateOf($request->request->getString('consho_date_of_birth')));
        }

        if (!$request->request->has('consho_shipping_phone')) {
            return $data;
        }

        $phone = mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $request->request->getString('consho_shipping_phone'))), 0, 64);

        // As typed, like an address with an insert tag (addressOf()).
        if (InsertTagGuard::contains($phone)) {
            return $data->withShippingPhone($phone);
        }

        return $data->withShippingPhone('' === $phone ? '' : $this->phones->normalize($phone, $data->deliveryCountry()));
    }

    /**
     * `YYYY-MM-DD` as a date field sends it, and a real day of the calendar —
     * "2008-02-30" is no birthday, though DateTimeImmutable would roll it over.
     */
    private static function dateOf(string $value): string
    {
        $value = trim($value);

        if (1 !== preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $match) || !checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
            return '';
        }

        return $value;
    }

    /**
     * The blocks a form carries: one form per step, so "address",
     * "shipping,payment" or all three. In the fixed order of CheckoutBlock,
     * whatever order was posted — the shipping phone is normalised for the
     * delivery country, so the address goes first. Each block once; the
     * review never, it has a form of its own; unknown names are a form nobody
     * built and drop out.
     *
     * @return list<CheckoutBlock>
     */
    private static function postedBlocks(Request $request): array
    {
        $posted = array_map('trim', explode(',', $request->request->getString('consho_checkout_block')));

        return array_values(array_filter(
            [CheckoutBlock::Address, CheckoutBlock::Shipping, CheckoutBlock::Payment],
            static fn (CheckoutBlock $block): bool => \in_array($block->value, $posted, true),
        ));
    }

    private function apply(Request $request, Cart $cart, string $shopVatId, string $shopCountry): void
    {
        $data = $this->repository->checkoutDataOf($cart->id);

        // Logged here, where it is typed; refused by the calculator, which
        // reads what is stored (CheckoutProblem::InsertTagIn…).
        $this->insertTags->refuses('checkout', $request->request->all());

        foreach (self::postedBlocks($request) as $block) {
            $data = match ($block) {
                CheckoutBlock::Address => $this->applyAddress($request, $data, $shopVatId, $shopCountry),
                CheckoutBlock::Shipping => $this->applyShipping($request, $data),
                // As the shipping method: only a sent choice replaces the stored one.
                CheckoutBlock::Payment => $request->request->has('consho_payment_method')
                    ? $data->withPaymentMethod((int) $request->request->getString('consho_payment_method'))
                    : $data,
                // Never listed by postedBlocks(): the review buys (C-6).
                CheckoutBlock::Review => $data,
            };
        }

        $data = $this->refreshedForReverseCharge($data, $shopVatId, $shopCountry);

        $this->repository->saveCheckoutData($cart->id, $data, time());
    }

    private function applyAddress(Request $request, CheckoutData $data, string $shopVatId, string $shopCountry): CheckoutData
    {
        $separate = '' !== $request->request->getString('consho_separate_shipping');

        $data = $data
            ->withBilling($this->addressOf($request, 'billing'))
            ->withShipping($separate ? $this->addressOf($request, 'shipping') : new Address(), $separate)
            // Upper case and without the spaces a letterhead puts in —
            // ViesVatIdValidator::parse() accepts both, but the stored value
            // is what withVatId() compares against to decide whether an
            // earlier verdict still belongs to it.
            ->withVatId(strtoupper((string) preg_replace('/[\s-]+/u', '', $request->request->getString('consho_vat_id'))))
        ;

        /*
         * Checked when there is an ID and no verdict for it — withVatId()
         * dropped any verdict belonging to a different number, so an unchanged
         * address costs nothing. "Check again" (C15) forces one by clearing
         * the verdict first; that is the button for an unreachable VIES.
         */
        $recheck = '' !== $request->request->getString('consho_recheck_vat');

        if ($recheck) {
            $data = $data->withVatCheck(null);
        }

        // An ID with an insert tag is refused anyway; VIES is not asked.
        if ('' !== $data->vatId && null === $data->vatCheck && !InsertTagGuard::contains($data->vatId)) {
            $data = $data->withVatCheck($this->checkVatId($data, $shopVatId, $shopCountry, $recheck));
        }

        return $data;
    }

    /**
     * A member's own VAT ID goes through the result kept on the member: it
     * holds twelve months, or only from today where the order would be free
     * of tax by reverse charge (MemberVatId). A fresh query is written back
     * to the member — that is how the yearly check happens. Never a group:
     * a VAT ID typed here belongs to the order, and groups come only where
     * the member's own is set (MemberVatIdUpdate).
     *
     * Any other VAT ID, and every guest, is asked as before.
     */
    private function checkVatId(CheckoutData $data, string $shopVatId, string $shopCountry, bool $recheck): VatIdCheckResult
    {
        $memberId = $this->carts->memberId();
        $requester = '' === $shopVatId ? null : $shopVatId;

        if ($memberId < 1 || null === $this->memberVatIds || !$this->memberVatIds->hasVatId($memberId, $data->vatId)) {
            return $this->vatIds->check($data->vatId, $requester);
        }

        if ($recheck) {
            $result = $this->vatIds->check($data->vatId, $requester);
            $this->memberVatIds->record($memberId, $data->vatId, $shopVatId, $result);

            return $result;
        }

        return $this->memberVatIds->ensure($memberId, $shopVatId, self::crossBorder($data, $shopVatId, $shopCountry), time())
            ?? $this->vatIds->check($data->vatId, $requester);
    }

    /**
     * Whether reverse charge is in reach — as appliesReverseCharge() has it,
     * short of the verdict itself.
     */
    private static function crossBorder(CheckoutData $data, string $shopVatId, string $shopCountry): bool
    {
        return '' !== trim($shopVatId)
            && TaxPlace::reverseChargeReach($data->vatId, $data->billing->country, $data->deliveryCountry(), $shopCountry);
    }

    /**
     * A valid verdict from an earlier day does not carry reverse charge: the
     * order is free of tax on the VAT ID as it stands on the day of the
     * purchase (MemberVatId). The checkout data keeps a verdict while the ID
     * is unchanged — a basket left overnight, or a delivery address switched
     * abroad the next day, would otherwise buy on yesterday's check.
     *
     * Asked again on a submission only, never on display. Where the new
     * answer changes the amounts, the fingerprint of the review no longer
     * matches and the buy click goes back to it.
     */
    private function refreshedForReverseCharge(CheckoutData $data, string $shopVatId, string $shopCountry): CheckoutData
    {
        $check = $data->vatCheck;

        if (
            '' === $data->vatId
            || null === $check
            || VatIdStatus::Valid !== $check->status
            || !self::crossBorder($data, $shopVatId, $shopCountry)
            || MemberVatId::holds($check, true, time())
        ) {
            return $data;
        }

        return $data->withVatCheck($this->checkVatId($data, $shopVatId, $shopCountry, false));
    }

    private function refreshStoredForReverseCharge(Cart $cart, string $shopVatId, string $shopCountry): void
    {
        $data = $this->repository->checkoutDataOf($cart->id);
        $refreshed = $this->refreshedForReverseCharge($data, $shopVatId, $shopCountry);

        if ($refreshed !== $data) {
            $this->repository->saveCheckoutData($cart->id, $refreshed, time());
        }
    }

    private function addressOf(Request $request, string $prefix): Address
    {
        $values = [];

        foreach (self::ADDRESS_FIELDS as $field) {
            $values[$field] = trim($request->request->getString($prefix.'_'.$field));
        }

        $values['country'] = strtoupper($values['country']);

        // Kept as typed: normalising would reduce a phone number with an
        // insert tag to its digits, and the tag would vanish unseen. Stored
        // like this, CheckoutProblem::InsertTagInAddress names it and holds
        // the order (InsertTagGuard).
        if ([] !== InsertTagGuard::fieldsWith($values)) {
            return new Address(...$values);
        }

        return $this->addresses->normalize(new Address(...$values));
    }

    /**
     * The "wesentliche Merkmale" § 8 Abs. 2 FAGG wants directly above the
     * button: what is being bought, how much of it, and for how much.
     *
     * Formatted here, like everywhere else in Consho — a template that formats
     * money formats it differently on the next page.
     *
     * 🔴 The quantity used to be passed
     * through raw, and `tl_consho_cart_item.quantity` is `decimal(10,4)`:
     * MySQL hands back "2.0000", so the essential details read
     * "2.0000 × Wanderstock". The basket got this right in C-3 through
     * MoneyFormatter::quantity(); this did not, while its own comment claimed
     * everything was formatted. **No test saw it** — SQLite types the column
     * as NUMERIC and returns 1 for '1.0000'.
     *
     * 🔴 And the SKU is carried, for the reason CartTitles writes down itself:
     * it hands out the MAIN product's title by design, so two variants of one
     * product read alike. C-3 solved that in the basket and this block did not
     * follow — in the one place where the law asks what is being bought.
     *
     * Net for a member of a net price group, as product page and basket show
     * them (Abo-Nachlese, P75; Abo-2: until then the review was
     * the one place a net customer read gross), marked "plus VAT" in the
     * template. Gross for everybody else. The totals right below give net and
     * — except under reverse charge — gross, which is what will be charged.
     *
     * `terms` are a subscription line's conditions (Abo-2, A10) — right above
     * the button, where § 8 FAGG wants the term. Built from the same amount
     * the line shows.
     *
     * @param list<int> $groups
     *
     * @return list<array{renews: string, title: string, sku: string, position: int, quantity: string, amount: string, terms: string|null, garan: array{years: string, info: string, src: string, width: int|null, height: int|null}|null}>
     */
    private function reviewLines(CheckoutState $state, string $language, string $fallback, string $country = '', array $groups = [], bool $showsNet = false): array
    {
        if ([] === $state->cart->lines) {
            return [];
        }

        $titles = $this->titles->of(
            array_map(static fn ($line): int => $line->articleId, $state->cart->lines),
            $language,
            $fallback,
        );

        $lines = [];
        $renewed = $this->renewals?->numbersOf(array_map(static fn ($line): int => $line->renews, $state->cart->lines)) ?? [];
        $garan = $this->durability?->of(array_map(static fn ($line): int => $line->articleId, $state->cart->lines)) ?? [];

        foreach ($state->cart->lines as $line) {
            $name = $titles[$line->articleId] ?? null;

            $lines[] = [
                // Abo-7b: which subscription a renewal line continues; ''.
                'renews' => $line->renews > 0 ? ($renewed[$line->renews] ?? '#'.$line->renews) : '',
                'title' => $name->title ?? '',
                'sku' => $name->sku ?? '',
                'position' => \count($lines) + 1,
                'quantity' => $this->money->quantity($line->quantity, $language),
                'amount' => $this->money->format($showsNet ? $line->lineNet : $line->lineGross, $state->currency, $language),
                // The same amount as beside it; under reverse charge the gross
                // IS the net (CartView::withoutTax()), so that holds too.
                // The line's own tax country (DL4, review: a service is taxed
                // in the shop's country) — the one OrderFactory freezes.
                'terms' => $this->lineTerms?->of($line->subscriptionRule, $showsNet ? $line->lineNet : $line->lineGross, $state->currency, $language),
                // Block GARAN (§ 8 Abs. 1 FAGG, Z 12a): the label before the button.
                'garan' => $garan[$line->articleId] ?? null,
            ];
        }

        return $lines;
    }

    /**
     * The number of the first subscription a renewal line can no longer
     * renew, '' when every one still can (Abo-7b, P70).
     */
    private function refusedRenewal(int $cartId, int $memberId, int $shopId): string
    {
        $renewals = array_filter($this->repository->itemsOf($cartId), static fn (CartItemRow $item): bool => $item->renews > 0);

        foreach ($renewals as $item) {
            if (!$this->renewals?->allowsPurchase($item->renews, $memberId, $shopId, $item->articleId, time())) {
                return $this->renewals?->numbersOf([$item->renews])[$item->renews] ?? '#'.$item->renews;
            }
        }

        return '';
    }

    /**
     * A chosen shipping or payment method with WHAT IT COSTS.
     *
     * 🔴 The block used to name the method and not
     * its amount. § 8 Abs. 2 FAGG points at § 4 Abs. 1 Z 4 — the total
     * including tax **and all shipping, freight and other costs** — and
     * § 312j Abs. 2 BGB says the same through Art. 246a EGBGB. A buyer saw
     * line sums, two names and a total, with the difference between them left
     * unexplained. The CHANGELOG claimed the costs were there, which made it a
     * documented hole rather than only a hole.
     *
     * A method that costs nothing says so rather than showing "€0.00": free
     * delivery is a fact about the offer, and a zero reads like a missing
     * value. A discount carries its sign already (MethodOption::$net).
     *
     * @return array{title: string, amount: string, free: bool}|null
     */
    /**
     * Formatted amounts of the options that are available and cost or save
     * something, by option id — same net/gross rule as methodLine(). A free
     * or unavailable option gets none: no "€0.00" beside it.
     *
     * @param list<MethodOption> $options
     *
     * @return array<int, string>
     */
    private function optionAmounts(array $options, CheckoutState $state, string $language, bool $net): array
    {
        $amounts = [];

        foreach ($options as $option) {
            $amount = $net ? $option->net : $option->gross;

            if ($option->available && 0 !== BigDecimal::of($amount)->compareTo(0)) {
                $amounts[$option->id] = $this->money->format($amount, $state->currency, $language);
            }
        }

        return $amounts;
    }

    /**
     * The cart rule on the review page (block H, H-4): its name, the code,
     * the amount off — the sum of the shares the totals are built from, so it
     * is the difference the buyer sees — or "free shipping"; and, where a
     * typed code does not apply here (a guest's address already used it, W5),
     * what became of it — also a minimum the basket reached and the checkout
     * does not, once the delivery country prices the goods (H):
     * never silently gone.
     *
     * @return array{title: string, code: string, amount: string, freeShipping: bool, status: string, missing: string}|null
     */
    private function discountLine(CheckoutState $state, string $language, bool $net): array|null
    {
        if (null === $state->discount && in_array($state->codeStatus, [CodeStatus::None, CodeStatus::Applied, CodeStatus::Superseded], true)) {
            return null;
        }

        $off = BigDecimal::zero();

        foreach ($state->discountShares as $share) {
            $off = $off->plus($net ? $share->net : $share->gross);
        }

        return [
            'title' => $state->discount->title ?? '',
            'code' => $state->discount->code ?? '',
            'amount' => $this->money->format((string) $off, $state->currency, $language),
            'freeShipping' => $state->discount->freeShipping ?? false,
            'status' => $state->codeStatus->value,
            'missing' => '' === $state->codeMissing ? '' : $this->money->format($state->codeMissing, $state->currency, $language),
        ];
    }

    private function methodLine(MethodOption|null $method, CheckoutState $state, string $language, bool $net): array|null
    {
        if (null === $method) {
            return null;
        }

        // Net where the goods read net — reverse charge, or the net group
        // (H) —, gross everywhere else.
        $amount = $net ? $method->net : $method->gross;

        return [
            'title' => $method->title,
            'amount' => $this->money->format($amount, $state->currency, $language),
            'free' => 0 === BigDecimal::of($amount)->compareTo(0),
        ];
    }

    /**
     * The legal texts of this site, each with the address of the page it sits
     * on, ready for the template.
     *
     * Only the headline and the address — the text itself stays behind.
     *
     * An earlier comment here claimed the text travelled along so that C-7
     * would freeze exactly what was read. It does not, and C-7 will therefore read a second time. That
     * is the honest state of it, and it is a real gap: change the terms
     * between the page being rendered and the button being pressed, and the
     * checksum still matches, because CheckoutFingerprint covers the basket
     * and not the legal texts. Closing it belongs with the freezing itself
     * (C-7), which is where both readings meet.
     *
     * @return array<string, array{headline: string, url: string|null}>
     */
    private function legalLinks(PageModel|null $root): array
    {
        if (!$root instanceof PageModel) {
            return [];
        }

        $links = [];

        foreach ($this->legalTexts->forRoot((int) $root->id) as $key => $text) {
            $links[$key] = [
                'headline' => $text->headline,
                'url' => $this->pageUrls->ofPageId($text->pageId),
            ];
        }

        return $links;
    }

    /**
     * The checksums of the legal texts, for the fingerprint (C-7, F3).
     *
     * Only the checksums, not the texts: what goes into the fingerprint has to
     * be stable and small, and `LegalText::$checksum` is already taken over
     * the RESOLVED headline and text — what the buyer actually read, not the
     * source it was written as.
     *
     * @return array<string, string> kind => checksum
     */
    private function legalChecksums(PageModel|null $root): array
    {
        if (!$root instanceof PageModel) {
            return [];
        }

        return array_map(
            static fn (LegalText $text): string => $text->checksum,
            $this->legalTexts->forRoot((int) $root->id),
        );
    }

    /**
     * The buy click: check, then say what happened (7.3, step 1).
     *
     * Four things are checked, in the order in which they get cheaper to be
     * wrong about:
     *
     * 1. the state itself — a basket that cannot be bought from never gets to
     *    the checksum;
     * 2. the terms tick box, when the shop asks for one (C18);
     * 3. the checksum, against a FRESHLY calculated state;
     * 4. — and with C-7, the transaction.
     *
     * The request token is not checked here: Contao checks it for the whole
     * request before any of this runs (10). The basket's add route is the
     * exception, and it is exempt for a reason that does not apply to a page
     * that is private and never cached.
     *
     * ── What C-7 does NOT do here ────────────────────────────────────────
     *
     * **No new basket cookie.** It was planned and turns out to be
     * unnecessary: markConverted() sets the basket's tokenHash to NULL, so the
     * next "add to basket" with the same cookie finds nothing, creates a fresh
     * basket, and the unique key it would have collided with is free. Issuing
     * a cookie as well would log the visitor out of their own basket for no
     * reason.
     *
     * **`start()` since C-11**, at the very end (see below). C-7 left it out
     * on purpose: without an order page to act on its answer, calling it
     * would have opened a provider payment nobody could return from.
     */
    private function purchase(
        Request $request,
        PageModel $page,
        Cart $cart,
        object $shop,
        CheckoutState $state,
        string $language,
        string $fallback,
        int $stepCount,
    ): ResponseException|string {
        $last = \sprintf('%s?consho_step=%d', strtok($request->getUri(), '?') ?: $request->getUri(), $stepCount);

        if (!$state->isReady()) {
            // Not a purchase problem but a checkout problem: the state knows
            // which block to go back to, and nextAddress() already does that.
            return $this->nextAddress($request, $cart, $shop, $state->currency, CheckoutBlock::steps($stepCount));
        }

        if ((bool) $shop->termsRequired && '' === $request->request->getString('consho_terms')) {
            return $last.'&consho_purchase='.PurchaseProblem::TermsNotAccepted->value;
        }

        /*
         * Read HERE, not in OrderPlacer, and that is the point of F3: the
         * checksum has to be compared against the same texts the order will
         * freeze. Reading them twice inside one request costs one query and
         * closes the window between "what the buyer read" and "what gets
         * written down".
         */
        $legalChecksums = $this->legalChecksums($this->shops->rootOf($page));

        if (!$this->fingerprints->matches($state, $request->request->getString('consho_fingerprint'), $legalChecksums)) {
            return $last.'&consho_purchase='.PurchaseProblem::ChecksumMismatch->value;
        }

        $orderPage = $this->pageUrls->orderOfPage($page);

        if (null === $orderPage) {
            /*
             * Cannot normally happen — CheckoutReadiness blocks a checkout
             * whose start point has no order page, and that runs before
             * anything on this page is rendered. It is checked anyway because
             * the alternative is placing an order the customer is then shown
             * no confirmation of.
             */
            return $last.'&consho_purchase='.PurchaseProblem::NoOrderPage->value;
        }

        /*
         * The moment of the tick, kept for the order (C18). Written here and
         * not at the tick itself: a box that was ticked and the page reloaded
         * was not agreed to at the time of THIS order.
         */
        $now = time();

        if ((bool) $shop->termsRequired) {
            /*
             * 🔴 From $state->data, NOT from the cart row again.
             *
             * Until the address prefill the two were the same thing, so
             * re-reading was free. They are not any more: stateOf() fills an
             * untouched address from the member record IN MEMORY, and nothing
             * is written on a GET. Reading the row here handed back the empty
             * address the customer never saw and never had to correct — and
             * the checksum had already agreed, because it is computed from the
             * same prefilled state on both ways.
             *
             * The result was an order with no billing address whenever a shop
             * required terms and the customer left the prefilled form alone.
             * A shop with termsRequired off never shows it.
             *
             * $state->data is exactly what the checksum confirmed. Saving it
             * writes the prefill along with the tick, which is correct: from
             * here on the address IS the customer's, not a suggestion.
             */
            $data = $state->data->withTermsAcceptedAt($now);
            $this->repository->saveCheckoutData($cart->id, $data, $now);
            $state = $state->withData($data);
        }

        /*
         * The consent to the early start of digital content (F-3, F15) — the
         * same rule as the terms: the moment of THIS click. Voluntary (F16):
         * without it nothing is refused, the digital lines wait for the end
         * of the withdrawal period instead.
         */
        if ($this->asksDigitalConsent($shop, $state) && '' !== $request->request->getString('consho_digital_consent')) {
            $data = $state->data->withDigitalConsentAt($now);
            $this->repository->saveCheckoutData($cart->id, $data, $now);
            $state = $state->withData($data);
        }

        try {
            $placed = $this->orders->place(
                $cart->id,
                (int) $page->rootId,
                (int) $shop->id,
                (string) $shop->country,
                $language,
                $fallback,
                $this->carts->memberId(),
                $this->audiences->forShop((int) $shop->id)->groups,
                $state,
                $now,
                (string) ($shop->vatId ?? ''),
                $this->isBusiness($shop, $state),
                // As the review page read the lines (review_net).
                $this->audiences->forShop((int) $shop->id)->showsNet,
            );
        } catch (ProductGoneFromCatalogue|PriceNotFound) {
            // The catalogue changed between the review step and the click.
            // Same shape as a checksum mismatch — nothing was ordered, and the
            // basket page will say which line is the problem.
            return $last.'&consho_purchase='.PurchaseProblem::ChecksumMismatch->value;
        } catch (CartRuleExhaustedAtPurchase) {
            // Block H (H-4): the last use went to someone else.
            return $last.'&consho_purchase='.PurchaseProblem::DiscountExhausted->value;
        } catch (VoucherChangedAtPurchase) {
            // E4: the transaction rolled back; the page shows the vouchers as they are now.
            return $last.'&consho_purchase='.PurchaseProblem::VoucherChanged->value;
        } catch (StockShortAtPurchase) {
            // Block G (G5): the last piece went to someone else. Nothing was
            // ordered; the basket says how many are left.
            return $last.'&consho_purchase='.PurchaseProblem::StockShort->value;
        } catch (
            PaymentMethodGoneAtPurchase
            |BasketGoneAtPurchase
            |LegalTextGoneAtPurchase
            |TotalDisagreesWithCheckout
            |NumberRangeNotConfigured
            |SubscriptionWithoutAccount
            |SubscriptionRuleGoneAtPurchase
            |SubscriptionRenewalRefused $e
        ) {
            /*
             * 🔴 Logged since C-12. The comment below promised
             * it from C-7 on and nothing wrote it: a
             * reverse charge purchase was refused, the buyer read "could not
             * be placed", and the log was empty — the cause had to be found
             * in the code.
             */
            $this->logger->error(\sprintf('Purchase refused (%s): %s', (new \ReflectionClass($e))->getShortName(), $e->getMessage()), ['exception' => $e]);

            /*
             * Eight ways the transaction refuses, one message. They differ in
             * what an OPERATOR has to do — and that is in the log with the
             * exception that carries it, not in a sentence a customer reads.
             *
             * NumberRangeNotConfigured is caught although the readiness check
             * now demands the `order` range (F4): the check runs before the
             * element renders, this runs at the click, and a range deleted in
             * between would otherwise be a 500 on a page that had already
             * promised to work.
             */
            return $last.'&consho_purchase='.PurchaseProblem::CouldNotPlace->value;
        }

        $viewUrl = \sprintf('%s?consho_order=%s', $orderPage, $placed->viewToken);

        /*
         * The confirmation (C-9), after the commit and in this request: the
         * view token exists in plaintext only here, and the mail links the
         * order page with it. Never for the double click (7.3 step 3) — that
         * request found an order already placed, and its buyer already has
         * the mail the first request sent.
         *
         * send() never throws. A mail server that is down leaves
         * confirmationSentAt empty for the back end to warn about; the buyer
         * still lands on the order page.
         */
        if ($placed->wasAlreadyPlaced) {
            return $viewUrl;
        }

        // The MAIL's token, not the redirect's (C-10): only a click that
        // came through the mail proves the address.
        $this->confirmations->send($placed->orderId, (int) $page->rootId, \sprintf('%s?consho_order=%s', $orderPage, $placed->mailToken), $now);

        /*
         * Digital lines due at once (F-4) — after the confirmation, which
         * records the consent on a durable medium before anything is supplied
         * (§ 7 Abs. 3 FAGG, § 312f Abs. 2 BGB). A failure here costs the
         * customer nothing but time: the cron releases what is due.
         */
        try {
            $this->releases?->releaseDue($placed->orderId, $now);
        } catch (\Throwable $e) {
            $this->logger->error(\sprintf('Digital lines of order %d could not be released: %s', $placed->orderId, $e->getMessage()), ['exception' => $e]);
        }

        /*
         * start() of the handler, last (7.3 step 4, C-11) — after the mail,
         * so a provider that is slow or down cannot keep the confirmation
         * from going out. Never for the double click: the first request
         * started the payment, a second attempt could take the money twice.
         *
         * `redirect` → the provider; `failed` → the order page saying so,
         * "try again" right there; `completed` → the order page as before.
         */
        $start = $this->payments->start($placed->orderId, $now);

        if (PaymentStartOutcome::Redirect === $start?->outcome) {
            return $this->provider->to($start->url, $language);
        }

        if (PaymentStartOutcome::Failed === $start?->outcome) {
            return $viewUrl.'&'.http_build_query([OrderController::NOTICE_PARAM => 'paymentFailed']);
        }

        return $viewUrl;
    }

    /**
     * Where a submit lands: back to the block a problem points at, otherwise
     * the next step — and the last step stays put, because what follows it is
     * the buy click (C-6), not another step.
     *
     * @param list<list<CheckoutBlock>> $steps
     */
    /**
     * The messages at the fields of this step (CheckoutFieldErrors), once the
     * step has been submitted and came back with problems. Before that an
     * empty address is no mistake but a form not filled in yet, and Contao's
     * own forms do not mark a field before it was sent either. Only problems
     * of the blocks shown here: a field on another step is not in the page.
     *
     * @param list<CheckoutBlock> $blocks
     *
     * @return array{fields: array<string, array{message: string, label: string|null}>, anchors: array<string, string>}
     */
    private function fieldErrors(Request $request, CheckoutState $state, array $blocks): array
    {
        if ('1' !== $request->query->getString(self::FIELD_ERRORS_PARAM)) {
            return ['fields' => [], 'anchors' => []];
        }

        return CheckoutFieldErrors::of(
            $state->data,
            array_values(array_filter($state->problems, static fn (CheckoutProblem $problem): bool => \in_array($problem->step(), $blocks, true))),
        );
    }

    private function nextAddress(Request $request, Cart $cart, object $shop, string $currency, array $steps): string
    {
        $page = $request->attributes->get('pageModel');
        $language = $page instanceof PageModel ? (string) $page->language : '';
        $shopId = (int) $shop->id;
        $fallback = $this->languages->fallbackOf($shopId);
        $state = $this->stateOf($cart, $shop, $currency, '' === $language ? $fallback : $language, $fallback);

        $current = self::stepOf($request, \count($steps));
        $target = $current;
        $blocked = $state->blockedAt();

        if (null !== $blocked) {
            foreach ($steps as $index => $blocks) {
                if (\in_array($blocked, $blocks, true)) {
                    $target = $index + 1;

                    break;
                }
            }
        } elseif ($current < \count($steps)) {
            ++$target;
        }

        $url = strtok($request->getUri(), '?');
        $address = \sprintf('%s?consho_step=%d', false === $url ? $request->getUri() : $url, $target);

        // Sent back to a step that was just submitted (or one before it): its
        // fields carry their messages now (FIELD_ERRORS_PARAM). Moving on to a
        // step not yet seen does not — nothing has been asked there.
        return null !== $blocked && $target <= $current ? $address.'&'.self::FIELD_ERRORS_PARAM.'=1' : $address;
    }

    private function stateOf(Cart|null $cart, object $shop, string $currency, string $language, string $fallback): CheckoutState
    {
        $shopId = (int) $shop->id;
        $items = null === $cart ? [] : $this->repository->itemsOf($cart->id);
        $data = null === $cart ? new CheckoutData() : $this->repository->checkoutDataOf($cart->id);

        /*
         * What the member record already says, for an address nobody has
         * touched yet — and HERE, because this method serves both the
         * rendering and the buy click. The click therefore recalculates
         * exactly what the form showed, and CheckoutFingerprint agrees without
         * anything being written on a GET (C-6 built the calculator to be free
         * of side effects; this keeps that promise).
         */
        $data = $this->memberDefaults->applyTo($data, $this->carts->memberId());

        $audience = $this->audiences->forShop($shopId);

        return $this->calculator->calculate(
            $shopId,
            $items,
            $currency,
            (string) $shop->country,
            $this->deliveryCountriesOf($shop),
            $audience->groups,
            $data,
            time(),
            $this->ageLimits->of(array_map(static fn (CartItemRow $item): int => $item->articleId, $items)),
            MethodSettings::selectedIds($shop->ageVerifiedGroups ?? null),
            $language,
            $fallback,
            (string) ($shop->vatId ?? ''),
            // "Business" for a sameTerm plan (Abo-2, P11) — with a verified
            // VAT ID, which the calculator reads off the data itself.
            $audience->showsNet,
            // Block H (H-4): the code typed in the basket (W1), and who buys (W5).
            null === $cart ? '' : $this->repository->discountCodeOf($cart->id),
            $this->carts->memberId(),
            // Block Wertgutscheine (E3): the vouchers typed in the basket.
            null === $cart ? [] : $this->repository->vouchersOf($cart->id),
            // Block R (O1): where a distance sale within the EU is taxed.
            (bool) ($shop->taxAtDestination ?? false),
        );
    }

    /**
     * The countries to choose from: the shop's delivery countries, otherwise
     * every country Contao knows.
     *
     * ⚠️ A SELECTION, not a free text field: "Österreich" instead of "AT" gives
     * no tax rate, hence no price, and the visitor reads "Für einen Artikel gibt
     * es derzeit keinen Preis. Bitte entfernen Sie ihn." — a message about the
     * basket for a typo in the address.
     *
     * @return array<string, string> ISO code => translated name
     */
    private function countriesFor(object $shop, string $language, bool $byShipping = true): array
    {
        $all = $this->countries->all($language);
        $allowed = $this->deliveryCountriesOf($shop);

        /*
         * And of those only where a shipping method delivers (E-5, V3).
         * Not silently: a delivery country without a shipping method is
         * named on the start page (ShippingCountryCoverage).
         */
        $served = $byShipping ? $this->shippingCountries?->servedBy((int) $shop->id) : null;

        if (null !== $served) {
            $allowed = [] === $allowed ? $served : array_values(array_intersect($allowed, $served));

            // No country left: show none rather than "all" — the shipping methods
            // deliver nowhere the shop delivers to.
            return array_intersect_key($all, array_flip($allowed));
        }

        if ([] === $allowed) {
            return $all;
        }

        return array_intersect_key($all, array_flip($allowed));
    }

    /**
     * @return list<string>
     */
    private function deliveryCountriesOf(object $shop): array
    {
        $stored = $shop->deliveryCountries ?? null;
        $countries = \is_string($stored) ? (unserialize($stored, ['allowed_classes' => false]) ?: []) : $stored;

        if (!\is_array($countries)) {
            return [];
        }

        return array_values(array_map(static fn (mixed $code): string => strtoupper(trim((string) $code)), $countries));
    }
}
