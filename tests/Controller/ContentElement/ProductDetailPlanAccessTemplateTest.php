<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Controller\ContentElement;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;

/**
 * The notice of a closed offer, rendered on the real block of the template:
 * with more than one plan they stand with their prices below it — the price
 * area above names only the first — and as a list, not as a choice.
 */
class ProductDetailPlanAccessTemplateTest extends TestCase
{
    private const FILE = __DIR__.'/../../../contao/templates/content_element/consho_product_detail.html.twig';

    public function testMehrereModelleStehenMitPreisDarunter(): void
    {
        $html = $this->render([
            'planAccess' => ['state' => 'login', 'url' => null],
            'plans' => [
                ['rule' => 2, 'label' => 'Jahresabo', 'price' => '120,00 €', 'terms' => 'jährlich'],
                ['rule' => 5, 'label' => 'Monatsabo', 'price' => '12,00 €', 'terms' => null],
            ],
        ]);

        self::assertStringContainsString('<ul class="consho-detail__plan-prices">', $html);
        self::assertStringContainsString('<li>Jahresabo — 120,00 € <small>jährlich</small></li>', $html);
        self::assertStringContainsString('<li>Monatsabo — 12,00 €</li>', $html);
        self::assertStringNotContainsString('<input', $html, 'keine Auswahl');
    }

    public function testEinModellStehtNurOben(): void
    {
        $html = $this->render([
            'planAccess' => ['state' => 'login', 'url' => null],
            'plans' => [['rule' => 2, 'label' => 'Jahresabo', 'price' => '120,00 €', 'terms' => null]],
        ]);

        self::assertStringNotContainsString('<ul', $html);
        self::assertStringContainsString('CONSHO.planAccess.login', $html);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(array $context): string
    {
        $source = str_replace("\r\n", "\n", (string) file_get_contents(self::FILE));
        $start = strpos($source, '{% if planAccess|default(null) %}');
        self::assertNotFalse($start);
        $end = strpos($source, '{% if purchase.articleId %}', $start);
        self::assertNotFalse($end);

        $twig = new Environment(new ArrayLoader(['part' => substr($source, $start, $end - $start)]), ['strict_variables' => true]);
        $twig->addFilter(new TwigFilter('trans', static fn (string $id): string => $id));

        return $twig->render('part', $context);
    }
}
