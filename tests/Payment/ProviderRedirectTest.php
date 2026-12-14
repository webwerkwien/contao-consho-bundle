<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Payment;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;
use Webwerkwien\ContaoConshoBundle\Payment\ProviderRedirect;

/**
 * The page between the buy button and the provider, with the real template.
 */
class ProviderRedirectTest extends TestCase
{
    private const URL = 'https://provider.example/pay?token=EC-1&locale=de_AT';

    public function testDieSeiteLeitetOhneFormularUndOhneSkriptWeiter(): void
    {
        $response = $this->page(self::URL);
        $document = $this->parse($response);
        $refresh = $document->getElementsByTagName('meta');
        $contents = [];

        foreach ($refresh as $meta) {
            $contents[$meta->getAttribute('http-equiv').$meta->getAttribute('name')] = $meta->getAttribute('content');
        }

        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($response->headers->has('Location'));
        self::assertSame('0; url='.self::URL, $contents['refresh'] ?? null);
        self::assertSame(self::URL, $document->getElementsByTagName('a')->item(0)?->getAttribute('href'), 'der Link für alle, die nicht weitergeleitet werden');

        // Either would bring back what the page is for: a policy that stops it.
        self::assertSame(0, $document->getElementsByTagName('form')->length);
        self::assertSame(0, $document->getElementsByTagName('script')->length);
    }

    public function testDieAdresseBleibtImAttribut(): void
    {
        $url = 'https://provider.example/pay?x="><b>1</b>';
        $document = $this->parse($this->page($url));

        self::assertSame(0, $document->getElementsByTagName('b')->length);
        self::assertSame($url, $document->getElementsByTagName('a')->item(0)?->getAttribute('href'));
    }

    public function testDieAntwortWirdNichtGespeichertUndVerraetKeineHerkunft(): void
    {
        $response = $this->page(self::URL);

        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));

        // In the page: Contao replaces the header with the site's own.
        // Before the refresh, which has to follow it.
        self::assertMatchesRegularExpression('#<meta name="referrer" content="no-referrer">.*http-equiv="refresh"#s', (string) $response->getContent());
    }

    private function page(string $url): Response
    {
        $twig = new Environment(new ArrayLoader([
            ProviderRedirect::TEMPLATE => (string) file_get_contents(__DIR__.'/../../contao/templates/consho/provider_redirect.html.twig'),
        ]), ['strict_variables' => true]);
        $twig->addFilter(new TwigFilter('trans', static fn (string $key): string => $key));

        return (new ProviderRedirect($twig))->to($url, 'de')->getResponse();
    }

    private function parse(Response $response): \DOMDocument
    {
        $document = new \DOMDocument();
        $document->loadHTML((string) $response->getContent(), \LIBXML_NOERROR);

        return $document;
    }
}
