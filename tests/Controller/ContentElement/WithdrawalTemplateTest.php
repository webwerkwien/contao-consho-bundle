<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Controller\ContentElement;

use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Webwerkwien\ContaoConshoBundle\Controller\ContentElement\WithdrawalController;
use Webwerkwien\ContaoConshoBundle\Tests\Notification\ContaoLikeTranslator;

require_once __DIR__.'/../../Notification/OrderConfirmationTest.php';

/**
 * "Vertrag widerrufen" with an error, rendered with strict variables: the
 * fields it concerns say so themselves (WCAG 3.3.1).
 */
final class WithdrawalTemplateTest extends TestCase
{
    public function testFehlerStehtAmFeld(): void
    {
        $input = ['orderNumber' => 'WEB-1', 'email' => 'keine-adresse', 'name' => 'E', 'part' => '', 'message' => ''];

        $html = $this->render(['error' => 'emailInvalid', 'input' => $input, 'field_errors' => WithdrawalController::fieldErrors('emailInvalid', $input), 'app' => ['request' => ['requestUri' => '/de/widerrufen']]]);

        // The page's own address before the id: a bare "#id" would resolve against Contao's <base href>.
        self::assertStringContainsString('role="alert"><a href="/de/widerrufen#consho-withdrawal-7-email">', $html);
        self::assertMatchesRegularExpression(
            '~<div class="consho-withdrawal__field error">\s*<label for="consho-withdrawal-7-email">[^<]+</label>\s*<p class="error" id="consho-withdrawal-7-email-error">ERR\.email</p>\s*<input [^>]*id="consho-withdrawal-7-email"[^>]* class="error" aria-invalid="true" aria-describedby="consho-withdrawal-7-email-error">~',
            $html,
        );
        self::assertSame(1, substr_count($html, 'aria-invalid'));
    }

    public function testInsertTagImTextfeld(): void
    {
        $input = ['orderNumber' => 'WEB-1', 'email' => 'a@example.com', 'name' => 'E', 'part' => '', 'message' => '{{date}}'];

        $html = $this->render(['error' => 'insertTag', 'input' => $input, 'field_errors' => WithdrawalController::fieldErrors('insertTag', $input)]);

        self::assertMatchesRegularExpression('~<textarea name="consho_withdrawal_message" id="consho-withdrawal-7-message" rows="4" class="error" aria-invalid="true" aria-describedby="consho-withdrawal-7-message-error">\{\{date\}\}</textarea>~', $html);
    }

    public function testOhneFehlerKeinFehlermarkup(): void
    {
        $html = $this->render(['error' => null, 'input' => ['orderNumber' => '', 'email' => '', 'name' => '', 'part' => '', 'message' => ''], 'field_errors' => []]);

        self::assertStringNotContainsString('aria-invalid', $html);
        self::assertStringNotContainsString('error', $html);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(array $context): string
    {
        $files = new FilesystemLoader();
        $files->addPath(__DIR__.'/../../../contao/templates', 'Contao');

        // Contao's base element, reduced to the block this template fills.
        $base = new ArrayLoader(['@Contao/content_element/_base.html.twig' => '{% block content %}{% endblock %}']);

        $twig = new Environment(new ChainLoader([$base, $files]), ['strict_variables' => true]);
        $twig->addExtension(new TranslationExtension(new ContaoLikeTranslator()));
        $twig->addGlobal('contao', ['request_token' => 'token']);

        // Symfony's `app` is a global, not a context variable: only globals reach a macro.
        if (isset($context['app'])) {
            $twig->addGlobal('app', $context['app']);
            unset($context['app']);
        }

        return $twig->render('@Contao/content_element/consho_withdrawal.html.twig', [
            'data' => ['id' => 7], 'done' => null, 'form' => true, ...$context,
        ]);
    }
}
