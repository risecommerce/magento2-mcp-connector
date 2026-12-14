<?php
/**
 * @author    Risecommerce <info@risecommerce.com>
 * @copyright Copyright (c) Risecommerce, Ltd. (https://risecommerce.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Risecommerce\Mcp\Model;

use Magento\Catalog\Api\CategoryLinkRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryProductLinkInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;

/**
 * Makes a saved product's category assignments exactly match a given list.
 *
 * A product save with `category_ids` only ever adds links in practice (a
 * shorter or empty list is ignored), so removals have to go through the
 * category-link repository, one link at a time.
 */
class ProductCategoryLinker
{
    /**
     * @param ProductRepositoryInterface $productRepository
     * @param CategoryLinkRepositoryInterface $linkRepository
     * @param CategoryProductLinkInterfaceFactory $linkFactory
     */
    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
        private readonly CategoryLinkRepositoryInterface $linkRepository,
        private readonly CategoryProductLinkInterfaceFactory $linkFactory
    ) {
    }

    /**
     * @param string $sku
     * @param array<int, int> $desiredIds
     * @return array{added: array<int, int>, removed: array<int, int>, current: array<int, int>}
     */
    public function sync(string $sku, array $desiredIds): array
    {
        $desired = array_values(array_unique(array_map('intval', $desiredIds)));
        $current = $this->currentIds($sku);

        $removed = [];
        foreach (array_diff($current, $desired) as $categoryId) {
            $this->linkRepository->deleteByIds((int) $categoryId, $sku);
            $removed[] = (int) $categoryId;
        }

        $added = [];
        foreach (array_diff($desired, $current) as $categoryId) {
            $link = $this->linkFactory->create();
            $link->setSku($sku);
            $link->setCategoryId((string) $categoryId);
            $link->setPosition(0);
            $this->linkRepository->save($link);
            $added[] = (int) $categoryId;
        }

        return ['added' => $added, 'removed' => $removed, 'current' => $this->currentIds($sku)];
    }

    /**
     * @param string $sku
     * @return array<int, int>
     */
    private function currentIds(string $sku): array
    {
        $product = $this->productRepository->get($sku, false, 0, true);
        if (!$product instanceof Product) {
            return [];
        }
        $ids = array_values(array_unique(array_map('intval', (array) $product->getCategoryIds())));
        sort($ids);
        return $ids;
    }
}
