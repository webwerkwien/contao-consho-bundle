<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Tests\Templates;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every front end button is built the same way.
 *
 * A theme styles two kinds: `consho-button` for every button and
 * `consho-button consho-button--primary` for the action a form or step exists
 * for. A button with a class of its own (or none) falls out of the theme
 * without anyone noticing, so this test reads every front end template and
 * rejects any `<button>` whose class attribute is not exactly one of the two.
 *
 * Back end templates are not checked: they use Contao's own classes.
 */
class ButtonClassesTest extends TestCase
{
    private const ALLOWED = [
        'consho-button',
        'consho-button consho-button--primary',
    ];

    #[DataProvider('templates')]
    public function testJederKnopfTraegtDieEinheitlicheKlasse(string $name, string $path): void
    {
        $source = (string) file_get_contents($path);

        preg_match_all('/<button\b[^>]*>/', $source, $matches);

        foreach ($matches[0] as $tag) {
            self::assertMatchesRegularExpression('/\bclass="([^"]*)"/', $tag, $name.': '.$tag);
            preg_match('/\bclass="([^"]*)"/', $tag, $class);
            self::assertContains($class[1], self::ALLOWED, $name.': '.$tag);
        }
    }

    public function testDerWarenkorbFuehrtMitEinemHervorgehobenenLinkZurKasse(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 2).'/contao/templates/content_element/consho_cart.html.twig');

        self::assertMatchesRegularExpression('/<a href="\{\{ checkout_url \}\}" class="consho-button consho-button--primary">/', $source);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function templates(): iterable
    {
        $root = \dirname(__DIR__, 2).'/contao/templates';

        // Everything except the back end, which keeps Contao's classes, and
        // documents and mails, which have no buttons.
        foreach (['component', 'content_element', 'consho'] as $folder) {
            /** @var iterable<\SplFileInfo> $files */
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$folder, \FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                $path = (string) $file->getRealPath();

                if (!str_ends_with($path, '.html.twig') || !str_contains((string) file_get_contents($path), '<button')) {
                    continue;
                }

                yield $folder.'/'.$file->getFilename() => [$file->getFilename(), $path];
            }
        }
    }

    public function testDerTestSiehtUeberhauptKnoepfe(): void
    {
        // A test that finds no button would always be green.
        $count = 0;

        foreach (self::templates() as [, $path]) {
            $count += substr_count((string) file_get_contents($path), '<button');
        }

        self::assertGreaterThan(30, $count);
    }
}
