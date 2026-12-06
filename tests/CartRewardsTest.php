<?php

namespace Modules\Sviat\Promo;

use Okay\Core\Cart;
use Okay\Core\Classes\Purchase;
use Okay\Modules\Sviat\Promo\Entities\PromoCampaignEntity;
use Okay\Modules\Sviat\Promo\Integration\CartRewards;
use Okay\Modules\Sviat\Promo\Services\PromotionEligibility;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

require_once __DIR__ . '/PromoTestCase.php';

#[AllowMockObjectsWithoutExpectations]
class CartRewardsTest extends PromoTestCase
{
    private const int BUNDLE = 7;

    public function testGiftLineRewardsItsProduct(): void
    {
        $gift = $this->line(50, 1, 0.0);
        $gift->variant->gift_product_id = 10;

        $this->assertSame([10 => true], $this->rewards([])->productIdsRewarded($this->cart([$this->line(10, 1), $gift])));
    }

    /** Дві оплачені одиниці області дії — одна безкоштовна, і заробляють її всі товари області. */
    public function testBundleRewardsWholeScopeOnceTwoUnitsPaid(): void
    {
        $cart = $this->cart([$this->line(10, 1), $this->line(20, 1), $this->line(30, 1)]);
        $rewards = $this->rewards([self::BUNDLE => [10, 20]]);

        $this->assertSame([10 => true, 20 => true], $rewards->productIdsRewarded($cart));
    }

    public function testBundleNeedsTwoPaidUnits(): void
    {
        $rewards = $this->rewards([self::BUNDLE => [10, 20]]);

        $this->assertSame([], $rewards->productIdsRewarded($this->cart([$this->line(10, 1), $this->line(30, 3)])));
        $this->assertSame([], $rewards->productIdsRewarded($this->cart([$this->line(10, 1), $this->line(20, 1, 0.0)])), 'одиниця за 0 не оплачена');
        $this->assertSame([10 => true], $rewards->productIdsRewarded($this->cart([$this->line(10, 2)])));
    }

    public function testNoActiveBundleCampaignRewardsNothing(): void
    {
        $this->assertSame([], $this->rewards([])->productIdsRewarded($this->cart([$this->line(10, 2)])));
    }

    /** Кампанії 3=2 для кошика — за правилами Promo: видимі, в датах, з набраною мінімальною сумою, за пріоритетом. */
    public function testBundleCampaignsForCart(): void
    {
        $campaigns = $this->createStub(PromoCampaignEntity::class);
        $campaigns->method('noLimit')->willReturnSelf();
        $campaigns->method('find')->willReturn([
            $this->buildPromo(['id' => 3, 'promo_type' => PromoCampaignEntity::TYPE_BUNDLE_3X2, 'position' => 2]),
            $this->buildPromo(['id' => 4, 'promo_type' => PromoCampaignEntity::TYPE_BUNDLE_3X2, 'visible' => 0]),
            $this->buildPromo(['id' => 5, 'promo_type' => PromoCampaignEntity::TYPE_BUNDLE_3X2, 'min_order_amount' => 1000]),
            $this->buildPromo(['id' => 6, 'promo_type' => PromoCampaignEntity::TYPE_BUNDLE_3X2, 'position' => 1]),
        ]);
        $eligibility = new PromotionEligibility($this->mockEntityFactory([PromoCampaignEntity::class => $campaigns]));
        $cart = $this->createStub(Cart::class);
        $cart->purchases = [$this->buildPurchase(['price' => 100, 'amount' => 2])];

        $this->assertSame([6, 3], array_map(static fn(object $c) => (int) $c->id, $eligibility->bundleCampaignsForCart($cart)));
    }

    /** Товар в акції — лише коли хоч одна з його кампаній зараз активна. */
    public function testProductIdsInActiveCampaigns(): void
    {
        $eligibility = $this->createPartialMock(PromotionEligibility::class, ['promoIdsForProduct', 'getActiveCampaigns']);
        $eligibility->method('promoIdsForProduct')->willReturnCallback(static fn(object $product) => [1 => [3], 2 => [4], 5 => []][(int) $product->id]);
        $eligibility->method('getActiveCampaigns')->willReturnCallback(
            static fn(array $ids) => array_map(static fn(int $id) => (object) ['id' => $id], array_values(array_intersect($ids, [3])))
        );
        $rewards = new CartRewards($eligibility);

        $this->assertSame([1 => true], $rewards->productIdsInCampaigns([(object) ['id' => 1], (object) ['id' => 2], (object) ['id' => 5]]));
        $this->assertSame([], $rewards->productIdsInCampaigns([(object) ['id' => 5]]));
    }

    /**
     * Перша за пріоритетом кампанія — фіксована, більша за ціну позиції: на позицію не діє, тож
     * товар зі знижкою позиції, якщо діє наступна. Мінімальна сума — від кошика без знижок, хоча
     * суми позицій після знижок уже нижчі за поріг.
     */
    public function testDiscountedLooksPastFixedAboveLinePrice(): void
    {
        $campaigns = $this->createStub(PromoCampaignEntity::class);
        $campaigns->method('noLimit')->willReturnSelf();
        $campaigns->method('find')->willReturn([
            $this->buildPromo(['id' => 1, 'promo_type' => PromoCampaignEntity::TYPE_FIXED, 'discount_percent' => null, 'discount_fixed' => 400, 'min_order_amount' => 850, 'position' => 0]),
            $this->buildPromo(['id' => 2, 'discount_percent' => 20, 'position' => 1]),
            $this->buildPromo(['id' => 3, 'promo_type' => PromoCampaignEntity::TYPE_FIXED, 'discount_percent' => null, 'discount_fixed' => 900, 'position' => 0]),
        ]);
        $scopes = [1 => [20], 2 => [10, 20], 3 => [30]];
        $eligibility = $this->getMockBuilder(PromotionEligibility::class)
            ->setConstructorArgs([$this->mockEntityFactory([PromoCampaignEntity::class => $campaigns])])
            ->onlyMethods(['purchaseMatchesCampaign'])
            ->getMock();
        $eligibility->method('purchaseMatchesCampaign')->willReturnCallback(
            static fn(Purchase $p, int $id) => in_array((int) $p->product_id, $scopes[$id] ?? [], true)
        );
        $cart = $this->cart([
            $this->buildPurchase(['product_id' => 10, 'price' => 400.0, 'undiscounted_price' => 500.0]),
            $this->buildPurchase(['product_id' => 20, 'price' => 304.0, 'undiscounted_price' => 380.0]),
            $this->buildPurchase(['product_id' => 30, 'price' => 800.0, 'undiscounted_price' => 800.0]),
        ]);

        $this->assertSame([10 => true, 20 => true], new CartRewards($eligibility)->productIdsDiscounted($cart), 'товар 30 — лише фіксована, більша за ціну');
    }

    /**
     * Справжні правила Promo (подарунок, оплачені одиниці), підмінено лише вибірку кампаній
     * і перевірку області дії — вони читають базу.
     *
     * @param array<int, list<int>> $scopes кампанія 3=2 → товари її області дії
     */
    private function rewards(array $scopes): CartRewards
    {
        $eligibility = $this->createPartialMock(PromotionEligibility::class, ['bundleCampaignsForCart', 'campaignIdsCoveringPurchase']);
        $eligibility->method('bundleCampaignsForCart')->willReturn(array_map(static fn(int $id) => (object) ['id' => $id], array_keys($scopes)));
        $eligibility->method('campaignIdsCoveringPurchase')->willReturnCallback(
            static fn(Purchase $p, array $ids) => array_values(array_filter($ids, static fn(int $id) => in_array((int) $p->product_id, $scopes[$id] ?? [], true)))
        );

        return new CartRewards($eligibility);
    }

    /** @param list<Purchase> $purchases */
    private function cart(array $purchases): Cart
    {
        $cart = $this->createStub(Cart::class);
        $cart->purchases = $purchases;

        return $cart;
    }

    private function line(int $productId, int $amount, float $price = 100.0): Purchase
    {
        return $this->buildPurchase(['product_id' => $productId, 'variant_id' => $productId * 10, 'amount' => $amount, 'price' => $price, 'undiscounted_price' => $price]);
    }
}
