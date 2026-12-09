<?php

declare(strict_types=1);

namespace Smile\RetailerOffer\Model\Layer\Filter;

use Magento\Catalog\Model\Layer;
use Magento\Catalog\Model\Layer\Filter\DataProvider\Price as DataProviderPrice;
use Magento\Catalog\Model\Layer\Filter\DataProvider\PriceFactory;
use Magento\Catalog\Model\Layer\Filter\Dynamic\AlgorithmFactory;
use Magento\Catalog\Model\Layer\Filter\Item\DataBuilder;
use Magento\Catalog\Model\Layer\Filter\ItemFactory;
use Magento\Catalog\Model\ResourceModel\Layer\Filter\Price as ResourceModelFilterPrice;
use Magento\Customer\Model\Session;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Framework\Search\Dynamic\Algorithm;
use Magento\Store\Model\StoreManagerInterface;
use Smile\ElasticsuiteCatalog\Model\Layer\Filter\DecimalFilterTrait;
use Smile\ElasticsuiteCatalog\Model\ResourceModel\Product\Fulltext\Collection;
use Smile\ElasticsuiteCatalog\Model\Search\Request\Field\Mapper;
use Smile\ElasticsuiteCore\Search\Request\Query\QueryFactory;
use Smile\ElasticsuiteCore\Search\Request\QueryInterface;
use Smile\RetailerOffer\Helper\Settings;
use Smile\StoreLocator\CustomerData\CurrentStore;

/**
 * Custom Price model.
 * Used to work with Offer Prices instead of web prices.
 *
 * @SuppressWarnings(PHPMD.CookieAndSessionMisuse)
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class Price extends \Smile\ElasticsuiteCatalog\Model\Layer\Filter\Price
{
    use DecimalFilterTrait;

    private DataProviderPrice $dataProvider;

    /**
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        ItemFactory $filterItemFactory,
        StoreManagerInterface $storeManager,
        Layer $layer,
        DataBuilder $itemDataBuilder,
        ResourceModelFilterPrice $resource,
        Session $customerSession,
        Algorithm $priceAlgorithm,
        PriceCurrencyInterface $priceCurrency,
        AlgorithmFactory $algorithmFactory,
        PriceFactory $dataProviderFactory,
        private Settings $settingsHelper,
        private CurrentStore $currentStore,
        private QueryFactory $queryFactory,
        private Mapper $requestFieldMapper,
        array $data = []
    ) {
        parent::__construct(
            $filterItemFactory,
            $storeManager,
            $layer,
            $itemDataBuilder,
            $resource,
            $customerSession,
            $priceAlgorithm,
            $priceCurrency,
            $algorithmFactory,
            $dataProviderFactory,
            $queryFactory,
            $requestFieldMapper,
            $data
        );

        $this->dataProvider = $dataProviderFactory->create(['layer' => $this->getLayer()]);
    }

    /**
     * @inheritdoc
     */
    public function apply(RequestInterface $request)
    {
        if (!$this->getRetailerId() || !$this->settingsHelper->useStoreOffers()) {
            return parent::apply($request);
        }

        $filter = $request->getParam($this->getRequestVar());
        if ($filter && !is_array($filter)) {
            $filterParams = explode(',', $filter);
            $filter = $this->dataProvider->validateFilter($filterParams[0]);

            if ($filter) {
                $this->dataProvider->setInterval($filter);
                // @phpstan-ignore-next-line
                $priorFilters = $this->dataProvider->getPriorFilters($filterParams);
                if ($priorFilters) {
                    $this->dataProvider->setPriorIntervals($priorFilters);
                }

                [$fromValue, $toValue] = $filter;
                $this->setCurrentValue(['from' => $fromValue, 'to' => $toValue]);

                $this->addQueryFilter($this->getRangeBounds($fromValue, $toValue));

                $this->getLayer()->getState()->addFilter(
                    // @phpstan-ignore-next-line
                    $this->_createItem($this->_renderRangeLabel(empty($fromValue) ? 0 : $fromValue, $toValue), $filter)
                );
            }
        }

        return $this;
    }

    /**
     * Retrieve current retailer Id.
     */
    private function getRetailerId(): ?int
    {
        $retailerId = null;
        if ($this->currentStore->getRetailer() && $this->currentStore->getRetailer()->getId()) {
            $retailerId = (int) $this->currentStore->getRetailer()->getId();
        }

        return $retailerId;
    }

    /**
     * Retrieve the field the price facet is read from: offer price of the current retailer, web price otherwise.
     *
     * DecimalFilterTrait::_getItemsData() runs in this class scope and the parent method is private.
     *
     * @SuppressWarnings(PHPMD.UnusedPrivateMethod)
     */
    private function getFilterField(): string
    {
        if (!$this->getRetailerId() || !$this->settingsHelper->useStoreOffers()) {
            return $this->requestFieldMapper->getMappedFieldName('price');
        }

        return 'offer.price';
    }

    /**
     * Build the price range bounds, with an exclusive upper bound unless both bounds are equal.
     *
     * @return array<string, float>
     */
    private function getRangeBounds(string $fromValue, string $toValue): array
    {
        $from = $fromValue === '' ? null : (float) $fromValue;
        $to = $toValue === '' ? null : (float) $toValue;

        if ($from !== null && $from === $to) {
            return ['gte' => $from, 'lte' => $to];
        }

        return array_filter(['gte' => $from, 'lt' => $to], 'is_float');
    }

    /**
     * Compute proper price interval for current Retailer.
     *
     * @param array<string, float> $bounds Range bounds keyed by gte, lt or lte.
     */
    private function addQueryFilter(array $bounds): void
    {
        $sellerIdFilter = $this->queryFactory->create(
            QueryInterface::TYPE_TERM,
            ['field' => 'offer.seller_id', 'value' => $this->getRetailerId()]
        );
        $mustClause  = ['must' => [$sellerIdFilter]];

        $rangeFilter = $this->queryFactory->create(
            QueryInterface::TYPE_RANGE,
            ['field' => 'offer.price', 'bounds' => $bounds]
        );
        $mustClause['must'][] = $rangeFilter;

        $boolFilter   = $this->queryFactory->create(QueryInterface::TYPE_BOOL, $mustClause);
        $nestedFilter = $this->queryFactory->create(
            QueryInterface::TYPE_NESTED,
            ['path' => 'offer', 'query' => $boolFilter]
        );

        /** @var Collection $collection */
        $collection = $this->getLayer()->getProductCollection();
        $collection->addQueryFilter($nestedFilter);
    }
}
