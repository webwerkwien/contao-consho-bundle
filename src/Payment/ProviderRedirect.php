<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Payment;

use Contao\CoreBundle\Exception\ResponseException;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

/**
 * The way to the payment provider: a short page that moves on by itself, not
 * a 303.
 *
 * Every payment starts with a form. A site whose content security policy says
 * `form-action 'self'` allows its forms to lead to itself only, and
 * Chromium-based browsers apply that to the redirects after the submit as
 * well: the 303 to the provider was dropped without a word to the buyer,
 * with the order already placed. A page of the shop in between ends the form
 * submission; what follows is an ordinary navigation, which `form-action`
 * does not concern.
 *
 * Naming the providers in the policy instead would leave each module to keep
 * a list of addresses that are the provider's to change, and would not reach
 * a policy set by the web server.
 *
 * The page moves on by `<meta http-equiv="refresh">`, so neither JavaScript
 * nor a `script-src` is needed, and carries a link for whoever it does not
 * take along. A link and not a button: a form would be back at the start.
 */
class ProviderRedirect
{
    public const TEMPLATE = '@Contao/consho/provider_redirect.html.twig';

    public function __construct(private readonly Environment $twig)
    {
    }

    /**
     * To throw, as a redirect would be: the caller may add cookies to its
     * response first.
     */
    public function to(string $url, string $language): ResponseException
    {
        $response = new Response($this->twig->render(self::TEMPLATE, ['url' => $url, 'language' => $language]));

        // The address opens one buyer's payment.
        $response->headers->set('Cache-Control', 'no-store, private');

        return new ResponseException($response);
    }
}
