<?php

namespace Okay\Modules\Sviat\Promo\Init;

use Okay\Modules\Sviat\MerchantApi\Services\CatalogItemBuilder;
use Okay\Core\Cart;
use Okay\Core\Database;
use Okay\Core\EntityFactory;
use Okay\Core\QueryFactory;
use Okay\Core\ServiceLocator;
use Okay\Core\Classes\Purchase;
use Okay\Core\Modules\AbstractInit;
use Okay\Core\Modules\EntityField;
use Okay\Core\Scheduler\Schedule;
use Okay\Entities\ProductsEntity;
use Okay\Entities\PurchasesEntity;
use Okay\Helpers\CartHelper;
use Okay\Helpers\DeliveriesHelper;
use Okay\Helpers\DiscountsHelper;
use Okay\Helpers\ProductsHelper;
use Okay\Modules\OkayCMS\Feeds\Core\Presets\AbstractPresetAdapter;
use Okay\Modules\OkayCMS\Feeds\Core\Presets\Adapters\EpitsentrAdapter;
use Okay\Modules\OkayCMS\Feeds\Core\Presets\Adapters\FacebookAdapter;
use Okay\Modules\OkayCMS\Feeds\Core\Presets\Adapters\GoogleMerchantAdapter;
use Okay\Modules\OkayCMS\Feeds\Core\Presets\Adapters\HotlineAdapter;
use Okay\Modules\OkayCMS\Feeds\Core\Presets\Adapters\PriceUaAdapter;
use Okay\Modules\OkayCMS\Feeds\Core\Presets\Adapters\PromUaAdapter;
use Okay\Modules\OkayCMS\Feeds\Core\Presets\Adapters\RozetkaAdapter;
use Okay\Modules\OkayCMS\Feeds\Core\Presets\Adapters\YmlAdapter;
use Okay\Modules\OkayCMS\GoogleMerchant\Helpers\GoogleMerchantHelper;
use Okay\Modules\Sviat\Promo\Entities\PromoCampaignEntity;
use Okay\Modules\Sviat\Promo\Entities\PromoFeedLinkEntity;
use Okay\Modules\Sviat\Promo\Entities\PromoRewardLineEntity;
use Okay\Modules\Sviat\Promo\Entities\PromoScopeEntity;
use Okay\Modules\Sviat\Promo\Entities\PromoQuantityTierEntity;
use Okay\Modules\Sviat\Promo\ExtendsEntities\ProductsPromoFilter;
use Okay\Modules\Sviat\Promo\Extenders\PromoCampaignCacheInvalidator;
use Okay\Modules\Sviat\Promo\Extenders\PromoCartHooks;
use Okay\Modules\Sviat\Promo\Extenders\PromoFeedsExtender;
use Okay\Modules\Sviat\Promo\Extenders\PromoGoogleMerchantExtender;
use Okay\Modules\Sviat\Promo\Extenders\PromoProductsExtender;
use Okay\Modules\Sviat\Promo\Services\PromoBoundaryWatcher;
use Okay\Admin\Helpers\BackendOrdersHelper;
use Okay\Modules\Sviat\Promo\Services\AdminOrderPromoApplier;
use Okay\Modules\Sviat\Promo\Services\AdminPurchasePriceRounder;
use Okay\Modules\Sviat\Promo\Services\PromoDiscountForDb;
use Okay\Modules\Sviat\Promo\Services\PurchasePriceRounder;

class Init extends AbstractInit
{
    public const PERMISSION = 'sviat__promo';

    public function install(): void
    {
        if (!is_dir('files/originals/promo')) {
            mkdir('files/originals/promo', 0755, true);
        }
        if (!is_dir('files/resized/promo')) {
            mkdir('files/resized/promo', 0755, true);
        }

        $this->setBackendMainController('CampaignListAdmin');

        $this->migrateEntityTable(PromoCampaignEntity::class, [
            new EntityField('id')->setIndexPrimaryKey()->setTypeInt(11, false)->setAutoIncrement(),
            new EntityField('name')->setTypeVarchar(255)->setDefault('')->setIsLang(),
            new EntityField('url')->setTypeVarchar(255)->setDefault('')->setIndex(100),
            new EntityField('meta_title')->setTypeVarchar(512)->setDefault('')->setIsLang(),
            new EntityField('meta_keywords')->setTypeVarchar(512)->setDefault('')->setIsLang(),
            new EntityField('meta_description')->setTypeVarchar(512)->setDefault('')->setIsLang(),
            new EntityField('annotation')->setTypeText()->setIsLang(),
            new EntityField('description')->setTypeText()->setIsLang(),
            new EntityField('image')->setTypeVarchar(255)->setDefault(''),
            new EntityField('catalog_image')->setTypeVarchar(255)->setDefault(''),
            new EntityField('catalog_image_width')->setTypeInt(11, true)->setDefault(PromoCampaignEntity::DEFAULT_CATALOG_IMAGE_WIDTH),
            new EntityField('catalog_image_height')->setTypeInt(11, true)->setDefault(PromoCampaignEntity::DEFAULT_CATALOG_IMAGE_HEIGHT),
            new EntityField('image_width')->setTypeInt(11, true)->setDefault(PromoCampaignEntity::DEFAULT_IMAGE_WIDTH),
            new EntityField('image_height')->setTypeInt(11, true)->setDefault(PromoCampaignEntity::DEFAULT_IMAGE_HEIGHT),
            new EntityField('image_mobile')->setTypeVarchar(255)->setDefault(''),
            new EntityField('image_mobile_width')->setTypeInt(11, true)->setDefault(PromoCampaignEntity::DEFAULT_IMAGE_MOBILE_WIDTH),
            new EntityField('image_mobile_height')->setTypeInt(11, true)->setDefault(PromoCampaignEntity::DEFAULT_IMAGE_MOBILE_HEIGHT),
            new EntityField('badge_image')->setTypeVarchar(255)->setDefault(''),
            new EntityField('caption_banner_image')->setTypeVarchar(255)->setDefault(''),
            new EntityField('caption_banner_width')->setTypeInt(11, true)->setDefault(PromoCampaignEntity::DEFAULT_CAPTION_BANNER_WIDTH),
            new EntityField('caption_banner_height')->setTypeInt(11, true)->setDefault(PromoCampaignEntity::DEFAULT_CAPTION_BANNER_HEIGHT),
            new EntityField('product_caption_mode')->setTypeTinyInt(1, true)->setDefault(0),
            new EntityField('promo_type')->setTypeEnum([
                PromoCampaignEntity::TYPE_PERCENT,
                PromoCampaignEntity::TYPE_QUANTITY,
                PromoCampaignEntity::TYPE_FIXED,
                PromoCampaignEntity::TYPE_GIFT,
                PromoCampaignEntity::TYPE_BUNDLE_3X2,
                PromoCampaignEntity::TYPE_FREE_SHIPPING,
            ], false)->setDefault(PromoCampaignEntity::TYPE_PERCENT)->setIndex(),
            ...self::moneyFields(),
            self::minProductPriceField(),
            new EntityField('round_final_price')->setTypeTinyInt(1, true)->setDefault(0),
            new EntityField('has_date_range')->setTypeTinyInt(1, true)->setDefault(0)->setIndex(),
            new EntityField('date_start')->setTypeDatetime()->setNullable()->setIndex(),
            new EntityField('date_end')->setTypeDatetime()->setNullable()->setIndex(),
            new EntityField('feed_enabled')->setTypeTinyInt(1, true)->setDefault(0)->setIndex(),
            new EntityField('exclude_no_image')->setTypeTinyInt(1, true)->setDefault(0),
            new EntityField('visible')->setTypeTinyInt(1, true)->setDefault(0)->setIndex(),
            new EntityField('position')->setTypeInt(11, true)->setDefault(0)->setIndex(),
            new EntityField('last_modify')->setTypeTimestamp(),
        ]);

        $this->migrateEntityTable(PromoQuantityTierEntity::class, self::quantityTierFields());

        $this->migrateEntityTable(PromoRewardLineEntity::class, [
            new EntityField('promo_id')->setTypeInt(11)->setIndex(),
            new EntityField('gift_id')->setTypeInt(11)->setIndex(),
            new EntityField('position')->setTypeInt(11),
        ]);

        $this->migrateEntityTable(PromoScopeEntity::class, [
            new EntityField('promo_id')->setTypeInt(11)->setIndex(),
            new EntityField('object_id')->setTypeInt(11)->setIndex(),
            new EntityField('type')->setTypeEnum(['product', 'category', 'brand', 'feature_value'])->setDefault('category')->setIndex(),
            new EntityField('feature_id')->setTypeInt(11)->setNullable()->setIndex(),
            new EntityField('exclude')->setTypeTinyInt(1, true)->setDefault(0)->setIndex(),
        ]);

        $this->migrateEntityTable(PromoFeedLinkEntity::class, [
            new EntityField('promo_id')->setTypeInt(11)->setIndex(),
            new EntityField('feed_type')->setTypeEnum(PromoFeedLinkEntity::TYPES)->setDefault(PromoFeedLinkEntity::TYPE_FEEDS)->setIndex(),
            new EntityField('feed_id')->setTypeInt(11)->setIndex(),
        ]);

        $this->migrateEntityField(
            PurchasesEntity::class,
            new EntityField('gift_product_id')->setTypeInt(11)->setNullable()
        );
    }

    public function init(): void
    {
        $this->registerEntityField(PurchasesEntity::class, 'gift_product_id');
        $this->registerEntityField(PromoCampaignEntity::class, 'badge_image');
        $this->registerEntityField(PromoCampaignEntity::class, 'image_mobile');
        $this->registerEntityField(PromoCampaignEntity::class, 'catalog_image');
        $this->registerEntityField(PromoCampaignEntity::class, 'catalog_image_width');
        $this->registerEntityField(PromoCampaignEntity::class, 'catalog_image_height');
        $this->registerEntityField(PromoCampaignEntity::class, 'caption_banner_image');
        $this->registerEntityField(PromoCampaignEntity::class, 'image_width');
        $this->registerEntityField(PromoCampaignEntity::class, 'image_height');
        $this->registerEntityField(PromoCampaignEntity::class, 'image_mobile_width');
        $this->registerEntityField(PromoCampaignEntity::class, 'image_mobile_height');
        $this->registerEntityField(PromoCampaignEntity::class, 'caption_banner_width');
        $this->registerEntityField(PromoCampaignEntity::class, 'caption_banner_height');
        $this->registerEntityField(PromoCampaignEntity::class, 'product_caption_mode');
        $this->registerEntityField(PromoCampaignEntity::class, 'feed_enabled');
        $this->registerEntityField(PromoCampaignEntity::class, 'exclude_no_image');

        $this->registerBackendController('CampaignListAdmin');
        $this->registerBackendController('CampaignEditAdmin');
        $this->addBackendControllerPermission('CampaignListAdmin', self::PERMISSION);
        $this->addBackendControllerPermission('CampaignEditAdmin', self::PERMISSION);

        $this->addResizeObject('promo_images_dir', 'resized_promo_images_dir');

        $this->extendUpdateObject('Sviat.Promo.PromoCampaignEntity', self::PERMISSION, PromoCampaignEntity::class);
        $this->extendUpdateObject('Sviat.Promo.PromoRewardLineEntity', self::PERMISSION, PromoRewardLineEntity::class);
        $this->extendUpdateObject('Sviat.Promo.PromoScopeEntity', self::PERMISSION, PromoScopeEntity::class);
        $this->extendUpdateObject('Sviat.Promo.PromoQuantityTierEntity', self::PERMISSION, PromoQuantityTierEntity::class);
        $this->extendUpdateObject('Sviat.Promo.PromoFeedLinkEntity', self::PERMISSION, PromoFeedLinkEntity::class);

        $this->extendBackendMenu('left_catalog', [
            'sviat_promo__menu_title' => [
                'CampaignListAdmin',
                'CampaignEditAdmin',
            ],
        ]);

        $this->registerEntityFilter(
            ProductsEntity::class,
            'in_campaign',
            ProductsPromoFilter::class,
            'forCampaignScope'
        );
        $this->registerEntityFilter(
            ProductsEntity::class,
            'discounted',
            ProductsPromoFilter::class,
            'forDiscounted'
        );
        $this->registerEntityFilter(
            ProductsEntity::class,
            'other_filter',
            ProductsPromoFilter::class,
            'forOtherFilter'
        );

        $this->registerPurchaseDiscountSign(
            'sviat_promo',
            'discount_sviat_promo_name',
            'discount_sviat_promo_description'
        );

        // Хуки кошика та знижок
        $this->registerChainExtension(
            ['class' => Cart::class, 'method' => 'updateTotals'],
            ['class' => PromoCartHooks::class, 'method' => 'beginCartRecalculation']
        );
        $this->registerChainExtension(
            ['class' => Cart::class, 'method' => 'attachDiscounts'],
            ['class' => PromoCartHooks::class, 'method' => 'attachSviatPromoPurchaseDiscounts']
        );

        $this->registerChainExtension(
            ['class' => DiscountsHelper::class, 'method' => 'getPurchaseSets'],
            ['class' => PromoCartHooks::class, 'method' => 'prependSviatPromoPurchaseSet']
        );

        $this->registerChainExtension(
            ['class' => ProductsHelper::class, 'method' => 'getList'],
            ['class' => PromoProductsExtender::class, 'method' => 'decorateListProducts']
        );

        $this->registerChainExtension(
            ['class' => ProductsHelper::class, 'method' => 'attachProductData'],
            ['class' => PromoProductsExtender::class, 'method' => 'decorateProductAfterAttach']
        );

        $this->registerChainExtension(
            ['class' => Cart::class, 'method' => 'applyPurchasesDiscounts'],
            ['class' => PromoCartHooks::class, 'method' => 'applySviatPromosToPurchases']
        );

        $this->registerChainExtension(
            ['class' => Cart::class, 'method' => 'get'],
            ['class' => PromoCartHooks::class, 'method' => 'addPromoGiftPurchases']
        );

        $this->registerChainExtension(
            ['class' => Cart::class, 'method' => 'deletePurchase'],
            ['class' => PromoCartHooks::class, 'method' => 'removePromoGiftPurchases']
        );

        $this->registerChainExtension(
            ['class' => CartHelper::class, 'method' => 'prepareCart'],
            ['class' => PromoCartHooks::class, 'method' => 'getPromoGiftPurchases']
        );

        $this->registerChainExtension(
            ['class' => DiscountsHelper::class, 'method' => 'prepareForDB'],
            ['class' => PromoDiscountForDb::class, 'method' => 'keepActualAmount']
        );

        $this->registerChainExtension(
            ['class' => Purchase::class, 'method' => 'getForDB'],
            ['class' => PurchasePriceRounder::class, 'method' => 'normalize']
        );

        $this->registerChainExtension(
            ['class' => BackendOrdersHelper::class, 'method' => 'prepareCommonPurchase'],
            ['class' => AdminPurchasePriceRounder::class, 'method' => 'normalize']
        );

        $this->registerChainExtension(
            ['class' => BackendOrdersHelper::class, 'method' => 'addPurchase'],
            ['class' => AdminOrderPromoApplier::class, 'method' => 'rememberAddedPurchase']
        );
        $this->registerChainExtension(
            ['class' => BackendOrdersHelper::class, 'method' => 'executeCustomPost'],
            ['class' => AdminOrderPromoApplier::class, 'method' => 'applyPromosToNewPurchases']
        );

        $this->registerChainExtension(
            ['class' => DeliveriesHelper::class, 'method' => 'getCartDeliveriesList'],
            ['class' => PromoCartHooks::class, 'method' => 'applyFreeShippingToCartDeliveries']
        );

        $this->registerChainExtension(
            ['class' => DeliveriesHelper::class, 'method' => 'prepareDeliveryPriceInfo'],
            ['class' => PromoCartHooks::class, 'method' => 'applyFreeShippingToOrderDelivery']
        );

        $this->registerChainExtension(
            ['class' => Cart::class, 'method' => 'clear'],
            ['class' => PromoCartHooks::class, 'method' => 'clearSviatPromoSession']
        );

        // Sviat/Redis cache invalidation when promo campaign or scope changes.
        $this->registerQueueExtension(
            ['class' => PromoCampaignEntity::class, 'method' => 'add'],
            ['class' => PromoCampaignCacheInvalidator::class, 'method' => 'onCampaignAdd']
        );
        $this->registerQueueExtension(
            ['class' => PromoCampaignEntity::class, 'method' => 'update'],
            ['class' => PromoCampaignCacheInvalidator::class, 'method' => 'onCampaignUpdate']
        );
        $this->registerQueueExtension(
            ['class' => PromoCampaignEntity::class, 'method' => 'delete'],
            ['class' => PromoCampaignCacheInvalidator::class, 'method' => 'onCampaignDelete']
        );
        $this->registerQueueExtension(
            ['class' => PromoScopeEntity::class, 'method' => 'add'],
            ['class' => PromoCampaignCacheInvalidator::class, 'method' => 'onScopeAdd']
        );
        $this->registerQueueExtension(
            ['class' => PromoScopeEntity::class, 'method' => 'update'],
            ['class' => PromoCampaignCacheInvalidator::class, 'method' => 'onScopeUpdate']
        );
        $this->registerQueueExtension(
            ['class' => PromoScopeEntity::class, 'method' => 'delete'],
            ['class' => PromoCampaignCacheInvalidator::class, 'method' => 'onScopeDelete']
        );

        // Кампанія вмикається й вимикається за датою, без жодного запису в
        // базу, тож інвалідатор сутності цього переходу не бачить.
        $this->registerSchedule(
            new Schedule([PromoBoundaryWatcher::class, 'invalidateWhenActiveSetChanges'])
                ->name('Promo: invalidate cache on campaign window boundaries')
                ->time('* * * * *')
                ->overlap(false)
                ->timeout(60)
        );

        // OkayCMS/Feeds
        $feedPreloadHook = ['class' => PromoFeedsExtender::class, 'method' => 'setFeedContextAndPreload'];
        foreach ([
            YmlAdapter::class,
            FacebookAdapter::class,
            GoogleMerchantAdapter::class,
            HotlineAdapter::class,
            PriceUaAdapter::class,
            PromUaAdapter::class,
            RozetkaAdapter::class,
            EpitsentrAdapter::class,
        ] as $adapterClass) {
            if (class_exists($adapterClass) && method_exists($adapterClass, 'getQuery')) {
                $this->registerChainExtension(
                    ['class' => $adapterClass, 'method' => 'getQuery'],
                    $feedPreloadHook
                );
            }
        }

        if (class_exists(AbstractPresetAdapter::class) && method_exists(AbstractPresetAdapter::class, 'modifyItem')) {
            $this->registerChainExtension(
                ['class' => AbstractPresetAdapter::class, 'method' => 'modifyItem'],
                ['class' => PromoFeedsExtender::class, 'method' => 'attachPromoToProduct']
            );
        }

        if (class_exists(GoogleMerchantAdapter::class) && method_exists(GoogleMerchantAdapter::class, 'getItem')) {
            $this->registerChainExtension(
                ['class' => GoogleMerchantAdapter::class, 'method' => 'getItem'],
                ['class' => PromoFeedsExtender::class, 'method' => 'appendSaleDateToFeedsGMItem']
            );
        }

        if (class_exists(FacebookAdapter::class) && method_exists(FacebookAdapter::class, 'getItem')) {
            $this->registerChainExtension(
                ['class' => FacebookAdapter::class, 'method' => 'getItem'],
                ['class' => PromoFeedsExtender::class, 'method' => 'appendSaleDateToFeedsFBItem']
            );
        }

        // OkayCMS/GoogleMerchant
        if (class_exists(GoogleMerchantHelper::class)) {
            if (method_exists(GoogleMerchantHelper::class, 'getQuery')) {
                $this->registerChainExtension(
                    ['class' => GoogleMerchantHelper::class, 'method' => 'getQuery'],
                    ['class' => PromoGoogleMerchantExtender::class, 'method' => 'preloadForFeed']
                );
            }

            if (method_exists(GoogleMerchantHelper::class, 'getItem')) {
                $this->registerChainExtension(
                    ['class' => GoogleMerchantHelper::class, 'method' => 'getItem'],
                    ['class' => PromoGoogleMerchantExtender::class, 'method' => 'applyPromoToItem']
                );
            }
        }

        $this->registerMerchantApiExtensions();
    }

    /** Sviat/MerchantApi від 2.0 збирає записи сам — без нього підключення просто немає (сток). */
    private function registerMerchantApiExtensions(): void
    {
        if (!class_exists(CatalogItemBuilder::class)) {
            return;
        }
        $this->registerChainExtension(
            ['class' => CatalogItemBuilder::class, 'method' => 'getQuery'],
            ['class' => PromoGoogleMerchantExtender::class, 'method' => 'preloadForMerchantApi']
        );
        $this->registerChainExtension(
            ['class' => CatalogItemBuilder::class, 'method' => 'getItem'],
            ['class' => PromoGoogleMerchantExtender::class, 'method' => 'applyPromoToItem']
        );
    }

    /**
     * install() уже створює таблицю порогів, а update_* виконуються й на чистій
     * інсталяції, тож голий CREATE TABLE тут упав би.
     */
    public function update_1_0_19(): void
    {
        $this->migrateEntityField(
            PromoCampaignEntity::class,
            new EntityField('promo_type')->setTypeEnum([
                PromoCampaignEntity::TYPE_PERCENT,
                PromoCampaignEntity::TYPE_QUANTITY,
                PromoCampaignEntity::TYPE_FIXED,
                PromoCampaignEntity::TYPE_GIFT,
                PromoCampaignEntity::TYPE_BUNDLE_3X2,
                PromoCampaignEntity::TYPE_FREE_SHIPPING,
            ], false)->setDefault(PromoCampaignEntity::TYPE_PERCENT)->setIndex()
        );
        $this->migrateEntityField(
            PromoCampaignEntity::class,
            new EntityField('round_final_price')->setTypeTinyInt(1, true)->setDefault(0)
        );
        // До 1.0.19 точність передавалась двома числами, а setTypeDecimal() бере її одним рядком
        // ('10,2'): колонки виходили без дробової частини, і 7.5 % зберігалось як 8 %.
        foreach (self::moneyFields() as $field) {
            $this->migrateEntityField(PromoCampaignEntity::class, $field);
        }
        if (!$this->tableExists(PromoQuantityTierEntity::getTable())) {
            $this->migrateEntityTable(PromoQuantityTierEntity::class, self::quantityTierFields());
        }
        // Поля в формі не було ніколи, тож там скрізь 0, а порядок акцій задає position.
        // На чистій інсталяції колонки вже немає; DROP COLUMN IF EXISTS не підтримує MySQL.
        if ($this->columnExists(PromoCampaignEntity::getTable(), 'priority')) {
            $this->runStatement('ALTER TABLE `' . PromoCampaignEntity::getTable() . '` DROP COLUMN `priority`');
        }
    }

    /** Наявні акції отримують 0, тобто без порогу, і поводяться як до 2.1.0. */
    public function update_2_1_0(): void
    {
        $this->migrateEntityField(PromoCampaignEntity::class, self::minProductPriceField());
    }

    private static function minProductPriceField(): EntityField
    {
        return new EntityField('min_product_price')->setTypeDecimal('14,4', false)->setDefault(0);
    }

    /** @return EntityField[] */
    private static function moneyFields(): array
    {
        return [
            new EntityField('min_order_amount')->setTypeDecimal('14,4', false)->setDefault(0),
            new EntityField('discount_percent')->setTypeDecimal('10,2')->setNullable(),
            new EntityField('discount_fixed')->setTypeDecimal('14,4')->setNullable(),
        ];
    }

    /** @return EntityField[] */
    private static function quantityTierFields(): array
    {
        return [
            new EntityField('id')->setIndexPrimaryKey()->setTypeInt(11, false)->setAutoIncrement(),
            new EntityField('promo_id')->setTypeInt(11)->setIndex(),
            new EntityField('min_quantity')->setTypeInt(11)->setIndex(),
            new EntityField('percent')->setTypeDecimal('5,2', false),
        ];
    }

    private function tableExists(string $table): bool
    {
        return $this->runStatement("SELECT 1 FROM `{$table}` LIMIT 1");
    }

    private function columnExists(string $table, string $column): bool
    {
        $database = ServiceLocator::getInstance()->getService(Database::class);
        if (!$this->runStatement("SHOW COLUMNS FROM `{$table}` LIKE '{$column}'")) {
            return false;
        }

        return !empty($database->result());
    }

    private function runStatement(string $statement): bool
    {
        $locator = ServiceLocator::getInstance();
        $query = $locator->getService(QueryFactory::class)->newSqlQuery()->setStatement($statement);

        return $locator->getService(Database::class)->query($query) === true;
    }

    public function update_1_0_2(): void
    {
        $this->migrateEntityField(
            PromoCampaignEntity::class,
            new EntityField('image_width')->setTypeInt(11, true)->setDefault(PromoCampaignEntity::DEFAULT_IMAGE_WIDTH)
        );
        $this->migrateEntityField(
            PromoCampaignEntity::class,
            new EntityField('image_height')->setTypeInt(11, true)->setDefault(PromoCampaignEntity::DEFAULT_IMAGE_HEIGHT)
        );
        $this->migrateEntityField(
            PromoCampaignEntity::class,
            new EntityField('image_mobile_width')->setTypeInt(11, true)->setDefault(PromoCampaignEntity::DEFAULT_IMAGE_MOBILE_WIDTH)
        );
        $this->migrateEntityField(
            PromoCampaignEntity::class,
            new EntityField('image_mobile_height')->setTypeInt(11, true)->setDefault(PromoCampaignEntity::DEFAULT_IMAGE_MOBILE_HEIGHT)
        );
        $this->migrateEntityField(
            PromoCampaignEntity::class,
            new EntityField('caption_banner_width')->setTypeInt(11, true)->setDefault(PromoCampaignEntity::DEFAULT_CAPTION_BANNER_WIDTH)
        );
        $this->migrateEntityField(
            PromoCampaignEntity::class,
            new EntityField('caption_banner_height')->setTypeInt(11, true)->setDefault(PromoCampaignEntity::DEFAULT_CAPTION_BANNER_HEIGHT)
        );
    }

    public function update_1_0_4(): void
    {
        $this->migrateEntityField(
            PromoCampaignEntity::class,
            new EntityField('catalog_image')->setTypeVarchar(255)->setDefault('')
        );
        $this->migrateEntityField(
            PromoCampaignEntity::class,
            new EntityField('catalog_image_width')->setTypeInt(11, true)->setDefault(PromoCampaignEntity::DEFAULT_CATALOG_IMAGE_WIDTH)
        );
        $this->migrateEntityField(
            PromoCampaignEntity::class,
            new EntityField('catalog_image_height')->setTypeInt(11, true)->setDefault(PromoCampaignEntity::DEFAULT_CATALOG_IMAGE_HEIGHT)
        );
    }

    public function update_1_0_5(): void
    {
        $this->migrateEntityField(
            PromoCampaignEntity::class,
            new EntityField('exclude_no_image')->setTypeTinyInt(1, true)->setDefault(0)
        );
    }

    /**
     * 2.0: акції, що діяли у фідах GoogleMerchant, діють і в Google через Sviat/MerchantApi. Ідемпотентно:
     * update_* виконуються й на чистій інсталяції.
     */
    public function update_2_0_0(): void
    {
        // Без індексу: колонка лише міняє список значень, індекс у неї вже є.
        $this->migrateEntityField(
            PromoFeedLinkEntity::class,
            new EntityField('feed_type')->setTypeEnum(PromoFeedLinkEntity::TYPES)->setDefault(PromoFeedLinkEntity::TYPE_FEEDS)
        );

        $locator = ServiceLocator::getInstance();
        $links = $locator->getService(EntityFactory::class)->get(PromoFeedLinkEntity::class);
        $rows = array_map(static fn(object $row) => (array) $row, $links->noLimit()->find());
        foreach (PromoFeedLinkEntity::promoIdsMissingMerchantApi($rows) as $promoId) {
            $links->add([
                'promo_id' => $promoId,
                'feed_type' => PromoFeedLinkEntity::TYPE_MERCHANT_API,
                'feed_id' => PromoFeedLinkEntity::MERCHANT_API_FEED_ID,
            ]);
        }
    }
}
