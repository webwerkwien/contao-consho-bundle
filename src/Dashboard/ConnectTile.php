<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Dashboard;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The Connect tile of the dashboard, for administrators only, full width
 * below the header.
 *
 * - not installed: what Connect does, with a link to its page in the shop
 *   on consho.eu. It cannot be hidden.
 * - installed and licensed: a small tile that says Connect is ready.
 * - installed, licence not valid: the same small tile with the reason and a
 *   link to the licence page.
 *
 * Nothing is fetched from elsewhere: the pictures are part of the template.
 */
final class ConnectTile
{
    public const PRODUCT = 'consho-connect';

    public const PROMOTION = 'promotion';

    public const READY = 'ready';

    public const LICENCE = 'licence';

    /**
     * The product page in the shop that sells Connect, by back end language.
     */
    private const SHOP_PAGES = [
        'de' => 'https://consho.eu/de/shop/produkt/consho-connect',
        'en' => 'https://consho.eu/en/shop/product/consho-connect',
    ];

    /**
     * @param iterable<ExtensionStatusInterface> $extensions
     */
    public function __construct(
        #[AutowireIterator(ExtensionStatusInterface::TAG)]
        private readonly iterable $extensions = [],
        private readonly Security|null $security = null,
    ) {
    }

    /**
     * @return array{state: string, until: string, reason: string, licenceUrl: string, shopUrl: string}|null
     */
    public function view(int $now, string $language): array|null
    {
        if (null === $this->security || !$this->security->isGranted('ROLE_ADMIN')) {
            return null;
        }

        // Contao writes de-AT, a locale de_AT: either way the base language.
        $base = strtolower((string) preg_split('/[-_]/', $language)[0]);
        $view = [
            'state' => self::PROMOTION,
            'until' => '',
            'reason' => '',
            'licenceUrl' => '',
            'shopUrl' => self::SHOP_PAGES[$base] ?? self::SHOP_PAGES['en'],
        ];

        foreach ($this->extensions as $extension) {
            if (self::PRODUCT !== $extension->product()) {
                continue;
            }

            $status = $extension->status($now);

            return [
                ...$view,
                'state' => $status->allowed ? self::READY : self::LICENCE,
                'until' => null === $status->activeUntil ? '' : $this->day($status->activeUntil, $language),
                'reason' => $status->allowed ? '' : $status->reason,
                'licenceUrl' => $status->licenceUrl,
            ];
        }

        return $view;
    }

    private function day(int $timestamp, string $language): string
    {
        return (string) (new \IntlDateFormatter(str_replace('-', '_', $language), \IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE, date_default_timezone_get()))->format($timestamp);
    }
}
