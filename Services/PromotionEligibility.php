<?php

namespace Okay\Modules\Sviat\Promo\Services;

use Okay\Core\Cart;
use Okay\Core\Classes\Purchase;
use Okay\Core\EntityFactory;
use Okay\Entities\CategoriesEntity;
use Okay\Entities\FeaturesValuesEntity;
use Okay\Entities\ProductsEntity;
use Okay\Modules\Sviat\Promo\Entities\PromoCampaignEntity;
use Okay\Modules\Sviat\Promo\Entities\PromoScopeEntity;
use Okay\Modules\Sviat\Promo\Entities\PromoQuantityTierEntity;

/**
 * Перевіряє дати, мінімальну суму, поріг ціни товару та відповідність товарів умовам кампанії.
 */
class PromotionEligibility
{
    private $entityFactory;

    /** @var array<int, array<int, object>> */
    private $scopeCache = [];

    /** @var array<int, array<int, object>> */
    private $quantityTiersCache = [];

    /** @var array<int, object> */
    private $productCache = [];

    /** @var array<int, int[]> */
    private $featureValueCache = [];

    /** @var array<int, int> campaignId => exclude_no_image flag */
    private $excludeNoImageCache = [];

    /** @var array<int, int[]> productId => category_id[] з __products_categories */
    private $categoryRowsCache = [];

    /** @var array<int, int[]> productId => promo_id[], заповнюється префетчем */
    private $promoIdsCache = [];

    /** @var array<int, object|false> campaignId => рядок кампанії, false = відомо відсутня */
    private $campaignCache = [];

    /** @var array<int, int> productId => main_image_id зі списку */
    private $mainImageIdCache = [];

    /** @var array<int, object> товари поточного списку (можуть бути урізані) */
    private $listProducts = [];

    /** Таблиця скопів завелика — префетч вимкнено до кінця запиту. */
    private $scopePrefetchDisabled = false;

    /** Чи $scopeCache містить УСІ рядки скопів, а не лише запитані кампанії. */
    private $scopeCacheComplete = false;

    /** Захист від рекурсії: префетч сам смикає getList, який знову кличе префетч. */
    private $prefetching = false;

    /** Мінімальна сума кампаній — від кошика без знижок ({@see withMinOrderFromBaseSubtotal}). */
    private $minOrderFromBaseSubtotal = false;

    /**
     * Понад стільки рядків таблицю скопів цілком не читаємо. Реально їх
     * одиниці — це запобіжник, а не робочий режим.
     */
    private const int MAX_PREFETCHED_SCOPE_ROWS = 5000;

    private const string PRICED_CART_META = 'sviat_promo_priced_cart';

    /** @var \Closure(): int */
    private $clock;

    /** @var array<int, object>|null кампанії поточного перерахунку кошика, null — ще не читалися */
    private $cartCampaigns = null;

    /** @var int|null момент поточного перерахунку кошика, null — ще не взято */
    private $cartNow = null;

    /** Скільки {@see keepingCartCampaigns} зараз виконується. */
    private $cartCampaignsKept = 0;

    /** @param (\Closure(): int)|null $clock unix-час; null — time() */
    public function __construct(EntityFactory $entityFactory, ?\Closure $clock = null)
    {
        $this->entityFactory = $entityFactory;
        $this->clock = $clock ?? static fn(): int => time();
    }

    /** Кампанії й поточний момент прочитаються заново. */
    private function refreshCartCampaigns(): void
    {
        $this->cartCampaigns = null;
        $this->cartNow = null;
    }

    /**
     * Початок Cart::get чи Cart::updateTotals: свіжий знімок, тож довгий CLI-процес не працює на застарілому.
     * Усередині {@see keepingCartCampaigns} знімок лишається.
     */
    public function beginCartRecalculation(): void
    {
        if ($this->cartCampaignsKept === 0) {
            $this->refreshCartCampaigns();
        }
    }

    /**
     * Виконує $step на поточному знімку, включно з вкладеними Cart::updateTotals. Cart::get додає
     * подарунки й безкоштовні одиниці 3=2 за знімком і перераховує кошик: на новому знімку контракт
     * уже не бачив би 3=2, і знижка набору лягла б поруч із безкоштовною одиницею.
     *
     * @template T
     * @param \Closure(): T $step
     * @return T
     */
    public function keepingCartCampaigns(\Closure $step)
    {
        $this->cartCampaigns();
        $this->cartCampaignsKept++;
        try {
            return $step();
        } finally {
            $this->cartCampaignsKept--;
        }
    }

    /**
     * Видимі активні кампанії кошика за пріоритетом — одна вибірка на перерахунок, на один момент
     * ({@see cartNow}) і в SQL, і в PHP. Їх читають attach Promo, контракт CartRewards і резервний
     * крок: прочитані кожен своїм запитом, вони розійшлися б, коли акція починається, закінчується
     * чи зберігається посеред перерахунку, і знижка набору лягла б під акцію.
     *
     * Новий знімок — на кожному Cart::get і на кожному перерахунку поза ним ({@see beginCartRecalculation}).
     *
     * @return array<int, object>
     */
    public function cartCampaigns(): array
    {
        if ($this->cartCampaigns === null) {
            /** @var PromoCampaignEntity $campaigns */
            $campaigns = $this->entityFactory->get(PromoCampaignEntity::class);
            $this->cartCampaigns = (array) $campaigns->noLimit()->find([
                'cart_active_at' => $this->cartNow(),
                'cart_promos' => 1,
            ]);
        }

        return $this->cartCampaigns;
    }

    /** Момент поточного перерахунку кошика: з ним звіряють дати і {@see cartCampaigns}, і кошик. */
    public function cartNow(): int
    {
        return $this->cartNow ??= ($this->clock)();
    }

    /** Кампанія зі знімка кошика; null — неактивна в цьому перерахунку. */
    public function cartCampaign(int $campaignId): ?object
    {
        foreach ($this->cartCampaigns() as $campaign) {
            if ((int) ($campaign->id ?? 0) === $campaignId) {
                return $campaign;
            }
        }

        return null;
    }

    /**
     * Готує все потрібне для цілого списку товарів сталою кількістю запитів.
     *
     * Без цього кожна картка коштувала ~5 SQL (категорії, значення
     * характеристик, два запити по скопах, вибірка кампаній), тобто на
     * каталозі з 24 товарів — близько 120 запитів.
     *
     * @param array<int|string, mixed> $products масив товарів із getList()
     */
    public function prefetchForProducts(array $products): void
    {
        if ($this->prefetching) {
            return;
        }

        $productIds = [];
        foreach ($products as $product) {
            if (!is_object($product)) {
                continue;
            }
            $pid = (int) ($product->id ?? 0);
            if ($pid > 0 && !isset($this->promoIdsCache[$pid])) {
                $productIds[$pid] = $pid;
                $this->listProducts[$pid] = $product;
                // productCache свідомо не чіпаємо: він існує заради ПОВНОГО
                // рядка товару (productForPurchase), а сюди приходять об'єкти
                // з getList(), урізані за $excludedFields. Беремо лише те, що
                // нам справді треба.
                if (isset($product->main_image_id)) {
                    $this->mainImageIdCache[$pid] = (int) $product->main_image_id;
                }
            }
        }
        if ($productIds === []) {
            return;
        }

        $this->prefetching = true;
        try {
            $this->primeCategoryCache($productIds);
            $this->primeFeatureValueCache($productIds);
            if (!$this->primeScopeCache()) {
                return; // забагато скопів — лишаємось на потоварному шляху
            }

            foreach ($productIds as $pid) {
                $product = $this->listProducts[$pid] ?? null;
                $this->promoIdsCache[$pid] = $this->matchPromoIds(
                    $pid,
                    (int) ($product->brand_id ?? 0),
                    $this->categoryIdsForProduct($pid, $product),
                    $this->featureValueIdsForProduct($pid)
                );
            }
        } finally {
            $this->prefetching = false;
        }
    }

    /**
     * @param array<int, int> $productIds
     */
    private function primeCategoryCache(array $productIds): void
    {
        $missing = array_values(array_diff($productIds, array_keys($this->categoryRowsCache)));
        if ($missing === []) {
            return;
        }
        // Порожній фільтр у getProductCategories() віддає ВСЮ таблицю зв'язків.
        foreach ($missing as $pid) {
            $this->categoryRowsCache[$pid] = [];
        }

        /** @var CategoriesEntity $categories */
        $categories = $this->entityFactory->get(CategoriesEntity::class);
        foreach ($categories->getProductCategories($missing) as $row) {
            $pid = (int) ($row->product_id ?? 0);
            if ($pid > 0 && !empty($row->category_id)) {
                $this->categoryRowsCache[$pid][] = (int) $row->category_id;
            }
        }
    }

    /**
     * @param array<int, int> $productIds
     */
    private function primeFeatureValueCache(array $productIds): void
    {
        $missing = array_values(array_diff($productIds, array_keys($this->featureValueCache)));
        if ($missing === []) {
            return;
        }
        foreach ($missing as $pid) {
            $this->featureValueCache[$pid] = [];
        }

        /** @var FeaturesValuesEntity $fve */
        $fve = $this->entityFactory->get(FeaturesValuesEntity::class);
        foreach ($fve->getProductValuesIds($missing) as $row) {
            $pid = (int) ($row->product_id ?? 0);
            if ($pid > 0 && !empty($row->value_id)) {
                $this->featureValueCache[$pid][] = (int) $row->value_id;
            }
        }
    }

    /**
     * Читає таблицю скопів цілком. Коли вона в пам'яті, потоварний
     * пре-фільтр «кандидатів» (два SQL на товар) стає непотрібним: він
     * існував лише щоб не сканувати скопи.
     *
     * @return bool чи вдалося (false — таблиця завелика)
     */
    private function primeScopeCache(): bool
    {
        if ($this->scopeCacheComplete) {
            return true;
        }
        if ($this->scopePrefetchDisabled) {
            return false;
        }

        /** @var PromoScopeEntity $scope */
        $scope = $this->entityFactory->get(PromoScopeEntity::class);

        // Стелю перевіряємо зайвим рядком у вибірці, а не через count(): у
        // sviat__promo_object немає колонки id, а Entity::count() рахує саме
        // COUNT(DISTINCT alias.id).
        $rows = $scope->find(['limit' => self::MAX_PREFETCHED_SCOPE_ROWS + 1]);
        if (count($rows) > self::MAX_PREFETCHED_SCOPE_ROWS) {
            // Запам'ятовуємо рішення: інакше кожен блок товарів на головній
            // платив би за власну перевірку поверх потоварного шляху.
            $this->scopePrefetchDisabled = true;
            return false;
        }

        $grouped = [];
        foreach ($rows as $row) {
            $promoId = (int) ($row->promo_id ?? 0);
            if ($promoId > 0) {
                $grouped[$promoId][] = $row;
            }
        }
        $this->scopeCache = $grouped;
        $this->scopeCacheComplete = true;

        if ($grouped !== []) {
            /** @var PromoCampaignEntity $campaigns */
            $campaigns = $this->entityFactory->get(PromoCampaignEntity::class);
            foreach ($campaigns->noLimit()->find(['id' => array_keys($grouped), 'admin_list' => 1]) as $campaign) {
                if (!empty($campaign->id)) {
                    $this->excludeNoImageCache[(int) $campaign->id] = (int) ($campaign->exclude_no_image ?? 0);
                    $this->campaignCache[(int) $campaign->id] = $campaign;
                }
            }
            // Скоп без кампанії — позначаємо як відомо відсутню, інакше
            // getActiveCampaigns() щоразу відкочувався б на запит.
            foreach (array_keys($grouped) as $promoId) {
                if (!array_key_exists($promoId, $this->campaignCache)) {
                    $this->campaignCache[$promoId] = false;
                }
            }
        }

        return true;
    }

    /**
     * @return array<int, int>
     */
    private function matchPromoIds(int $productId, int $brandId, array $categoryIds, array $productValueIds): array
    {
        $matched = [];
        foreach (array_keys($this->scopeCache) as $promoId) {
            if ($this->productMatchesCampaignByData((int) $promoId, $productId, $brandId, $categoryIds, $productValueIds)) {
                $matched[] = (int) $promoId;
            }
        }

        return $matched;
    }

    /**
     * @param mixed $raw значення з БД / об'єкта
     */
    private function normalizePromoType($raw): string
    {
        return strtolower(trim((string) $raw));
    }

    public function resetCache(): void
    {
        $this->scopeCache        = [];
        $this->quantityTiersCache = [];
        $this->productCache      = [];
        $this->featureValueCache = [];
        $this->excludeNoImageCache = [];
        $this->categoryRowsCache = [];
        $this->promoIdsCache     = [];
        $this->campaignCache     = [];
        $this->mainImageIdCache  = [];
        $this->listProducts      = [];
        $this->scopeCacheComplete = false;
        $this->scopePrefetchDisabled = false;
    }

    /**
     * Повний рядок товару з БД для перевірки скопу
     * (у кошику об'єкт product інколи «урізаний»).
     */
    private function productForPurchase(Purchase $purchase): object
    {
        $pid = (int) $purchase->product_id;
        if ($pid < 1) {
            return $purchase->product;
        }
        if (!isset($this->productCache[$pid])) {
            /** @var ProductsEntity $products */
            $products = $this->entityFactory->get(ProductsEntity::class);
            $full = $products->get($pid);
            $this->productCache[$pid] = ($full !== null && !empty($full->id)) ? $full : $purchase->product;
        }

        return $this->productCache[$pid];
    }

    private function mainImageIdForProduct(int $productId): int
    {
        if ($productId < 1) {
            return 0;
        }
        if (isset($this->mainImageIdCache[$productId])) {
            return $this->mainImageIdCache[$productId];
        }
        $product = $this->productCache[$productId] ?? null;
        if ($product !== null) {
            return (int) ($product->main_image_id ?? 0);
        }
        /** @var ProductsEntity $products */
        $products = $this->entityFactory->get(ProductsEntity::class);
        $full = $products->get($productId);
        if ($full !== null && !empty($full->id)) {
            $this->productCache[$productId] = $full;
            return (int) ($full->main_image_id ?? 0);
        }
        return 0;
    }

    /**
     * Сума рядка ДО розрахунку знижок (Cart::attachDiscounts виконується
     * раніше, ніж Purchase::applyDiscounts). Не використовувати price чи
     * meta->total_price з попереднього перерахунку для перевірки порогів.
     */
    private function purchaseBaseLineTotal(Purchase $purchase): float
    {
        if (isset($purchase->meta->undiscounted_total_price)) {
            return max(0.0, (float) $purchase->meta->undiscounted_total_price);
        }

        return max(0.0, (float) $purchase->undiscounted_price * max(0, (int) $purchase->amount));
    }

    /** Стабільна сума для перевірки мінімуму акції під час attachDiscounts. */
    private function getCartBaseSubtotal(Cart $cart): float
    {
        $sum = 0.0;
        foreach ($cart->purchases as $purchase) {
            if (!$this->lineIsBonusGift($purchase)) {
                $sum += $this->purchaseBaseLineTotal($purchase);
            }
        }
        return $sum;
    }

    /**
     * Поточна вартість кошика: після знижок Promo, якщо вони розраховані для цього самого
     * вмісту кошика; інакше — без знижок. Не вважати незаповнені meta / price нульовим
     * замовленням, бо так виникає хибне «не вистачає 100 грн». Знижки позицій інших модулів
     * мінімальну суму акцій не зменшують (рішення власника 05.12.2026), як і купон.
     */
    public function getCartSubtotal(Cart $cart): float
    {
        if ($this->minOrderFromBaseSubtotal || !$this->discountedTotalsAreCurrent($cart)) {
            return $this->getCartBaseSubtotal($cart);
        }
        $sum = 0.0;
        foreach ($cart->purchases as $purchase) {
            if (!$this->lineIsBonusGift($purchase)) {
                $sum += max(0.0, (float) $purchase->meta->total_price + self::foreignLineDiscount($purchase));
            }
        }
        return $sum;
    }

    /** Знижки позиції з чужими знаками (не sviat_promo), на всю кількість. */
    private static function foreignLineDiscount(Purchase $purchase): float
    {
        $discount = 0.0;
        foreach ((array) $purchase->discounts as $applied) {
            if (is_object($applied) && ($applied->sign ?? '') !== 'sviat_promo') {
                $discount += (float) ($applied->absoluteDiscount ?? 0) * max(0, (int) $purchase->amount);
            }
        }

        return $discount;
    }

    /**
     * Виконує $check так, ніби знижок у кошику ще немає: мінімальну суму кампаній рахує від суми
     * без знижок. Вона не менша за суму, яку побачить будь-який прохід кошика, тож що не пройшло
     * поріг тут, не пройде його ні в attach, ні в резервному кроці, хоч би скільки разів кошик
     * перераховувався в запиті.
     *
     * Режим — прапорець спільного сервісу: finally повертає попередній стан і після винятку.
     * $check не має запускати перерахунок кошика: attach і резервний крок Promo тоді рахували б
     * поріг від суми без знижок і дали б інші ціни.
     *
     * @template T
     * @param \Closure(): T $check
     * @return T
     */
    public function withMinOrderFromBaseSubtotal(\Closure $check)
    {
        $previous = $this->minOrderFromBaseSubtotal;
        $this->minOrderFromBaseSubtotal = true;
        try {
            return $check();
        } finally {
            $this->minOrderFromBaseSubtotal = $previous;
        }
    }

    /**
     * Товари кошика, яким хоч одна кампанія може дати відсоткову, фіксовану чи кількісну знижку
     * позиції. Правило відбору те саме, що в attach і резервному кроці
     * ({@see pickBestDiscountCampaignForPurchase}), але без зупинки на кампанії, що не діє на цю
     * ціну (фіксована, більша за ціну): там, де поріг рахується від суми після знижок, вона може
     * не пройти, і Promo візьме наступну. Тому з {@see withMinOrderFromBaseSubtotal} результат
     * покриває кожну кампанію, яку Promo застосує в будь-якому проході.
     *
     * @return array<int, true> id товарів
     */
    public function productIdsWithLineDiscount(Cart $cart): array
    {
        $promos = $this->cartCampaigns();
        $productIds = [];
        if ($promos === []) {
            return $productIds;
        }
        foreach ($cart->purchases as $purchase) {
            if ($this->lineIsBonusGift($purchase)) {
                continue;
            }
            $remaining = $promos;
            while (($promo = $this->pickBestDiscountCampaignForPurchase($purchase, $cart, $remaining)) !== null) {
                if (!$this->fixedAbovePrice($promo, $purchase)) {
                    $productIds[(int) $purchase->product_id] = true;
                    break;
                }
                $remaining = array_filter($remaining, static fn(object $candidate): bool => (int) $candidate->id !== (int) $promo->id);
            }
        }

        return $productIds;
    }

    /** Фіксована знижка, більша за ціну позиції: Promo її не дає (availablePurchaseDiscount). */
    private function fixedAbovePrice(object $promo, Purchase $purchase): bool
    {
        return $this->normalizePromoType($promo->promo_type ?? '') === PromoCampaignEntity::TYPE_FIXED
            && (float) $purchase->undiscounted_price < (float) ($promo->discount_fixed ?? 0);
    }

    /**
     * Запам'ятовує, для якого вмісту кошика пораховано meta->total_price позицій.
     * Викликати щоразу, коли знижки позицій щойно перераховано.
     */
    public function rememberPricedCart(Cart $cart): void
    {
        $contents = $this->cartContents($cart);
        foreach ($cart->purchases as $purchase) {
            $purchase->meta->{self::PRICED_CART_META} = $contents;
        }
    }

    /**
     * Чи meta->total_price усіх позицій пораховано для теперішнього вмісту кошика.
     * Cart::updateItem / addItem / deleteItem у тому самому запиті міняють вміст, а суми
     * лишаються від попереднього проходу до Purchase::applyDiscounts. Знижка позиції може
     * залежати від інших (поріг акції за кількістю, покриття набору), тож тоді всі суми
     * беремо без знижок — як новий запит у першому проході.
     */
    private function discountedTotalsAreCurrent(Cart $cart): bool
    {
        $contents = null;
        foreach ($cart->purchases as $purchase) {
            if ($this->lineIsBonusGift($purchase)) {
                continue;
            }
            if (!isset($purchase->meta->total_price)) {
                return false;
            }
            $pricedFor = $purchase->meta->{self::PRICED_CART_META} ?? null;
            if ($pricedFor !== null && $pricedFor !== ($contents ??= $this->cartContents($cart))) {
                return false;
            }
        }

        return true;
    }

    /** Варіанти й кількості позицій, без подарунків: їх додає й рахує сам Promo. */
    private function cartContents(Cart $cart): string
    {
        $contents = [];
        foreach ($cart->purchases as $purchase) {
            if (!$this->lineIsBonusGift($purchase)) {
                $contents[] = (int) $purchase->variant_id . ':' . (int) $purchase->amount;
            }
        }
        sort($contents);

        return implode(',', $contents);
    }

    public function lineIsBonusGift(Purchase $purchase): bool
    {
        return !empty($purchase->variant->gift_product_id);
    }

    /**
     * Розбирає дату/час закінчення акції. Тепер зберігається повний datetime («Y-m-d H:i:s»),
     * тому просто конвертуємо через strtotime без приведення до кінця дня.
     *
     * @param mixed $dateEnd значення з БД
     */
    private function endOfPromoDayTimestamp($dateEnd): ?int
    {
        $s = trim((string) $dateEnd);
        if ($s === '') {
            return null;
        }
        $t = strtotime($s);
        return $t !== false ? $t : null;
    }

    private function excludeNoImageForCampaign(int $campaignId): bool
    {
        if (!isset($this->excludeNoImageCache[$campaignId])) {
            /** @var PromoCampaignEntity $campaignsEntity */
            $campaignsEntity = $this->entityFactory->get(PromoCampaignEntity::class);
            $campaign = $campaignsEntity->findOne(['id' => $campaignId, 'admin_list' => 1]);
            $this->excludeNoImageCache[$campaignId] = (int) ($campaign->exclude_no_image ?? 0);
        }
        return $this->excludeNoImageCache[$campaignId] === 1;
    }

    /**
     * Чи кампанія показується на вітрині: лише visible=1 (без винятку для адміна).
     */
    public function campaignVisibleOnStorefront(object $campaign): bool
    {
        return (int) ($campaign->visible ?? 0) === 1;
    }

    /** @param int|null $now unix-час; у кошику — {@see cartNow}, null — зараз */
    public function campaignDatesOk(object $campaign, ?int $now = null): bool
    {
        if (empty($campaign->has_date_range)) {
            return true;
        }
        $now ??= ($this->clock)();
        if (!empty($campaign->date_start)) {
            $startTs = strtotime((string) $campaign->date_start);
            if ($startTs !== false && $startTs > $now) {
                return false;
            }
        }
        if (!empty($campaign->date_end)) {
            $endTs = $this->endOfPromoDayTimestamp($campaign->date_end);
            if ($endTs !== null && $endTs < $now) {
                return false;
            }
        }

        return true;
    }

    /**
     * Порівняння для usort: спочатку position ASC, потім id ASC.
     */
    private function compareCampaignsByPriority(object $a, object $b): int
    {
        $pa = (int) ($a->position ?? 0);
        $pb = (int) ($b->position ?? 0);
        if ($pa !== $pb) {
            return $pa - $pb;
        }

        return (int) $a->id - (int) $b->id;
    }

    /**
     * Відсоток порогу акції «за кількістю» для позиції. Рахуються одиниці всіх
     * позицій кошика з області дії акції; подарунки й виключені товари не входять.
     */
    public function quantityPercentForPurchase(Purchase $purchase, Cart $cart, object $campaign): float
    {
        if ((string) ($campaign->promo_type ?? '') !== PromoCampaignEntity::TYPE_QUANTITY) {
            return 0.0;
        }
        $campaignId = (int) ($campaign->id ?? 0);
        if ($campaignId < 1 || $this->lineIsBonusGift($purchase) || !$this->purchaseMatchesCampaign($purchase, $campaignId)) {
            return 0.0;
        }
        $quantity = 0;
        foreach ($this->purchasesInCampaignScope($cart, $campaignId) as $item) {
            $quantity += max(0, (int) $item->amount);
        }

        return QuantityTierCalculator::percentForQuantity($this->tiersForCampaign($campaignId), $quantity);
    }

    private function tiersForCampaign(int $campaignId): array
    {
        if (!isset($this->quantityTiersCache[$campaignId])) {
            /** @var PromoQuantityTierEntity $entity */
            $entity = $this->entityFactory->get(PromoQuantityTierEntity::class);
            $this->quantityTiersCache[$campaignId] = $entity->noLimit()->find(['promo_id' => $campaignId]);
        }
        return $this->quantityTiersCache[$campaignId];
    }

    /**
     * Відсоткова/фіксована кампанія для позиції: найвищий пріоритет серед підходящих.
     *
     * @param array<int, object> $promos зазвичай find(cart_active, cart_promos)
     */
    public function pickBestDiscountCampaignForPurchase(Purchase $purchase, Cart $cart, array $promos): ?object
    {
        $candidates = [];
        foreach ($promos as $promo) {
            if (empty($promo->id)) {
                continue;
            }

            $type = $this->normalizePromoType($promo->promo_type ?? '');
            if ($type === PromoCampaignEntity::TYPE_PERCENT) {
                $pct = (float) ($promo->discount_percent ?? 0);
                if ($pct <= 0 || $pct > 100) {
                    continue;
                }
            } elseif ($type === PromoCampaignEntity::TYPE_FIXED) {
                $fixed = (float) ($promo->discount_fixed ?? 0);
                if ($fixed <= 0) {
                    continue;
                }
            } elseif ($type === PromoCampaignEntity::TYPE_QUANTITY) {
                if ($this->quantityPercentForPurchase($purchase, $cart, $promo) <= 0) {
                    continue;
                }
            } else {
                continue;
            }

            $candidates[] = $promo;
        }
        if ($candidates === []) {
            return null;
        }

        usort($candidates, [$this, 'compareCampaignsByPriority']);

        foreach ($candidates as $promo) {
            if (!$this->campaignMatchesCart($cart, $promo)) {
                continue;
            }
            if (!$this->minOrderSatisfiedAfterOwnDiscount($promo, $cart)) {
                continue;
            }
            if (!$this->campaignAppliesToPurchase($promo, $purchase)) {
                continue;
            }
            if (!$this->purchaseMatchesCampaign($purchase, (int) $promo->id)) {
                continue;
            }

            return $promo;
        }

        return null;
    }

    /**
     * Повертає всі активні (видимі, з валідною датою) кампанії зі списку promoIds,
     * відсортовані за пріоритетом (position ASC, id ASC).
     * Один запит замість N окремих get(); admin_list=1 вимикає SQL-фільтр visible, далі відсікаємо вручну.
     *
     * @param array<int, int> $promoIds
     * @param string[]|null $allowedTypes якщо задано — лише ці promo_type
     * @return array<int, object>
     */
    public function getActiveCampaigns(array $promoIds, ?array $allowedTypes = null): array
    {
        $promoIds = array_values(array_unique(array_map(intval(...), $promoIds)));
        if ($promoIds === []) {
            return [];
        }

        /** @var PromoCampaignEntity $campaigns */
        $campaigns = $this->entityFactory->get(PromoCampaignEntity::class);
        $normalizedAllowed = null;
        if ($allowedTypes !== null) {
            $normalizedAllowed = array_map(fn($t) => $this->normalizePromoType((string) $t), $allowedTypes);
        }

        // Префетч уже поклав кампанії в пам'ять — інакше цей запит виконувався б
        // на кожну картку товару (плагін бейджа кличе pickBestActiveCampaign).
        // Кеш попозиційний і зберігає false для відомо відсутніх: інакше один
        // осиротілий рядок скопу (кампанію видалили повз CampaignRepository)
        // вимикав би кеш цілком і повертав запит на кожну картку.
        $cachedAll = [];
        foreach ($promoIds as $promoId) {
            if (!array_key_exists($promoId, $this->campaignCache)) {
                $cachedAll = null;
                break;
            }
            if ($this->campaignCache[$promoId] !== false) {
                $cachedAll[] = $this->campaignCache[$promoId];
            }
        }

        $found = $cachedAll ?? $campaigns->find(['id' => $promoIds, 'admin_list' => 1]);

        $candidates = [];
        foreach ($found as $c) {
            if (empty($c->id)) {
                continue;
            }
            $this->excludeNoImageCache[(int) $c->id] = (int) ($c->exclude_no_image ?? 0);
            if ((int) ($c->visible ?? 0) !== 1) {
                continue;
            }
            if (!$this->campaignDatesOk($c)) {
                continue;
            }
            $typeNorm = $this->normalizePromoType($c->promo_type ?? '');
            if ($normalizedAllowed !== null && !in_array($typeNorm, $normalizedAllowed, true)) {
                continue;
            }
            $candidates[] = $c;
        }

        if ($candidates !== []) {
            usort($candidates, [$this, 'compareCampaignsByPriority']);
        }

        return $candidates;
    }

    /**
     * З кількох promo_id обирає видиму кампанію з валідними датами та найвищим пріоритетом.
     *
     * @param array<int, int> $promoIds
     * @param string[]|null $allowedTypes якщо задано — лише ці promo_type
     */
    public function pickBestActiveCampaign(array $promoIds, ?array $allowedTypes = null): ?object
    {
        $candidates = $this->getActiveCampaigns($promoIds, $allowedTypes);

        return $candidates !== [] ? $candidates[0] : null;
    }

    /**
     * Умова «Ціна товару від N» (`min_product_price`, 0 = без порогу).
     *
     * Знижку Promo рахує окремо для кожного варіанта, тож і поріг перевіряється
     * для варіанта: $basePrice — його ціна в основній валюті до знижки цієї акції.
     * Вітрина, фіди, кошик і адмінка замовлення питають саме цей метод.
     */
    public static function campaignAppliesToPrice(object $campaign, float $basePrice): bool
    {
        $min = (float) ($campaign->min_product_price ?? 0);

        return $min <= 0 || $basePrice >= $min;
    }

    public function campaignAppliesToPurchase(object $campaign, Purchase $purchase): bool
    {
        return self::campaignAppliesToPrice($campaign, (float) $purchase->undiscounted_price);
    }

    public function minOrderSatisfied(object $campaign, Cart $cart): bool
    {
        $min = (float) ($campaign->min_order_amount ?? 0);
        if ($min <= 0) {
            return true;
        }

        return self::reachesMinOrder($this->getCartSubtotal($cart), $min);
    }

    /**
     * Сума — у копійках: ціни зберігаються з двома знаками, а їхня сума у float — ні. Без цього сума
     * від кошика без знижок (865.3199999999999) і після них (865.3200000000002) по-різному проходили
     * б поріг 865.32, і контракт CartRewards розходився б із кошиком. Поріг не округлюємо: у базі
     * він має чотири знаки.
     */
    private static function reachesMinOrder(float $subtotal, float $min): bool
    {
        return round($subtotal, 2) >= $min;
    }

    /**
     * Для відсоткової/фіксованої кампанії перевіряємо поріг за сумою замовлення
     * після застосування саме цієї знижки.
     */
    public function minOrderSatisfiedAfterOwnDiscount(object $campaign, Cart $cart): bool
    {
        $min = (float) ($campaign->min_order_amount ?? 0);
        if ($min <= 0) {
            return true;
        }

        if (!self::reachesMinOrder($this->getCartBaseSubtotal($cart), $min)) {
            return false;
        }

        return self::reachesMinOrder($this->cartSubtotalAfterOwnDiscount($campaign, $cart), $min);
    }

    public function cartSubtotalAfterOwnDiscount(object $campaign, Cart $cart): float
    {
        $subtotal = $this->getCartBaseSubtotal($cart);
        $discountAmount = $this->estimateCampaignDiscountForCart($campaign, $cart);

        return max(0.0, $subtotal - $discountAmount);
    }

    private function estimateCampaignDiscountForCart(object $campaign, Cart $cart): float
    {
        $campaignId = (int) ($campaign->id ?? 0);
        if ($campaignId < 1) {
            return 0.0;
        }

        $type = $this->normalizePromoType($campaign->promo_type ?? '');
        if (!in_array($type, [PromoCampaignEntity::TYPE_PERCENT, PromoCampaignEntity::TYPE_FIXED, PromoCampaignEntity::TYPE_QUANTITY], true)) {
            return 0.0;
        }

        $discountTotal = 0.0;
        foreach ($cart->purchases as $purchase) {
            if ($this->lineIsBonusGift($purchase)) {
                continue;
            }
            if (!$this->purchaseMatchesCampaign($purchase, $campaignId) || !$this->campaignAppliesToPurchase($campaign, $purchase)) {
                continue;
            }

            $amount = max(1, (int) ($purchase->amount ?? 0));
            $lineTotal = $this->purchaseBaseLineTotal($purchase);
            if ($lineTotal <= 0) {
                continue;
            }

            if ($type === PromoCampaignEntity::TYPE_QUANTITY) {
                $pct = $this->quantityPercentForPurchase($purchase, $cart, $campaign);
                $discountTotal += $lineTotal * ($pct / 100);
                continue;
            }

            $discountTotal += self::ownDiscountForLine($campaign, $lineTotal, $amount);
        }

        return $discountTotal;
    }

    /**
     * Знижка відсоткової чи фіксованої акції з рядка кошика, як її бачить перевірка
     * мінімальної суми: без округлення ціни, на відміну від PromoPriceRounding.
     */
    private static function ownDiscountForLine(object $campaign, float $lineTotal, int $amount): float
    {
        $type = strtolower(trim((string) ($campaign->promo_type ?? '')));
        if ($type === PromoCampaignEntity::TYPE_PERCENT) {
            $pct = (float) ($campaign->discount_percent ?? 0);
            if ($pct <= 0 || $pct > 100) {
                return 0.0;
            }

            return $lineTotal * ($pct / 100);
        }

        if ($type === PromoCampaignEntity::TYPE_FIXED) {
            $fixed = (float) ($campaign->discount_fixed ?? 0);
            if ($fixed <= 0 || $lineTotal / $amount < $fixed) {
                return 0.0;
            }

            return $fixed * $amount;
        }

        return 0.0;
    }

    /**
     * Чи одна одиниця варіанта сама виконує «Мінімальну суму замовлення» цієї акції.
     * Тоді знижку можна показати як звичайну: кошик з однією одиницею її дасть
     * (minOrderSatisfiedAfterOwnDiscount). Вітрина, блок акції й фіди питають цей метод.
     *
     * Вимагаємо обидві суми: ціну зі знижкою після PromoPriceRounding, яку бачить покупець,
     * і суму без округлення, з якою порівнює кошик, — округлення вгору не має обіцяти знижку.
     *
     * @param float      $basePrice           ціна варіанта в основній валюті до знижки
     * @param float|null $discountedUnitPrice ціна зі знижкою; null — акція не знижує цю ціну
     */
    public static function minOrderReachedByOneUnit(object $campaign, float $basePrice, ?float $discountedUnitPrice): bool
    {
        $min = (float) ($campaign->min_order_amount ?? 0);
        if ($min <= 0) {
            return true;
        }
        if ($discountedUnitPrice === null) {
            return false;
        }

        $cartUnitPrice = $basePrice - self::ownDiscountForLine($campaign, $basePrice, 1);

        return min($discountedUnitPrice, $cartUnitPrice) >= $min;
    }

    /**
     * @return array<int, object>
     */
    public function scopeRowsForCampaign(int $campaignId): array
    {
        if (!isset($this->scopeCache[$campaignId])) {
            // Кеш повний — відсутність ключа означає «скопів немає», а не
            // «ще не завантажили».
            if ($this->scopeCacheComplete) {
                return [];
            }
            /** @var PromoScopeEntity $scope */
            $scope = $this->entityFactory->get(PromoScopeEntity::class);
            // noLimit(): дефолтні 100 рядків мовчки обрізали б скоп, а обрізані
            // рядки ВИКЛЮЧЕННЯ означали б знижку тим, кого мали виключити.
            $rows = $scope->noLimit()->find(['promo_id' => $campaignId]);
            $this->scopeCache[$campaignId] = is_array($rows) ? $rows : [];
        }

        return $this->scopeCache[$campaignId];
    }

    public function purchaseMatchesCampaign(Purchase $purchase, int $campaignId): bool
    {
        $rows = $this->scopeRowsForCampaign($campaignId);
        if ($rows === []) {
            return false;
        }

        $productId   = (int) $purchase->product_id;
        $productRow  = $this->productForPurchase($purchase);
        $brandId     = (int) ($productRow->brand_id ?? 0);
        $categoryIds = $this->categoryIdsForProduct($productId, $productRow);
        $productValueIds = $this->featureValueIdsForProduct($productId);

        return $this->productMatchesCampaignByData(
            $campaignId,
            $productId,
            $brandId,
            $categoryIds,
            $productValueIds
        );
    }

    /**
     * Ідентифікатори акцій, чия область дії перетинається з товаром (узгоджено з вибіркою на лендінгу акції).
     *
     * @return array<int, int>
     */
    public function promoIdsForProduct(object $product): array
    {
        $productId   = (int) $product->id;
        if (isset($this->promoIdsCache[$productId])) {
            return $this->promoIdsCache[$productId];
        }

        $brandId     = (int) ($product->brand_id ?? 0);
        $categoryIds = $this->categoryIdsForProduct($productId, $product);
        $productValueIds = $this->featureValueIdsForProduct($productId);

        // Скопи вже цілком у пам'яті — пре-фільтр кандидатів не потрібен.
        if ($this->scopeCacheComplete) {
            return $this->promoIdsCache[$productId]
                = $this->matchPromoIds($productId, $brandId, $categoryIds, $productValueIds);
        }

        /** @var PromoScopeEntity $scope */
        $scope = $this->entityFactory->get(PromoScopeEntity::class);

        $candidatePromoIds = $scope->findPromoIdsForProduct($productId, $brandId, $categoryIds);
        if ($candidatePromoIds === []) {
            return $this->promoIdsCache[$productId] = [];
        }

        $matchedPromoIds = [];
        foreach ($candidatePromoIds as $promoId) {
            $promoId = (int) $promoId;
            if ($promoId < 1) {
                continue;
            }
            if ($this->productMatchesCampaignByData($promoId, $productId, $brandId, $categoryIds, $productValueIds)) {
                $matchedPromoIds[] = $promoId;
            }
        }

        // Мемоїзуємо й тут: на сторінці товару префетчу немає, а результат
        // питають PromoProductDisplayService, GiftBadgePlugin і блок кампанії —
        // без цього кожен повторював обидва запити findPromoIdsForProduct().
        return $this->promoIdsCache[$productId] = array_values(array_unique($matchedPromoIds));
    }

    /**
     * Усі category_id товару з __products_categories + main_category_id
     * (як у фільтрі каталогу акції).
     *
     * @return array<int, int>
     */
    public function categoryIdsForProduct(int $productId, ?object $product = null): array
    {
        $ids = [];
        if ($product !== null && !empty($product->main_category_id)) {
            $ids[] = (int) $product->main_category_id;
        }

        // main_category_id домішуємо щоразу, а кешуємо лише рядки зв'язків:
        // так кеш не залежить від того, який об'єкт товару передали.
        if (!isset($this->categoryRowsCache[$productId])) {
            $this->primeCategoryCache([$productId => $productId]);
        }

        foreach ($this->categoryRowsCache[$productId] as $categoryId) {
            $ids[] = (int) $categoryId;
        }

        return array_values(array_unique(array_filter($ids)));
    }

    private function featureValueIdsForProduct(int $productId): array
    {
        if (!isset($this->featureValueCache[$productId])) {
            /** @var FeaturesValuesEntity $fve */
            $fve  = $this->entityFactory->get(FeaturesValuesEntity::class);
            $rows = $fve->getProductValuesIds([$productId]);
            $ids  = [];
            foreach ($rows as $row) {
                $ids[] = (int) $row->value_id;
            }
            $this->featureValueCache[$productId] = $ids;
        }

        return $this->featureValueCache[$productId];
    }

    public function productMatchesCampaignByProductData(
        int $campaignId,
        int $productId,
        int $brandId,
        int $mainCategoryId
    ): bool {
        if ($campaignId < 1 || $productId < 1) {
            return false;
        }

        $categoryIds = $this->categoryIdsForProduct($productId, (object) ['main_category_id' => $mainCategoryId]);
        $productValueIds = $this->featureValueIdsForProduct($productId);

        return $this->productMatchesCampaignByData($campaignId, $productId, $brandId, $categoryIds, $productValueIds);
    }

    private function productMatchesCampaignByData(
        int $campaignId,
        int $productId,
        int $brandId,
        array $categoryIds,
        array $productValueIds
    ): bool {
        if ($this->excludeNoImageForCampaign($campaignId)) {
            $mainImageId = $this->mainImageIdForProduct($productId);
            if ($mainImageId < 1) {
                return false;
            }
        }

        $rows = $this->scopeRowsForCampaign($campaignId);
        if ($rows === []) {
            return false;
        }

        $inclusions = [];
        $exclusions = [];
        foreach ($rows as $row) {
            if (!empty($row->exclude)) {
                $exclusions[] = $row;
            } else {
                $inclusions[] = $row;
            }
        }

        // Скоп, у якому жоден рядок не придатний, для двох сторін означає
        // протилежне. Включення не застосовується ні до чого, інакше кампанія
        // з порожнім скопом накрила б увесь каталог. Виняток, навпаки,
        // виключає все: зіпсований рядок — це помилка даних, а зайва знижка
        // коштує дорожче за кампанію, яка перестала працювати.
        if (!$this->matchesRowsByAndLogic($inclusions, $productId, $brandId, $categoryIds, $productValueIds, false)) {
            return false;
        }

        if (!empty($exclusions) && $this->matchesRowsByAndLogic($exclusions, $productId, $brandId, $categoryIds, $productValueIds, true)) {
            return false;
        }

        return true;
    }

    private function matchesRowsByAndLogic(
        array $rows,
        int $productId,
        int $brandId,
        array $categoryIds,
        array $productValueIds,
        bool $matchWhenScopeUnusable
    ): bool {
        if (empty($rows)) {
            return false;
        }

        $products = [];
        $brands = [];
        $categories = [];
        $featureGroups = [];

        foreach ($rows as $row) {
            $type = (string) ($row->type ?? '');
            $objectId = (int) ($row->object_id ?? 0);
            if ($objectId < 1) {
                continue;
            }

            if ($type === 'product') {
                $products[$objectId] = $objectId;
            } elseif ($type === 'brand') {
                $brands[$objectId] = $objectId;
            } elseif ($type === 'category') {
                $categories[$objectId] = $objectId;
            } elseif ($type === 'feature_value') {
                $featureId = (int) ($row->feature_id ?? 0);
                if ($featureId > 0) {
                    $featureGroups[$featureId][$objectId] = $objectId;
                }
            }
        }

        if (!empty($products) && !isset($products[$productId])) {
            return false;
        }
        if (!empty($brands) && ($brandId < 1 || !isset($brands[$brandId]))) {
            return false;
        }
        if (!empty($categories) && empty(array_intersect(array_values($categories), $categoryIds))) {
            return false;
        }

        if (!empty($featureGroups)) {
            foreach ($featureGroups as $valueIdsByFeature) {
                if (empty(array_intersect(array_values($valueIdsByFeature), $productValueIds))) {
                    return false;
                }
            }
        }

        // Рядки є, але жоден не придатний (object_id = 0, невідомий type,
        // feature_value без feature_id). Що це означає, вирішує сторона, яка
        // питає, — див. виклики.
        if (empty($products) && empty($brands) && empty($categories) && empty($featureGroups)) {
            return $matchWhenScopeUnusable;
        }

        return true;
    }

    public function cartHasEligibleLine(Cart $cart, object $campaign): bool
    {
        foreach ($cart->purchases as $purchase) {
            if ($this->lineIsBonusGift($purchase)) {
                continue;
            }
            if ($this->purchaseMatchesCampaign($purchase, (int) $campaign->id)) {
                return true;
            }
        }

        return false;
    }

    public function campaignMatchesCart(Cart $cart, object $campaign): bool
    {
        if (!$this->campaignVisibleOnStorefront($campaign)) {
            return false;
        }
        if (!$this->campaignDatesOk($campaign, $this->cartNow())) {
            return false;
        }
        if (!$this->minOrderSatisfied($campaign, $cart)) {
            return false;
        }

        return $this->cartHasEligibleLine($cart, $campaign);
    }

    /**
     * @return Purchase[]
     */
    public function purchasesInCampaignScope(Cart $cart, int $campaignId): array
    {
        $out = [];
        foreach ($cart->purchases as $purchase) {
            if ($this->lineIsBonusGift($purchase)) {
                continue;
            }
            if ($this->purchaseMatchesCampaign($purchase, $campaignId)) {
                $out[] = $purchase;
            }
        }

        return $out;
    }

    /**
     * Оплачені позиції кампанії 3=2 — одне правило для безкоштовних позицій Promo й для
     * CartRewards. Позиція рахується, якщо вона не подарунок, в області дії, кількість ≥ 1 і
     * сума рядка > 0. Сума — після знижок, коли вони пораховані для теперішнього вмісту кошика
     * (у Cart::get завжди), інакше без знижок; за ціною одиниці з неї Promo обирає найдешевшу.
     *
     * @param callable(Purchase): bool $inScope чи позиція в області дії кампанії
     * @return list<object{key: string, purchase: Purchase, amount: int, unit_price: float}>
     */
    public function bundlePaidLines(Cart $cart, callable $inScope): array
    {
        $discounted = $this->discountedTotalsAreCurrent($cart);
        $lines = [];
        foreach ($cart->purchases as $key => $purchase) {
            $amount = max(0, (int) $purchase->amount);
            if ($amount < 1 || $this->lineIsBonusGift($purchase) || !$inScope($purchase)) {
                continue;
            }
            $lineTotal = $discounted ? (float) $purchase->meta->total_price : $this->purchaseBaseLineTotal($purchase);
            if ($lineTotal <= 0) {
                continue;
            }
            $lines[] = (object) [
                'key' => (string) $key,
                'purchase' => $purchase,
                'amount' => $amount,
                'unit_price' => $lineTotal / $amount,
            ];
        }

        return $lines;
    }

    /** Безкоштовних одиниць 3=2 за оплачені одиниці області дії: одна на кожні дві. */
    public static function bundleFreeUnits(int $paidUnits): int
    {
        return intdiv(max(0, $paidUnits), 2);
    }

    /**
     * Кампанії 3=2, які Promo застосує до кошика, за пріоритетом: видимі, в межах дат, з набраною
     * мінімальною сумою. Чи є в кошику товари області дії, вирішує підрахунок одиниць.
     *
     * @return list<object>
     */
    public function bundleCampaignsForCart(Cart $cart): array
    {
        $campaigns = [];
        foreach ($this->cartCampaigns() as $campaign) {
            if (!empty($campaign->id)
                && strtolower(trim((string) ($campaign->promo_type ?? ''))) === PromoCampaignEntity::TYPE_BUNDLE_3X2
                && $this->campaignVisibleOnStorefront($campaign)
                && $this->campaignDatesOk($campaign, $this->cartNow())
                && $this->minOrderSatisfied($campaign, $cart)
            ) {
                $campaigns[] = $campaign;
            }
        }
        usort($campaigns, [$this, 'compareCampaignsByPriority']);

        return $campaigns;
    }

    /**
     * Кампанії з $campaignIds, в області дії яких товар позиції. Залежить лише від каталогу й
     * скопів, але кешувати між запитами не можна (див. CartRewards::productIdsRewarded). Бренд і
     * головну категорію бере з товару позиції, коли вони там є (товар з getList), а не окремим
     * запитом повного рядка.
     *
     * @param list<int> $campaignIds
     * @return list<int>
     */
    public function campaignIdsCoveringPurchase(Purchase $purchase, array $campaignIds): array
    {
        $product = $purchase->product;
        $withProductData = property_exists($product, 'brand_id') && property_exists($product, 'main_category_id');
        $covering = [];
        foreach ($campaignIds as $campaignId) {
            $inScope = $withProductData
                ? $this->productMatchesCampaignByProductData($campaignId, (int) $purchase->product_id, (int) $product->brand_id, (int) $product->main_category_id)
                : $this->purchaseMatchesCampaign($purchase, $campaignId);
            if ($inScope) {
                $covering[] = $campaignId;
            }
        }

        return $covering;
    }
}
