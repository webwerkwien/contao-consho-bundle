<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Controller\ContentElement;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;

/**
 * The checkout's login notice, rendered on the real paragraph of the
 * template: its own sentence for a subscription (the basket's one says "at
 * the checkout"), and the login link only where there is one.
 */
class CheckoutLoginTemplateTest extends TestCase
{
    private const FILE = __DIR__.'/../../../contao/templates/content_element/consho_checkout.html.twig';

    public function testAboMitEigenemSatzUndLink(): void
    {
        $html = $this->render(['login_reason' => 'subscription', 'login_url' => 'https://example.org/anmelden.html?redirect=x']);

        self::assertStringContainsString('CONSHO.subscription.accountRequiredCheckout', $html);
        self::assertStringNotContainsString('CONSHO.subscription.accountRequired ', $html);
        self::assertStringContainsString('<a href="https://example.org/anmelden.html?redirect=x">CONSHO.planAccess.loginLink</a>', $html);
    }

    public function testShopOhneAnmeldeseiteOhneLink(): void
    {
        $html = $this->render(['login_reason' => 'shop', 'login_url' => null]);

        self::assertStringContainsString('CONSHO.checkout.login_required', $html);
        self::assertStringNotContainsString('<a ', $html);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(array $context): string
    {
        $source = str_replace("\r\n", "\n", (string) file_get_contents(self::FILE));
        $from = '<p class="consho-checkout__login-required">';
        $start = strpos($source, $from);
        self::assertNotFalse($start);
        $end = strpos($source, '</p>', $start);
        self::assertNotFalse($end);

        $twig = new Environment(new ArrayLoader(['part' => substr($source, $start, $end - $start + \strlen('</p>'))]), ['strict_variables' => true]);
        $twig->addFilter(new TwigFilter('trans', static fn (string $id): string => $id));

        return $twig->render('part', $context);
    }
}
