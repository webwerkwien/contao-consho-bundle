<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Cancellation;

use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Webwerkwien\ContaoConshoBundle\Tests\Notification\ContaoLikeTranslator;

require_once __DIR__.'/../Notification/OrderConfirmationTest.php';

/**
 * The confirmation and the result page (Abo-7, P61; § 312k Abs. 2 and 3
 * BGB), rendered with strict variables.
 */
final class CancellationTemplatesTest extends TestCase
{
    public function testDieBestaetigungsseiteFragtWasDasGesetzVerlangt(): void
    {
        $html = $this->render('_consho_cancellation_form', [
            'element_id' => 44, 'identify' => true, 'contract' => '', 'subscription' => 0,
            'input' => ['subscriptionNumber' => 'WEB-1', 'email' => 'a@b.c', 'kind' => 'extraordinary', 'reason' => '<b>', 'name' => 'E', 'date' => ''],
            'error' => 'alreadyEnding', 'until' => '31. März 2027', 'earliest' => '',
        ]);

        // Without a known contract the general sentence, no date.
        self::assertStringContainsString('noch voll berechnet', $html);
        self::assertStringNotContainsString('Frühestmöglich bei', $html);

        self::assertStringContainsString('ordentliche Kündigung', $html);
        self::assertStringContainsString('value="extraordinary" checked', $html);
        self::assertStringContainsString('&lt;b&gt;', $html);
        self::assertStringContainsString('name="consho_cancellation_subscriptionNumber"', $html);
        self::assertStringContainsString('name="consho_cancellation_email"', $html);
        self::assertStringContainsString('type="date"', $html);
        self::assertStringContainsString('zum frühestmöglichen Zeitpunkt', $html);
        self::assertStringContainsString('>jetzt kündigen</button>', $html);
        self::assertStringContainsString('endet am 31. März 2027', $html);
        self::assertStringNotContainsString('CONSHO.', $html);
    }

    /**
     * WCAG 3.3.1: the fields the error concerns say so themselves, and the
     * message at the top leads to the first of them.
     */
    public function testFehlerStehtAmFeld(): void
    {
        $input = ['subscriptionNumber' => '', 'email' => 'a@b.c', 'kind' => 'ordinary', 'reason' => '', 'name' => '', 'date' => ''];

        $html = $this->render('_consho_cancellation_form', [
            'element_id' => 44, 'identify' => true, 'contract' => '', 'subscription' => 0,
            'input' => $input, 'error' => 'missing', 'until' => '', 'earliest' => '',
            'field_errors' => \Webwerkwien\ContaoConshoBundle\Cancellation\CancellationForm::fieldErrors('missing', $input, true),
            // The page's own address: a bare "#id" would resolve against Contao's <base href>.
            'app' => ['request' => ['requestUri' => '/de/kuendigen?a=1&b=2']],
        ]);

        self::assertStringContainsString('role="alert"><a href="/de/kuendigen?a=1&amp;b=2#consho-cancellation-44-name">', $html);
        self::assertMatchesRegularExpression(
            '~<div class="consho-cancellation__field error">\s*<label for="consho-cancellation-44-name">Ihr Name</label>\s*<p class="error" id="consho-cancellation-44-name-error">[^<]*Ihr Name[^<]*</p>\s*<input [^>]*id="consho-cancellation-44-name"[^>]* class="error" aria-invalid="true" aria-describedby="consho-cancellation-44-name-error">~',
            $html,
        );
        self::assertStringContainsString('id="consho-cancellation-44-subscriptionNumber-error"', $html);
        // Filled in, so not marked; the date keeps only its hint.
        self::assertStringNotContainsString('consho-cancellation-44-email-error', $html);
        self::assertStringContainsString('aria-describedby="consho-cancellation-44-date-hint"', $html);
        self::assertSame(2, substr_count($html, 'aria-invalid'));
    }

    public function testOhneFehlerKeinFehlermarkup(): void
    {
        $html = $this->render('_consho_cancellation_form', [
            'element_id' => 44, 'identify' => true, 'contract' => '', 'subscription' => 0,
            'input' => ['subscriptionNumber' => '', 'email' => '', 'kind' => 'ordinary', 'reason' => '', 'name' => '', 'date' => ''],
            'error' => null, 'until' => '', 'earliest' => '', 'field_errors' => [],
        ]);

        self::assertStringNotContainsString('aria-invalid', $html);
        self::assertStringNotContainsString('class="error"', $html);
        self::assertStringNotContainsString(' error"', $html);
    }

    public function testMitBekanntemVertragOhneIdentifizierung(): void
    {
        $html = $this->render('_consho_cancellation_form', [
            'element_id' => 44, 'identify' => false, 'contract' => 'WEB-00084-1 — E-Book', 'subscription' => 12,
            'input' => ['subscriptionNumber' => '', 'email' => '', 'kind' => 'ordinary', 'reason' => '', 'name' => '', 'date' => ''],
            'error' => null, 'until' => '', 'earliest' => '15. Januar 2027 um 10:00:00 MEZ',
        ]);

        self::assertStringContainsString('Frühestmöglich bei ordentlicher Kündigung: 15. Januar 2027', $html);
        self::assertStringNotContainsString('consho_cancellation_email', $html);
        self::assertStringContainsString('name="consho_cancellation_subscription" value="12"', $html);
        self::assertStringContainsString('WEB-00084-1 — E-Book', $html);
    }

    public function testDieErgebnisseiteZeigtDieErklaerungMitZeitpunkt(): void
    {
        $html = $this->render('_consho_cancellation_result', ['result' => [
            'number' => 'WEB-00084-1-K1', 'subscription' => 'WEB-00084-1', 'product' => 'E-Book',
            'receivedAt' => '2. Oktober 2026 um 14:03:05 MESZ', 'kind' => 'ordinary', 'reason' => '', 'name' => 'Erika Muster',
            'email' => 'kundin@example.org', 'requestedAt' => '', 'effectiveAt' => '15. Januar 2027 um 10:00:00 MEZ',
            'earliestApplied' => false, 'pending' => false, 'confirmed' => true,
            'earliestAt' => '15. Januar 2027 um 10:00:00 MEZ', 'laterThanEarliest' => false,
        ]]);

        self::assertStringNotContainsString('noch voll berechnet', $html);

        self::assertStringContainsString('14:03:05', $html);
        self::assertStringContainsString('WEB-00084-1-K1', $html);
        // Label as dt, not as th, which a theme hides.
        self::assertStringContainsString('<dt>Eingang</dt>', $html);
        self::assertStringNotContainsString('<th', $html);
        self::assertStringContainsString('endet durch diese Kündigung am 15. Januar 2027', $html);
        self::assertStringContainsString('an kundin@example.org geschickt', $html);
        self::assertStringContainsString('speichern oder drucken', $html);
        self::assertStringNotContainsString('CONSHO.', $html);
    }

    /**
     * An end after the earliest possible one costs started periods —
     * the result page says so.
     */
    public function testEinSpaeteresEndeSagtWasEsKostet(): void
    {
        $html = $this->render('_consho_cancellation_result', ['result' => [
            'number' => 'K1', 'subscription' => 'WEB-1', 'product' => '', 'receivedAt' => 'x', 'kind' => 'ordinary', 'reason' => '',
            'name' => 'E', 'email' => 'e@x', 'requestedAt' => '1. Februar 2027', 'effectiveAt' => '1. Februar 2027 um 00:00:00 MEZ',
            'earliestApplied' => false, 'pending' => false, 'confirmed' => true,
            'earliestAt' => '31. Januar 2027 um 10:15:00 MEZ', 'laterThanEarliest' => true,
        ]]);

        self::assertStringContainsString('nach dem frühestmöglichen Ende (31. Januar 2027 um 10:15:00 MEZ)', $html);
        self::assertStringContainsString('noch voll berechnet', $html);
    }

    public function testAusserordentlichWartetUndOhneMailGesagt(): void
    {
        $html = $this->render('_consho_cancellation_result', ['result' => [
            'number' => 'K1', 'subscription' => 'WEB-1', 'product' => '', 'receivedAt' => 'x', 'kind' => 'extraordinary', 'reason' => 'Umzug',
            'name' => 'E', 'email' => 'e@x', 'requestedAt' => '31. Januar 2027', 'effectiveAt' => '', 'earliestApplied' => false,
            'pending' => true, 'confirmed' => false, 'earliestAt' => '', 'laterThanEarliest' => false,
        ]]);

        self::assertStringContainsString('Umzug', $html);
        self::assertStringContainsString('31. Januar 2027', $html);
        self::assertStringContainsString('entscheiden wir', $html);
        self::assertStringContainsString('konnte nicht versandt werden', $html);
        self::assertStringNotContainsString('endet durch diese Kündigung', $html);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(string $name, array $context): string
    {
        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__.'/../../contao/templates', 'Contao');

        $twig = new Environment($loader, ['strict_variables' => true]);
        $twig->addExtension(new TranslationExtension(new ContaoLikeTranslator()));
        $twig->addGlobal('contao', ['request_token' => 'token']);

        // Symfony's `app` is a global, not a context variable: only globals reach a macro.
        if (isset($context['app'])) {
            $twig->addGlobal('app', $context['app']);
            unset($context['app']);
        }

        return $twig->render('@Contao/component/'.$name.'.html.twig', $context);
    }
}
