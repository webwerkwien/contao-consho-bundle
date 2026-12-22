<?php declare(strict_types=1);

namespace Webwerkwien\ContaoConshoBundle\Order\Manual;

/**
 * An order taken by phone or e-mail, in two steps (ManualOrder).
 */
interface ManualOrderInterface
{
    /**
     * @throws ManualOrderRefused
     */
    public function quote(ManualOrderRequest $request, int $now): ManualOrderQuote;

    /**
     * @param int    $shopId        the shop the caller was allowed in for; a basket of another is refused
     * @param string $expectedTotal the total of the quote, as told to the customer
     * @param string $language      the language of the quote
     * @param string $currency      the currency of the quote, empty for the shop's first
     *
     * @throws ManualOrderRefused
     */
    public function place(int $shopId, int $cartId, string $expectedTotal, string $language, string $currency, int $now): ManualOrderPlaced;
}
