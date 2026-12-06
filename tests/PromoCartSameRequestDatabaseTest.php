<?php

namespace Modules\Sviat\Promo;

use Aura\Sql\ExtendedPdo;
use Okay\Core\Cart;
use Okay\Core\Classes\Discount;
use Okay\Core\Classes\Purchase;
use Okay\Core\Config;
use Okay\Core\Discounts;
use Okay\Core\EntityFactory;
use Okay\Core\FrontTranslations;
use Okay\Core\Modules\Extender\ChainExtender;
use Okay\Core\Modules\Extender\ExtensionInterface;
use Okay\Core\ServiceLocator;
use Okay\Core\Settings;
use Okay\Helpers\DiscountsHelper;
use Okay\Helpers\MainHelper;
use Okay\Helpers\MoneyHelper;
use Okay\Helpers\ProductsHelper;
use Okay\Modules\Sviat\Promo\Entities\PromoCampaignEntity;
use Okay\Modules\Sviat\Promo\Extenders\PromoCartHooks;
use Okay\Modules\Sviat\Promo\Integration\CartRewards;
use Okay\Modules\Sviat\Promo\Services\CartDiscountPipeline;
use Okay\Modules\Sviat\Promo\Services\PromotionEligibility;
use PHPUnit\Framework\TestCase;

/**
 * Кількість змінюється в тому самому запиті (Cart::updateItem після того, як кошик уже
 * порахували): рішення Promo мусять бути ті самі, що в новому запиті з цими кількостями.
 * Інакше прив'язка знижки (attachDiscounts) бачить суми попереднього проходу, а резервний
 * крок після знижок — нові, і вони вирішують по-різному.
 *
 * Лише Promo, без інших модулів. Фікстури в транзакції, що відкочується; кампанії стенда в ній
 * приховані. Без бази чи таблиць Promo тест пропускається.
 */
class PromoCartSameRequestDatabaseTest extends TestCase
{
    private const MAIN = 990_000_601;
    private const OTHER = 990_000_602;
    private const THIRD = 990_000_603;

    private ExtendedPdo $pdo;
    private string $prefix;
    private bool $inTransaction = false;
    private int $currencyId;
    /** @var array<int, int> товар → варіант */
    private array $variants = [];
    private ?array $savedTriggers = null;
    private ?array $savedSession = null;
    private ?array $savedSigns = null;
    /** @var list<string> */
    private array $addedTranslations = [];
    /** @var array<string, object|null> сервіс контейнера до підміни */
    private array $replacedServices = [];
    /** @var list<string> визначення, яких тестовий контейнер не знав */
    private array $addedDefinitions = [];

    protected function setUp(): void
    {
        if (!class_exists(PromoCartHooks::class)) {
            $this->markTestSkipped('модуля Promo немає');
        }
        try {
            $this->pdo = ServiceLocator::getInstance()->getService(ExtendedPdo::class);
            $this->prefix = (string) ServiceLocator::getInstance()->getService(Config::class)->get('db_prefix');
            $this->pdo->query("SELECT 1 FROM {$this->prefix}sviat__promos LIMIT 1");
        } catch (\Throwable $e) {
            $this->markTestSkipped('немає бази або таблиць Promo: ' . $e->getMessage());
        }
        $this->assertMatchesRegularExpression('/^[a-z0-9_]*$/i', $this->prefix);
        $this->assertSame(0, (int) $this->pdo->fetchValue(
            "SELECT COUNT(*) FROM {$this->prefix}products WHERE id IN (" . self::MAIN . ',' . self::OTHER . ',' . self::THIRD . ')'
        ), 'id товарів фікстури зайняті');

        $this->pdo->beginTransaction();
        $this->inTransaction = true;
        $this->pdo->perform("UPDATE {$this->prefix}sviat__promos SET visible = 0");

        $this->currencyId = (int) $this->pdo->fetchValue(
            "SELECT id FROM {$this->prefix}currencies WHERE rate_from = rate_to ORDER BY position, id LIMIT 1"
        );
        $this->product(self::MAIN, 500, 5);
        $this->product(self::OTHER, 380, 10);
        $this->product(self::THIRD, 100, 10);

        $this->savedSession = $_SESSION ?? [];
        $_SESSION = [];

        $locator = ServiceLocator::getInstance();
        $translations = $locator->getService(FrontTranslations::class);
        foreach (['name', 'description'] as $part) {
            $key = "discount_sviat_promo_{$part}";
            if (!isset($translations->$key)) {
                $translations->addTranslation($key, "sviat_promo {$part}");
                $this->addedTranslations[] = $key;
            }
        }
        $discounts = $locator->getService(Discounts::class);
        $this->savedSigns = new \ReflectionProperty(Discounts::class, 'signs')->getValue($discounts);
        foreach ($this->savedSigns['cart'] ?? [] as $sign) {
            foreach ([$sign->name, $sign->description] as $key) {
                if (is_string($key) && $key !== '' && !isset($translations->$key)) {
                    $translations->addTranslation($key, $key);
                    $this->addedTranslations[] = $key;
                }
            }
        }
        if (!isset($this->savedSigns['purchase']['sviat_promo'])) {
            $discounts->registerPurchaseSign('sviat_promo', 'discount_sviat_promo_name', 'discount_sviat_promo_description');
        }

        $this->savedTriggers = \Closure::bind(static fn() => ChainExtender::$triggers, null, ChainExtender::class)();
    }

    protected function tearDown(): void
    {
        if ($this->savedTriggers !== null) {
            $saved = $this->savedTriggers;
            \Closure::bind(static function () use ($saved): void {
                ChainExtender::$triggers = $saved;
            }, null, ChainExtender::class)();
        }
        $locator = ServiceLocator::getInstance();
        if ($this->savedSigns !== null) {
            new \ReflectionProperty(Discounts::class, 'signs')->setValue($locator->getService(Discounts::class), $this->savedSigns);
        }
        if ($this->savedSession !== null) {
            $_SESSION = $this->savedSession;
        }
        unset($_COOKIE['shopping_cart']);
        if ($this->addedTranslations !== []) {
            $translations = $locator->getService(FrontTranslations::class);
            foreach ($this->addedTranslations as $key) {
                unset($translations->$key);
            }
        }
        $this->restoreServices();
        if ($this->inTransaction) {
            $this->pdo->rollBack();
        }
        parent::tearDown();
    }

    /**
     * Кошик 880 < 1000, «+» на основному: 1380. Прив'язка має бачити нову суму, а не 880 з
     * попереднього проходу, — інакше акцію дає резервний крок, а позиція ще й показує
     * «до акції не вистачає».
     */
    public function testMinOrderReachedByQuantityChangeInSameRequest(): void
    {
        $this->campaign(['discount_percent' => 20, 'min_order_amount' => 1000], [self::OTHER]);
        $cart = $this->cart();
        $this->request($cart, [self::MAIN => 1, self::OTHER => 1]);
        $this->assertSame([], $this->snapshot($cart)[self::OTHER]['signs'], 'до порога акції немає');

        $cart->updateItem($this->variants[self::MAIN], 2);
        $cart->get();
        $sameRequest = $this->snapshot($cart);

        $this->request($cart, [self::MAIN => 2, self::OTHER => 1]);
        $fresh = $this->snapshot($cart);

        $this->assertSame(['sviat_promo'], $fresh[self::OTHER]['signs'], 'контроль: новий запит дає акцію');
        $this->assertSame($fresh, $sameRequest);
    }

    /** Зворотний бік: кількість зменшилась нижче порога — акції немає, як і в новому запиті. */
    public function testMinOrderLostByQuantityChangeInSameRequest(): void
    {
        $this->campaign(['discount_percent' => 20, 'min_order_amount' => 1000], [self::OTHER]);
        $cart = $this->cart();
        $this->request($cart, [self::MAIN => 2, self::OTHER => 1]);
        $this->assertSame(['sviat_promo'], $this->snapshot($cart)[self::OTHER]['signs']);

        $cart->updateItem($this->variants[self::MAIN], 1);
        $cart->get();
        $sameRequest = $this->snapshot($cart);

        $this->request($cart, [self::MAIN => 1, self::OTHER => 1]);
        $fresh = $this->snapshot($cart);

        $this->assertSame([], $fresh[self::OTHER]['signs']);
        $this->assertSame($fresh, $sameRequest);
    }

    /**
     * Контракт для інших модулів: мінімальна сума — від кошика без знижок (1080 − 76 ≥ 1000), а не
     * від суми після знижок (904), яку бачить наступний прохід. Інакше інший модуль дав би позиції
     * свою знижку, а резервний крок Promo наклав би акцію поверх неї.
     */
    public function testCartRewardsDiscountedCountsMinOrderBeforeDiscounts(): void
    {
        $this->campaign(['discount_percent' => 20, 'min_order_amount' => 1000], [self::OTHER]);
        $quantity = $this->campaign(['promo_type' => PromoCampaignEntity::TYPE_QUANTITY], [self::THIRD]);
        $this->tiers($quantity, [2 => 50]);
        $cart = $this->cart();
        $this->request($cart, [self::MAIN => 1, self::OTHER => 1, self::THIRD => 2]);
        $eligibility = ServiceLocator::getInstance()->getService(PromotionEligibility::class);

        $this->assertSame(904.0, $eligibility->getCartSubtotal($cart), 'контроль: сума після знижок нижча за поріг');
        $this->assertSame([self::OTHER => true, self::THIRD => true], new CartRewards($eligibility)->productIdsDiscounted($cart));
        $this->assertSame(904.0, $eligibility->getCartSubtotal($cart), 'режим суми без знижок не переживає виклику');
    }

    /**
     * Фіксована 400 з порогом 850 не діє на позицію за 380, а її поріг Promo рахує від суми після
     * своїх знижок (400 + 380 < 850): позиція отримує наступну кампанію, 20 %. Контракт рахує поріг
     * від суми без знижок (880), тож бачить фіксовану першою — і мусить шукати далі, інакше інший
     * модуль дав би позиції свою знижку, а резервний крок Promo наклав би 20 % поверх.
     */
    public function testCartRewardsDiscountedLooksPastFixedAbovePrice(): void
    {
        $this->campaign(['promo_type' => PromoCampaignEntity::TYPE_FIXED, 'discount_fixed' => 400, 'min_order_amount' => 850, 'position' => 0], [self::OTHER]);
        $this->campaign(['discount_percent' => 20, 'position' => 1], [self::MAIN, self::OTHER]);
        $cart = $this->cart();
        $this->request($cart, [self::MAIN => 1, self::OTHER => 1]);

        $this->assertSame(['sviat_promo'], $this->snapshot($cart)[self::OTHER]['signs'], 'контроль: Promo дає позиції 20 %');
        $this->assertSame(304.0, $this->snapshot($cart)[self::OTHER]['price']);
        $eligibility = ServiceLocator::getInstance()->getService(PromotionEligibility::class);
        $this->assertSame([self::MAIN => true, self::OTHER => true], new CartRewards($eligibility)->productIdsDiscounted($cart));
    }

    /** Свіжий кошик без змін кількості: повторний перерахунок у тому самому запиті нічого не міняє. */
    public function testRecountWithoutChangeKeepsDecisions(): void
    {
        $this->campaign(['discount_percent' => 20, 'min_order_amount' => 1000], [self::OTHER]);
        $cart = $this->cart();
        $this->request($cart, [self::MAIN => 2, self::OTHER => 1]);
        $before = $this->snapshot($cart);

        $cart->updateItem($this->variants[self::MAIN], 2);
        $cart->get();

        $this->assertSame($before, $this->snapshot($cart));
    }

    /**
     * Знижка за кількістю залежить від кількості, тож ціна одиниці з попереднього проходу для
     * нової кількості не годиться: 3 шт. по −30 % → 2 шт. по −10 %. Сума кошика з -30 % на двох
     * (240) нижча за поріг 250, а свіжа (280–300) — ні.
     */
    public function testQuantityTierLineChangedInSameRequest(): void
    {
        $this->pdo->perform("UPDATE {$this->prefix}variants SET price = 100 WHERE id = :id", ['id' => $this->variants[self::MAIN]]);
        $campaign = $this->campaign(['promo_type' => PromoCampaignEntity::TYPE_QUANTITY, 'min_order_amount' => 250], [self::MAIN]);
        $this->tiers($campaign, [2 => 10, 3 => 30]);
        $cart = $this->cart();
        $this->request($cart, [self::MAIN => 3, self::THIRD => 1]);
        $this->assertSame(['sviat_promo'], $this->snapshot($cart)[self::MAIN]['signs']);
        $this->assertSame(70.0, $this->snapshot($cart)[self::MAIN]['price']);

        $cart->updateItem($this->variants[self::MAIN], 2);
        $cart->get();
        $sameRequest = $this->snapshot($cart);

        $this->request($cart, [self::MAIN => 2, self::THIRD => 1]);
        $fresh = $this->snapshot($cart);

        $this->assertSame(90.0, $fresh[self::MAIN]['price'], 'контроль: новий запит дає −10 %');
        $this->assertSame($fresh, $sameRequest);
    }

    /**
     * Зміна однієї позиції міняє знижку іншої: поріг акції за кількістю рахує одиниці обох.
     * Основний (кількість не мінялась) після «−» на іншому дорожчає з −30 % до −10 %, тож сума з
     * попереднього проходу (250) нижча за поріг 260 акції на третьому товарі, а новий запит його дає.
     */
    public function testOtherLineDiscountChangedInSameRequest(): void
    {
        $this->pdo->perform("UPDATE {$this->prefix}variants SET price = 100 WHERE id IN (:a, :b)", ['a' => $this->variants[self::MAIN], 'b' => $this->variants[self::OTHER]]);
        $quantity = $this->campaign(['promo_type' => PromoCampaignEntity::TYPE_QUANTITY], [self::MAIN, self::OTHER]);
        $this->tiers($quantity, [2 => 10, 3 => 30]);
        $this->campaign(['discount_percent' => 20, 'min_order_amount' => 260], [self::THIRD]);
        $cart = $this->cart();
        $this->request($cart, [self::MAIN => 1, self::OTHER => 2, self::THIRD => 1]);
        $this->assertSame(['sviat_promo'], $this->snapshot($cart)[self::THIRD]['signs']);

        $cart->updateItem($this->variants[self::OTHER], 1);
        $cart->get();
        $sameRequest = $this->snapshot($cart);

        $this->request($cart, [self::MAIN => 1, self::OTHER => 1, self::THIRD => 1]);
        $fresh = $this->snapshot($cart);

        $this->assertSame(['sviat_promo'], $fresh[self::THIRD]['signs'], 'контроль: новий запит дає акцію');
        $this->assertSame($fresh, $sameRequest);
    }

    /** Товар доданий у тому самому запиті (Cart::addItem): рішення як у новому запиті. */
    public function testItemAddedInSameRequest(): void
    {
        $this->pdo->perform("UPDATE {$this->prefix}variants SET price = 100 WHERE id IN (:a, :b)", ['a' => $this->variants[self::MAIN], 'b' => $this->variants[self::OTHER]]);
        $quantity = $this->campaign(['promo_type' => PromoCampaignEntity::TYPE_QUANTITY], [self::MAIN, self::OTHER]);
        $this->tiers($quantity, [2 => 30]);
        $this->campaign(['discount_percent' => 20, 'min_order_amount' => 260], [self::THIRD]);
        $cart = $this->cart();
        $this->request($cart, [self::MAIN => 2, self::OTHER => 1]);

        $cart->addItem($this->variants[self::THIRD], 1);
        $cart->get();
        $sameRequest = $this->snapshot($cart);

        $this->request($cart, [self::MAIN => 2, self::OTHER => 1, self::THIRD => 1]);

        $this->assertSame($this->snapshot($cart), $sameRequest);
    }

    /**
     * 3=2 лише з Promo: за кожні дві оплачені одиниці області дії — одна безкоштовна, найдешевша.
     * Закріплює поведінку Promo 2.2.2 для безкоштовних позицій.
     */
    public function testThreeForTwoFreeLines(): void
    {
        $this->campaign(['promo_type' => PromoCampaignEntity::TYPE_BUNDLE_3X2], [self::MAIN, self::OTHER, self::THIRD]);
        $cart = $this->cart();

        $this->request($cart, [self::MAIN => 1]);
        $this->assertSame([], $this->freeLines($cart), 'одна одиниця — безкоштовної немає');

        $this->request($cart, [self::MAIN => 1, self::OTHER => 1, self::THIRD => 3]);
        $this->assertSame([[self::THIRD, 2, 100.0]], $this->freeLines($cart), 'п\'ять оплачених — дві безкоштовні, найдешевші');

        $this->request($cart, [self::MAIN => 2, self::OTHER => 3]);
        $this->assertSame([[self::OTHER, 2, 380.0]], $this->freeLines($cart));

        $this->request($cart, [self::MAIN => 1, self::THIRD => 1]);
        $this->assertSame([[self::THIRD, 1, 100.0]], $this->freeLines($cart));
        $this->assertSame(600.0, (float) $cart->total_price, 'безкоштовна позиція нічого не коштує');
    }

    /**
     * Кампанія 3=2 зникла між двома Cart::get одного запиту: безкоштовні позиції прибрано, і кошик
     * перераховано — кількість товарів без них.
     */
    public function testFreeLinesDroppedWhenBundleCampaignGone(): void
    {
        $this->campaign(['promo_type' => PromoCampaignEntity::TYPE_BUNDLE_3X2], [self::MAIN]);
        $cart = $this->cart();
        $this->request($cart, [self::MAIN => 2]);
        $this->assertSame([[self::MAIN, 1, 500.0]], $this->freeLines($cart));
        $this->assertSame(3, (int) $cart->total_products);

        $this->pdo->perform("UPDATE {$this->prefix}sviat__promos SET visible = 0");
        $cart->get();

        $this->assertSame([], $this->freeLines($cart));
        $this->assertSame(2, (int) $cart->total_products);
    }

    /** @return list<array{int, int, float}> товар, кількість, ціна, за яку одиниця безкоштовна */
    private function freeLines(Cart $cart): array
    {
        $lines = [];
        foreach ($cart->purchases as $purchase) {
            if (!empty($purchase->meta->sviat_promo_bundle_free)) {
                $this->assertSame(0.0, (float) $purchase->meta->total_price);
                $lines[] = [(int) $purchase->product_id, (int) $purchase->amount, round((float) $purchase->variant->gift_price, 2)];
            }
        }

        return $lines;
    }

    /**
     * Що бачить покупець і що піде в замовлення, плюс рішення прив'язки (availableDiscounts):
     * та сама ціна, отримана іншим шляхом, теж розбіжність.
     *
     * @return array<int, array{amount:int, signs:list<string>, price:float, attached:bool, notice:bool}>
     */
    private function snapshot(Cart $cart): array
    {
        $lines = [];
        foreach ($cart->purchases as $purchase) {
            if (!empty($purchase->variant->gift_product_id)) {
                continue;
            }
            $lines[(int) $purchase->product_id] = [
                'amount' => (int) $purchase->amount,
                'signs' => array_map(static fn(Discount $d) => (string) $d->sign, array_values((array) $purchase->discounts)),
                'price' => round((float) $purchase->price, 2),
                'attached' => isset($purchase->availableDiscounts['sviat_promo']),
                'notice' => !empty($purchase->meta->sviat_promo_min_order_notice),
            ];
        }
        ksort($lines);

        return $lines;
    }

    /**
     * Новий запит: позиції із сесії й Cart::get, як у контролері.
     *
     * @param array<int, int> $amounts товар → кількість
     */
    private function request(Cart $cart, array $amounts): void
    {
        $_SESSION['shopping_cart'] = [];
        foreach ($amounts as $productId => $amount) {
            $_SESSION['shopping_cart'][$this->variants[$productId]] = $amount;
        }
        $cart->getPurchases($_SESSION['shopping_cart']);
        $cart->get();
    }

    private function cart(): Cart
    {
        $locator = ServiceLocator::getInstance();
        $entityFactory = $locator->getService(EntityFactory::class);
        $discountsHelper = $locator->getService(DiscountsHelper::class);

        $cart = new Cart(
            $entityFactory,
            $locator->getService(Settings::class),
            $locator->getService(ProductsHelper::class),
            $locator->getService(MoneyHelper::class),
            $locator->getService(MainHelper::class),
            $locator->getService(Discounts::class),
            $discountsHelper,
        );

        $eligibility = new PromotionEligibility($entityFactory);
        $this->replaceService(PromotionEligibility::class, $eligibility);
        $this->replaceService(PromoCartHooks::class, new PromoCartHooks(
            $entityFactory,
            $locator->getService(ProductsHelper::class),
            $cart,
            new CartDiscountPipeline($entityFactory, $eligibility, $discountsHelper),
            $eligibility,
            $locator->getService(FrontTranslations::class),
        ));

        $chain = new ChainExtender();
        $chain->newExtension(DiscountsHelper::class, 'getPurchaseSets', PromoOnlySets::class, 'sets');
        $chain->newExtension(Cart::class, 'attachDiscounts', PromoCartHooks::class, 'attachSviatPromoPurchaseDiscounts');
        $chain->newExtension(DiscountsHelper::class, 'getPurchaseSets', PromoCartHooks::class, 'prependSviatPromoPurchaseSet');
        $chain->newExtension(Cart::class, 'applyPurchasesDiscounts', PromoCartHooks::class, 'applySviatPromosToPurchases');
        $chain->newExtension(Cart::class, 'get', PromoCartHooks::class, 'addPromoGiftPurchases');

        return $cart;
    }

    /** Розширення кошика ChainExtender бере з контейнера, а модулі в тестах не стартують. */
    private function replaceService(string $id, object $service): void
    {
        $container = new \ReflectionProperty(ServiceLocator::class, 'DI')->getValue(ServiceLocator::getInstance());
        $store = new \ReflectionProperty($container, 'serviceStore');
        $current = $store->getValue($container);
        if (!array_key_exists($id, $this->replacedServices)) {
            $this->replacedServices[$id] = $current[$id] ?? null;
        }
        $current[$id] = $service;
        $store->setValue($container, $current);

        $definitions = new \ReflectionProperty($container, 'services');
        $known = $definitions->getValue($container);
        if (!isset($known[$id])) {
            $known[$id] = ['class' => $service::class];
            $definitions->setValue($container, $known);
            $this->addedDefinitions[] = $id;
        }
    }

    private function restoreServices(): void
    {
        if ($this->replacedServices === []) {
            return;
        }
        $container = new \ReflectionProperty(ServiceLocator::class, 'DI')->getValue(ServiceLocator::getInstance());
        $definitions = new \ReflectionProperty($container, 'services');
        $definitions->setValue($container, array_diff_key($definitions->getValue($container), array_flip($this->addedDefinitions)));
        $store = new \ReflectionProperty($container, 'serviceStore');
        $current = $store->getValue($container);
        foreach ($this->replacedServices as $id => $previous) {
            if ($previous === null) {
                unset($current[$id]);
            } else {
                $current[$id] = $previous;
            }
        }
        $store->setValue($container, $current);
        $this->replacedServices = [];
        $this->addedDefinitions = [];
    }

    /**
     * @param array<string, int|float|string> $fields
     * @param list<int> $productIds область дії — товари
     */
    private function campaign(array $fields, array $productIds): int
    {
        $row = $fields + [
            'promo_type' => PromoCampaignEntity::TYPE_PERCENT,
            'visible' => 1,
            'position' => 0,
            'has_date_range' => 0,
        ];
        $columns = array_keys($row);
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}sviat__promos (name, annotation, description, " . implode(', ', $columns) . ")
             VALUES ('promo-same-request-test', '', '', :" . implode(', :', $columns) . ')',
            $row
        );
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}lang_sviat__promos (lang_id, sviat_promos_id, name, annotation, description)
             SELECT id, :id, 'promo-same-request-test', '', '' FROM {$this->prefix}languages",
            ['id' => $id]
        );
        foreach ($productIds as $productId) {
            $this->pdo->perform(
                "INSERT INTO {$this->prefix}sviat__promo_object (promo_id, object_id, type, exclude) VALUES (:p, :o, 'product', 0)",
                ['p' => $id, 'o' => $productId]
            );
        }

        return $id;
    }

    /** @param array<int, float> $tiers поріг кількості → відсоток */
    private function tiers(int $campaignId, array $tiers): void
    {
        foreach ($tiers as $minQuantity => $percent) {
            $this->pdo->perform(
                "INSERT INTO {$this->prefix}sviat__promo_quantity_tiers (promo_id, min_quantity, percent) VALUES (:p, :q, :pct)",
                ['p' => $campaignId, 'q' => $minQuantity, 'pct' => $percent]
            );
        }
    }

    private function product(int $id, float $price, int $stock): void
    {
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}products (id, url, brand_id, name, visible, meta_title, meta_keywords, meta_description, external_id, main_category_id)
             VALUES (:id, :url, 0, :name, 1, '', '', '', '', 0)",
            ['id' => $id, 'url' => 'promo-same-request-test-' . $id, 'name' => 'promo-same-request-test-' . $id]
        );
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}lang_products (lang_id, product_id, name)
             SELECT id, :id, :name FROM {$this->prefix}languages",
            ['id' => $id, 'name' => 'promo-same-request-test-' . $id]
        );
        $this->pdo->perform(
            "INSERT INTO {$this->prefix}variants (product_id, sku, price, stock, position, currency_id)
             VALUES (:p, :sku, :price, :stock, 0, :currency)",
            ['p' => $id, 'sku' => 'promo-same-request-test-' . $id, 'price' => $price, 'stock' => $stock, 'currency' => $this->currencyId]
        );
        $this->variants[$id] = (int) $this->pdo->lastInsertId();
    }
}

/** Набори позиції «Замовлення → Знижки» лише з акцією Promo. */
class PromoOnlySets implements ExtensionInterface
{
    public function sets($sets): array
    {
        return [(object) ['set' => '$sviat_promo', 'partial' => false]];
    }
}
