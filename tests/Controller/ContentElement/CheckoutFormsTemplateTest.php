<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Controller\ContentElement;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;

/**
 * The checkout's form markup that themes build on.
 */
class CheckoutFormsTemplateTest extends TestCase
{
    private const FILE = __DIR__.'/../../../contao/templates/content_element/consho_checkout.html.twig';

    /**
     * A theme hides the delivery address until the box is ticked with
     * `.consho-checkout__separate:not(:has(:checked)) + .consho-checkout__shipping-address`.
     * That needs the two as direct siblings — anything rendered between them
     * would silently break the selector.
     */
    public function testHakenUndLieferadresseSindDirekteNachbarn(): void
    {
        $source = $this->markup();

        self::assertMatchesRegularExpression(
            '~<p class="consho-checkout__separate">.*?</p><fieldset class="consho-checkout__shipping-address">~s',
            $source,
        );
    }

    /**
     * KK-6: nothing to deliver, nothing to ask a delivery address for.
     */
    public function testNurDigitalOhneHakenUndLieferadresse(): void
    {
        $parcel = $this->renderForms(['address']);
        self::assertStringContainsString('consho-checkout__separate', $parcel);
        self::assertStringContainsString('consho-checkout__shipping-address', $parcel);

        $digital = $this->renderForms(['address'], electronic: true);
        self::assertStringNotContainsString('consho-checkout__separate', $digital);
        self::assertStringNotContainsString('consho-checkout__shipping-address', $digital);
        self::assertStringNotContainsString('name="shipping_', $digital);
        self::assertStringContainsString('name="billing_lastname"', $digital, 'the billing address stays');
    }

    /**
     * The legend's hint is no notice: the class of the notices further down
     * would pull their box styling into the legend.
     */
    public function testDerHinweisInDerLegendeHatEineEigeneKlasse(): void
    {
        $source = $this->markup();

        self::assertMatchesRegularExpression('~<legend>[^<]*<span class="consho-checkout__legend-hint">~', $source);
        self::assertDoesNotMatchRegularExpression('~<legend>[^<]*<span class="consho-checkout__hint"~', $source);
    }

    /**
     * One form per step with one button, whatever the step shows — two
     * buttons for shipping and payment on one step read like two separate
     * decisions to confirm. The form names the blocks it carries.
     *
     * @param list<string> $blocks
     */
    #[DataProvider('schritte')]
    public function testEinFormularUndEinKnopfJeSchritt(array $blocks, string $posted): void
    {
        $html = $this->renderForms($blocks);

        self::assertSame(1, substr_count($html, '<form '), 'Ein Formular je Schritt');
        self::assertSame(1, substr_count($html, '<button '), 'Ein Knopf je Schritt');
        self::assertStringContainsString('<input type="hidden" name="consho_checkout_block" value="'.$posted.'">', $html);
        self::assertMatchesRegularExpression('~<p class="consho-checkout__next">\s*<button type="submit" class="consho-button consho-button--primary">CONSHO\.checkout\.save</button>\s*</p>\s*</form>~', $html);

        foreach ($blocks as $block) {
            self::assertStringContainsString('<div class="consho-checkout__block consho-checkout__block--'.$block.'">', $html);
        }
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function schritte(): iterable
    {
        yield 'vier Schritte, Versand' => [['shipping'], 'shipping'];
        yield 'drei Schritte, Versand und Zahlung' => [['shipping', 'payment'], 'shipping,payment'];
        yield 'zwei Schritte, alles bis zur Zahlung' => [['address', 'shipping', 'payment'], 'address,shipping,payment'];
    }

    /**
     * WCAG 1.3.5: every address field names its purpose with an autofill
     * token from the HTML standard — "billing lastname" was none, so neither
     * browsers nor assistive tools could tell what a field asks for.
     */
    public function testAutocompleteNenntDenZweckMitGueltigenNamen(): void
    {
        $fields = ['company', 'firstname', 'lastname', 'street', 'postal', 'city', 'state', 'country', 'phone', 'email'];
        $html = $this->renderForms(['address'], fields: $fields);

        // The template writes the name before the autocomplete, for inputs and selects alike.
        preg_match_all('~name="((?:billing|shipping)_\w+)"[^>]*?autocomplete="([^"]+)"~s', $html, $matches, \PREG_SET_ORDER);

        $found = [];

        foreach ($matches as $m) {
            $found[$m[1]] = $m[2];
        }

        $expected = [
            'company' => 'organization', 'firstname' => 'given-name', 'lastname' => 'family-name',
            'street' => 'address-line1', 'postal' => 'postal-code', 'city' => 'address-level2',
            'state' => 'address-level1', 'country' => 'country',
        ];

        foreach ($expected as $field => $token) {
            self::assertSame('billing '.$token, $found['billing_'.$field] ?? null, 'billing '.$field);
            self::assertSame('shipping '.$token, $found['shipping_'.$field] ?? null, 'shipping '.$field);
        }

        self::assertSame('billing tel', $found['billing_phone'] ?? null);
        self::assertSame('email', $found['billing_email'] ?? null);
        self::assertStringContainsString('type="tel"', $html);
    }

    /**
     * WCAG 3.3.1: a field with a problem says so itself — Contao's markup
     * (`error` on the row and the field, the message before the field) plus
     * aria-invalid and the message as the field's description.
     */
    public function testFehlerStehtAmFeld(): void
    {
        $html = $this->renderForms(['address'], fields: ['firstname', 'lastname', 'country'], fieldErrors: ['fields' => [
            'billing_lastname' => ['message' => 'ERR.mandatory', 'label' => 'CONSHO.checkout.field.lastname'],
            'billing_country' => ['message' => 'CONSHO.checkout.problem.deliveryCountryNotServed', 'label' => null],
        ], 'anchors' => []]);

        self::assertMatchesRegularExpression(
            '~<p class="error">\s*<label for="consho_billing_lastname_1">.*?</label>\s*<span class="error" id="consho_billing_lastname_1_error">ERR\.mandatory\[CONSHO\.checkout\.field\.lastname\]</span>\s*<input[^>]*id="consho_billing_lastname_1"[^>]* class="error" aria-invalid="true" aria-describedby="consho_billing_lastname_1_error">~s',
            $html,
        );
        self::assertMatchesRegularExpression('~<select id="consho_billing_country_1"[^>]* class="error" aria-invalid="true" aria-describedby="consho_billing_country_1_error">~', $html);
        self::assertStringContainsString('id="consho_billing_country_1_error">CONSHO.checkout.problem.deliveryCountryNotServed</span>', $html);

        // The field without a problem stays as it was.
        self::assertMatchesRegularExpression('~<p>\s*<label for="consho_billing_firstname_1">~', $html);
        self::assertSame(2, substr_count($html, 'aria-invalid'));
    }

    /**
     * The same in the whole template: the macros come from their own
     * component, imported by name — a theme that copies the block keeps them.
     */
    public function testFehlerAmFeldImGanzenTemplate(): void
    {
        $html = $this->renderWhole(['address'], ['lastname'], ['fields' => [
            'billing_lastname' => ['message' => 'ERR.mandatory', 'label' => 'CONSHO.checkout.field.lastname'],
        ], 'anchors' => []]);

        self::assertStringContainsString('<span class="error" id="consho_billing_lastname_1_error">ERR.mandatory[CONSHO.checkout.field.lastname]</span>', $html);
        self::assertStringContainsString('aria-describedby="consho_billing_lastname_1_error"', $html);
        self::assertStringNotContainsString('{% macro', (string) file_get_contents(self::FILE));
    }

    /**
     * The problem at the top links to its field with the page's own address
     * in front: a bare "#id" would resolve against the <base href> Contao
     * sets, and the link would open the start page.
     */
    public function testSprunglinkTraegtDieSeitenadresse(): void
    {
        $twig = $this->twig([]);
        // Symfony's `app` is a global, not a context variable: only globals reach a macro.
        $twig->addGlobal('app', ['request' => ['requestUri' => '/de/kasse?consho_step=1&consho_check=1']]);

        $html = $twig->render('@Contao/content_element/consho_checkout.html.twig', [
            ...$this->context(['address'], false, ['street'], ['fields' => [
                'billing_street' => ['message' => 'ERR.mandatory', 'label' => 'CONSHO.checkout.field.street'],
            ], 'anchors' => ['addressIncomplete' => 'billing_street']], false),
            'data' => ['id' => 1],
            'step' => 1,
            'step_count' => 3,
            'step_labels' => ['address', 'shipping,payment', 'review'],
            'problems' => ['addressIncomplete'],
        ]);

        self::assertStringContainsString('<a href="/de/kasse?consho_step=1&amp;consho_check=1#consho_billing_street_1">', $html);
        self::assertStringContainsString('id="consho_billing_street_1"', $html);
    }

    public function testOhneFehlerKeinFehlermarkup(): void
    {
        $html = $this->renderForms(['address'], fields: ['firstname', 'lastname', 'country']);

        self::assertStringNotContainsString('error', $html);
        self::assertStringNotContainsString('aria-invalid', $html);
        self::assertStringNotContainsString('aria-describedby', $html);
    }

    /**
     * The phone keeps its hint as description, the message comes first.
     */
    public function testTelefonBeschreibtFehlerUndHinweis(): void
    {
        $html = $this->renderForms(['shipping'], fieldErrors: ['fields' => [
            'shipping_phone' => ['message' => 'ERR.mandatory', 'label' => 'CONSHO.checkout.shippingPhone'],
        ], 'anchors' => []], needsPhone: true);

        self::assertStringContainsString('aria-describedby="consho_shipping_phone_1_error consho_shipping_phone_1_hint"', $html);

        $plain = $this->renderForms(['shipping'], needsPhone: true);
        self::assertStringContainsString('aria-describedby="consho_shipping_phone_1_hint"', $plain);
        self::assertStringNotContainsString('aria-invalid', $plain);
    }

    /**
     * The review alone needs no saving form: its own form buys.
     */
    public function testDiePruefungAlleinHatKeinSpeicherformular(): void
    {
        self::assertStringNotContainsString('<form ', $this->renderForms(['review']));
    }

    /**
     * The part of the template from the saving form to the review, rendered
     * loosely: what the blocks show inside is not the question here.
     *
     * @param list<string> $blocks
     * @param list<string>         $fields
     * @param array<string, mixed> $fieldErrors
     */
    private function renderForms(array $blocks, bool $electronic = false, array $fields = ['lastname'], array $fieldErrors = [], bool $needsPhone = false): string
    {
        $source = str_replace("\r\n", "\n", (string) file_get_contents(self::FILE));
        $start = strpos($source, '{% set form_blocks');
        $end = strpos($source, "{% if 'review' in blocks %}");
        self::assertNotFalse($start);
        self::assertNotFalse($end);

        // The template's own lines that set up the field errors, taken as they
        // stand — not written again here.
        self::assertSame(1, preg_match('~\{% import "@Contao/component/_consho_field_error\.html\.twig" as consho_field %\}\n\s*\{#-[^#]*#\}\n\s*\{% set errors = [^\n]+%\}~', $source, $setup));

        return $this->twig(['part' => $setup[0].substr($source, $start, $end - $start)])->render('part', $this->context($blocks, $electronic, $fields, $fieldErrors, $needsPhone));
    }

    /**
     * The whole template, as Contao renders it — only Contao's base element
     * reduced to the block it fills. A theme override and the import of the
     * macros are judged on this, not on the excerpt above.
     *
     * @param list<string>         $blocks
     * @param list<string>         $fields
     * @param array<string, mixed> $fieldErrors
     */
    private function renderWhole(array $blocks, array $fields, array $fieldErrors): string
    {
        return $this->twig([])->render('@Contao/content_element/consho_checkout.html.twig', [
            ...$this->context($blocks, false, $fields, $fieldErrors, false),
            // Contao's element row, and the step navigation the whole template draws.
            'data' => ['id' => 1],
            'step' => 1,
            'step_count' => 3,
            'step_labels' => ['address', 'shipping,payment', 'review'],
        ]);
    }

    /**
     * @param array<string, string> $templates
     */
    private function twig(array $templates): Environment
    {
        $files = new FilesystemLoader();
        $files->addPath(__DIR__.'/../../../contao/templates', 'Contao');

        $twig = new Environment(
            new ChainLoader([new ArrayLoader([...$templates, '@Contao/content_element/_base.html.twig' => '{% block content %}{% endblock %}']), $files]),
            ['strict_variables' => false],
        );
        // The id, and the parameters in brackets — enough to see what went in.
        $twig->addFilter(new TwigFilter('trans', static fn (string $id, array $parameters = []): string => $id.([] === $parameters ? '' : '['.implode('|', $parameters).']')));

        return $twig;
    }

    /**
     * @param list<string>         $blocks
     * @param list<string>         $fields
     * @param array<string, mixed> $fieldErrors
     *
     * @return array<string, mixed>
     */
    private function context(array $blocks, bool $electronic, array $fields, array $fieldErrors, bool $needsPhone): array
    {
        return [
            'field_errors' => $fieldErrors,
            'blocks' => $blocks,
            'contao' => ['request_token' => 't'],
            'element_id' => 1,
            'address_fields' => $fields,
            'shipping_fields' => array_values(array_diff($fields, ['phone', 'email'])),
            'countries' => [],
            'state' => new class($electronic, $needsPhone) {
                /** @var list<object> */
                public array $shippingOptions = [];

                public function __construct(public readonly bool $electronicDelivery, public readonly bool $needsPhone)
                {
                }

                /** @var list<object> */
                public array $paymentOptions = [];

                public bool $needsDateOfBirth = false;

                public bool $coveredByVouchers = false;

                public function has(): bool
                {
                    return false;
                }
            },
        ];
    }

    /**
     * The template without Twig comments and without the whitespace between
     * tags — what a browser's sibling selectors see.
     */
    private function markup(): string
    {
        $source = str_replace("\r\n", "\n", (string) file_get_contents(self::FILE));
        $source = (string) preg_replace('~\{#.*?#\}~s', '', $source);

        return (string) preg_replace('~>\s+<~', '><', $source);
    }
}
