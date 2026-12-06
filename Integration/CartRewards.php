<?php

namespace Okay\Modules\Sviat\Promo\Integration;

use Okay\Core\Cart;
use Okay\Core\Classes\Purchase;
use Okay\Modules\Sviat\Promo\Services\PromotionEligibility;

/**
 * Контракт для інших модулів кошика (з Promo 2.3.0): на які товари діє акція Promo, що не сумується
 * з іншою знижкою позиції. Усе поза Integration\ може змінитися без попередження;
 * сигнатури цього класу — ні. Правила ті самі, що в кошику Promo.
 *
 * Брати лише коли модуль активний: class_exists(CartRewards::class) і
 * Modules::isActiveModule('Sviat', 'Promo'); вимкнений модуль не реєструє сервісів.
 */
final readonly class CartRewards
{
    /**
     * Ревізія поведінки контракту; росте, коли змінюється те, на що покладаються інші модулі.
     * 2: пошук далі після фіксованої акції, більшої за ціну; одні кампанії й один момент на весь
     * перерахунок кошика; мінімальна сума в копійках.
     */
    public const int REVISION = 2;

    public function __construct(private PromotionEligibility $eligibility)
    {
    }

    /**
     * Товари кошика, нагороджені подарунком чи безкоштовною одиницею 3=2.
     *
     * - Подарунок: товар, за який Promo додав позицію з gift_product_id.
     * - 3=2: усі товари області дії кампанії, щойно в ній набралась безкоштовна одиниця (одна на
     *   кожні дві оплачені, {@see PromotionEligibility::bundlePaidLines}). Безкоштовною стає найдешевша
     *   одиниця, а заробляють її всі. Рахується ще до появи безкоштовної позиції: Promo обирає
     *   безкоштовну за ціною позиції, і чужа знижка зробила б найдешевшим інший товар.
     *
     * Відсоткові, фіксовані й кількісні акції — {@see productIdsDiscounted}. Кампанії й дати — зі знімка
     * поточного перерахунку ({@see PromotionEligibility::cartCampaigns}), кількості — наживо, мінімальна сума — від кошика без знижок
     * ({@see PromotionEligibility::withMinOrderFromBaseSubtotal}): товар, який Promo нагородить у
     * будь-якому проході кошика, тут уже є. Області дії 3=2 читаються з бази, кількома запитами на
     * товар, і між запитами не кешуються: зв'язки товару з категоріями й значеннями властивостей
     * пишуться й без скидання кешу, і застаріла область дії дала б чужу знижку поряд із безкоштовною
     * одиницею.
     *
     * @return array<int, true> id товарів
     */
    public function productIdsRewarded(Cart $cart): array
    {
        return $this->eligibility->withMinOrderFromBaseSubtotal(fn() => $this->rewarded($cart));
    }

    /**
     * Товари кошика з відсотковою, фіксованою чи кількісною акцією позиції. Promo кладе її в
     * availableDiscounts['sviat_promo'], а коли там її не було — накладає резервним кроком поверх
     * ціни після чужих знижок. Мінімальна сума — від кошика без знижок, як у {@see productIdsRewarded}:
     * чужа знижка, знята з цих товарів, не опиниться під акцією в жодному проході кошика.
     * Біля порога товар буває тут, а акції не отримує: тоді на ньому немає жодної знижки.
     *
     * @return array<int, true> id товарів
     */
    public function productIdsDiscounted(Cart $cart): array
    {
        return $this->eligibility->withMinOrderFromBaseSubtotal(fn() => $this->eligibility->productIdsWithLineDiscount($cart));
    }

    /** @return array<int, true> */
    private function rewarded(Cart $cart): array
    {
        $rewarded = [];
        foreach ($cart->purchases as $purchase) {
            if ($this->eligibility->lineIsBonusGift($purchase)) {
                $rewarded[(int) $purchase->variant->gift_product_id] = true;
            }
        }

        $campaignIds = array_map(static fn(object $campaign) => (int) $campaign->id, $this->eligibility->bundleCampaignsForCart($cart));
        if ($campaignIds === []) {
            return $rewarded;
        }

        foreach ($this->cartScopes($cart, $campaignIds) as $productIds) {
            $paid = $this->eligibility->bundlePaidLines($cart, static fn(Purchase $purchase) => in_array((int) $purchase->product_id, $productIds, true));
            $units = array_sum(array_column($paid, 'amount'));
            if (PromotionEligibility::bundleFreeUnits($units) >= 1) {
                foreach ($paid as $line) {
                    $rewarded[(int) $line->purchase->product_id] = true;
                }
            }
        }

        return $rewarded;
    }

    /**
     * Товари, на які діє хоч одна активна акція будь-якого типу: у кошику їхню ціну змінить Promo,
     * тож вітрина іншого модуля не має обіцяти для них своєї ціни.
     *
     * @param object[] $products товари з ProductsHelper::getList
     * @return array<int, true> id товарів
     */
    public function productIdsInCampaigns(array $products): array
    {
        $promoIds = [];
        $all = [];
        foreach ($products as $product) {
            $promoIds[(int) $product->id] = $this->eligibility->promoIdsForProduct($product);
            array_push($all, ...$promoIds[(int) $product->id]);
        }
        if ($all === []) {
            return [];
        }

        // Одна вибірка кампаній на всі товари; після getList вони зазвичай уже в пам'яті.
        $active = [];
        foreach ($this->eligibility->getActiveCampaigns($all) as $campaign) {
            $active[(int) $campaign->id] = true;
        }

        $inCampaigns = [];
        foreach ($promoIds as $productId => $ids) {
            foreach ($ids as $promoId) {
                if (isset($active[(int) $promoId])) {
                    $inCampaigns[$productId] = true;
                    break;
                }
            }
        }

        return $inCampaigns;
    }

    /**
     * @param list<int> $campaignIds
     * @return array<int, list<int>>
     */
    private function cartScopes(Cart $cart, array $campaignIds): array
    {
        $scopes = array_fill_keys($campaignIds, []);
        foreach ($cart->purchases as $purchase) {
            if ($this->eligibility->lineIsBonusGift($purchase)) {
                continue;
            }
            foreach ($this->eligibility->campaignIdsCoveringPurchase($purchase, $campaignIds) as $campaignId) {
                $scopes[$campaignId][] = (int) $purchase->product_id;
            }
        }

        return $scopes;
    }
}
