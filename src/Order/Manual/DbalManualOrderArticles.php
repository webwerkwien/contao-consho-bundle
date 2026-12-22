<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order\Manual;

use Doctrine\DBAL\Connection;
use Webwerkwien\ContaoConshoBundle\Cart\PurchaseCheck;
use Webwerkwien\ContaoConshoBundle\Cart\PurchaseVerdict;
use Webwerkwien\ContaoConshoBundle\Stock\Availability;

/**
 * Finds the article by its SKU and asks PurchaseCheck and the stock what "add
 * to basket" asks: visible in the shop, not a choice of variants, a quantity
 * on its steps, not sold out.
 */
final class DbalManualOrderArticles implements ManualOrderArticlesInterface
{
    public function __construct(
        private readonly Connection $connection,
        private readonly PurchaseCheck $check,
        private readonly Availability $availability,
    ) {
    }

    public function resolve(int $shopId, string $sku, string $quantity, string $language, string $fallback, int $now): array
    {
        $sku = trim($sku);
        $ids = array_map('intval', $this->connection->fetchFirstColumn('SELECT id FROM tl_consho_product WHERE sku = ? ORDER BY id', [$sku]));

        if ([] === $ids) {
            throw new ManualOrderRefused(\sprintf('There is no product with the SKU "%s". Look it up in the product list.', $sku));
        }

        $verdicts = [];

        foreach ($ids as $id) {
            $verdicts[$id] = $this->check->check($id, $shopId, $quantity, $now, $language, $fallback, 0);
        }

        $allowed = array_filter($verdicts, static fn (PurchaseVerdict $verdict): bool => $verdict->allowed && null !== $verdict->quantity);

        // The same SKU on two articles of this shop is a mistake in the
        // catalogue; picking one would be a guess.
        if (\count($allowed) > 1) {
            throw new ManualOrderRefused(\sprintf('The SKU "%s" belongs to more than one product of this shop (ids %s). Give every product its own SKU.', $sku, implode(', ', array_keys($allowed))));
        }

        if ([] === $allowed) {
            throw new ManualOrderRefused(self::refusal($sku, $quantity, $verdicts[$ids[0]]->reason));
        }

        $id = (int) array_key_first($allowed);

        if (!$this->availability->for($id)->state->purchasable()) {
            throw new ManualOrderRefused(\sprintf('The product "%s" is sold out.', $sku));
        }

        return ['id' => $id, 'quantity' => (string) $allowed[$id]->quantity];
    }

    private static function refusal(string $sku, string $quantity, string|null $reason): string
    {
        return match ($reason) {
            PurchaseVerdict::NEEDS_CHOICE => \sprintf('"%s" is a product with variants. Name the SKU of a variant.', $sku),
            PurchaseVerdict::INVALID_QUANTITY => \sprintf('%s is no quantity "%s" can be bought in. Mind its minimum purchase and steps.', $quantity, $sku),
            PurchaseVerdict::NOT_OFFERED => \sprintf('"%s" is not offered this way. Subscriptions cannot be ordered by phone.', $sku),
            default => \sprintf('"%s" cannot be bought in this shop: it is not published there, or not in this language.', $sku),
        };
    }
}
