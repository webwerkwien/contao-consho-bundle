<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Controller\ContentElement;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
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
     */
    private function renderForms(array $blocks, bool $electronic = false): string
    {
        $source = str_replace("\r\n", "\n", (string) file_get_contents(self::FILE));
        $start = strpos($source, '{% set form_blocks');
        $end = strpos($source, "{% if 'review' in blocks %}");
        self::assertNotFalse($start);
        self::assertNotFalse($end);

        $twig = new Environment(new ArrayLoader(['part' => substr($source, $start, $end - $start)]));
        $twig->addFilter(new TwigFilter('trans', static fn (string $id): string => $id));

        return $twig->render('part', [
            'blocks' => $blocks,
            'contao' => ['request_token' => 't'],
            'element_id' => 1,
            'address_fields' => ['lastname'],
            'shipping_fields' => ['lastname'],
            'countries' => [],
            'state' => new class($electronic) {
                /** @var list<object> */
                public array $shippingOptions = [];

                public function __construct(public readonly bool $electronicDelivery)
                {
                }

                /** @var list<object> */
                public array $paymentOptions = [];

                public bool $needsPhone = false;

                public bool $needsDateOfBirth = false;

                public bool $coveredByVouchers = false;

                public function has(): bool
                {
                    return false;
                }
            },
        ]);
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
