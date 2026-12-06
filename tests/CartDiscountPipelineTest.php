<?php

namespace Modules\Sviat\Promo;

use Okay\Core\Cart;
use Okay\Entities\CurrenciesEntity;
use Okay\Helpers\DiscountsHelper;
use Okay\Modules\Sviat\Promo\Services\CartDiscountPipeline;
use Okay\Modules\Sviat\Promo\Services\PromotionEligibility;

require_once __DIR__ . '/PromoTestCase.php';

class CartDiscountPipelineTest extends PromoTestCase
{
    private function makePipeline(int $cents): CartDiscountPipeline
    {
        $eligibility = $this->createStub(PromotionEligibility::class);
        $eligibility->method('lineIsBonusGift')->willReturn(false);
        $factory = $this->mockEntityFactory([
            CurrenciesEntity::class => $this->mockCurrenciesEntity($cents),
        ]);
        return new CartDiscountPipeline($factory, $eligibility, $this->createStub(DiscountsHelper::class));
    }

    private function invokeNormalize(CartDiscountPipeline $pipeline, Cart $cart): void
    {
        $ref = new \ReflectionClass($pipeline);
        $m = self::accessible($ref->getMethod('normalizeAppliedPromoRounding'));
        $m->invoke($pipeline, $cart);
    }

    public function testNormalizeRoundsLineToCentsZero(): void
    {
        $pipeline = $this->makePipeline(0);

        $discount = $this->buildDiscount('sviat_promo', 199.99, 149.99);
        $purchase = $this->buildPurchase([
            'price' => 149.99,
            'undiscounted_price' => 199.99,
            'amount' => 2,
            'discounts' => [$discount],
        ]);
        $purchase->meta->total_price = 299.98;
        $purchase->meta->undiscounted_total_price = 399.98;

        $cart = $this->createStub(Cart::class);
        $cart->purchases = [$purchase];

        $this->invokeNormalize($pipeline, $cart);

        self::assertSame(300.0, $purchase->meta->total_price);
        self::assertSame(150.0, $purchase->price);
        self::assertSame(200.0, $discount->priceBeforeDiscount);
        self::assertSame(150.0, $discount->priceAfterDiscount);
    }

    public function testNormalizeKeepsTwoDecimalsWhenCentsTwo(): void
    {
        $pipeline = $this->makePipeline(2);

        $discount = $this->buildDiscount('sviat_promo', 199.99, 149.99);
        $purchase = $this->buildPurchase([
            'price' => 149.99,
            'undiscounted_price' => 199.99,
            'amount' => 2,
            'discounts' => [$discount],
        ]);
        $purchase->meta->total_price = 299.98;
        $purchase->meta->undiscounted_total_price = 399.98;

        $cart = $this->createStub(Cart::class);
        $cart->purchases = [$purchase];

        $this->invokeNormalize($pipeline, $cart);

        self::assertSame(299.98, $purchase->meta->total_price);
        self::assertSame(149.99, $purchase->price);
    }

    public function testNormalizeSkipsPurchaseWithoutSviatPromoDiscount(): void
    {
        $pipeline = $this->makePipeline(0);

        $purchase = $this->buildPurchase([
            'price' => 149.99,
            'amount' => 1,
            'discounts' => [],
        ]);
        $purchase->meta->total_price = 149.99;

        $cart = $this->createStub(Cart::class);
        $cart->purchases = [$purchase];

        $this->invokeNormalize($pipeline, $cart);

        self::assertSame(149.99, $purchase->meta->total_price);
        self::assertSame(149.99, $purchase->price);
    }

    /** Запасний шлях будував знижку без type: INSERT у ok_discounts падав на NOT NULL. */
    public function testAvailableDiscountCarriesTypeAndValue(): void
    {
        $pipeline = $this->makePipeline(2);

        $percent = $pipeline->availablePurchaseDiscount((object) ['name' => 'A', 'promo_type' => 'percent', 'discount_percent' => 7], 100.0);
        self::assertSame(['percent', 7.0, 'discount_sviat_promo_name'], [$percent->type, $percent->value, $percent->name]);

        $fixed = $pipeline->availablePurchaseDiscount((object) ['name' => 'B', 'promo_type' => 'fixed', 'discount_fixed' => 30], 100.0);
        self::assertSame(['absolute', 30.0], [$fixed->type, $fixed->value]);

        self::assertNull($pipeline->availablePurchaseDiscount((object) ['name' => 'C', 'promo_type' => 'fixed', 'discount_fixed' => 300], 100.0));
        self::assertNull($pipeline->availablePurchaseDiscount((object) ['name' => 'D', 'promo_type' => 'gift'], 100.0));
    }

    /**
     * Резервна знижка на одній позиції, коли ядро вже зібрало sviat_promo з іншої в підсумок
     * кошика (stdClass, Purchase::collectAppliedTotalDiscount). Раніше це падало TypeError.
     */
    public function testFallbackBesideCoreAppliedPromo(): void
    {
        $promo = $this->buildPromo(['discount_percent' => 20]);
        $eligibility = $this->createStub(PromotionEligibility::class);
        $eligibility->method('lineIsBonusGift')->willReturn(false);
        $eligibility->method('pickBestDiscountCampaignForPurchase')->willReturn($promo);
        $pipeline = new CartDiscountPipeline(
            $this->mockEntityFactory([CurrenciesEntity::class => $this->mockCurrenciesEntity(2)]),
            $eligibility,
            $this->createStub(DiscountsHelper::class)
        );

        $applied = $this->buildPurchase(['price' => 80, 'undiscounted_price' => 100, 'discounts' => [$this->buildDiscount('sviat_promo', 100, 80)]]);
        $fallback = $this->buildPurchase(['product_id' => 2, 'variant_id' => 2]);
        $cart = $this->createStub(Cart::class);
        $cart->purchases = [$applied, $fallback];
        $cart->total_purchases_discounts = ['sviat_promo' => (object) (array) $this->buildDiscount('sviat_promo', 100, 80)];

        $m = self::accessible(new \ReflectionMethod($pipeline, 'applyPercentAndFixedFallback'));
        $m->invoke($pipeline, $cart, [$promo]);
        self::accessible(new \ReflectionMethod($pipeline, 'rebuildSviatPromoTotals'))->invoke($pipeline, $cart);

        self::assertSame(80.0, (float) $fallback->price);
        self::assertSame(40.0, (float) $cart->total_purchases_discounts['sviat_promo']->absoluteDiscount);
    }
}
