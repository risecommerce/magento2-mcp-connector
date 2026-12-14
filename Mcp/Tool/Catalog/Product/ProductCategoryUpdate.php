<?php
/**
 * @author    Risecommerce <info@risecommerce.com>
 * @copyright Copyright (c) Risecommerce, Ltd. (https://risecommerce.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Risecommerce\Mcp\Tool\Catalog\Product;

use Risecommerce\Mcp\Api\ToolInterface;
use Risecommerce\Mcp\Api\ToolResultInterface;
use Risecommerce\Mcp\Api\UnderlyingAclAwareInterface;
use Risecommerce\Mcp\Model\CatalogEntityFinder;
use Risecommerce\Mcp\Model\Tool\Schema\Builder\ArrayBuilder;
use Risecommerce\Mcp\Model\Tool\Schema\Builder\IntegerBuilder;
use Risecommerce\Mcp\Model\Tool\Schema\Builder\StringBuilder;
use Risecommerce\Mcp\Model\Tool\Schema\Schema;
use Risecommerce\Mcp\Model\Tool\ToolResult;
use Risecommerce\Mcp\Model\Tool\WriteMode;
use Magento\Catalog\Api\CategoryLinkRepositoryInterface;
use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryProductLinkInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Throwable;

/**
 * MCP write tool `catalog.product.category.update`.
 *
 * Adds a product to and/or removes it from specific categories, leaving every
 * other category assignment untouched. Goes through the category-link service
 * contract rather than saving the product, because a product save with
 * `category_ids` never removes assignments reliably (an empty or shorter list
 * is silently ignored), whereas the link repository adds and deletes one link
 * at a time.
 */
class ProductCategoryUpdate implements ToolInterface, UnderlyingAclAwareInterface
{
    public const TOOL_NAME = 'catalog.product.category.update';
    public const ACL_RESOURCE = 'Risecommerce_McpCatalogTools::tool_catalog_product_category_update';

    private const MAX_CATEGORIES_PER_LIST = 100;

    /**
     * @param CatalogEntityFinder $entityFinder
     * @param ProductRepositoryInterface $productRepository
     * @param CategoryRepositoryInterface $categoryRepository
     * @param CategoryLinkRepositoryInterface $categoryLinkRepository
     * @param CategoryProductLinkInterfaceFactory $linkFactory
     */
    public function __construct(
        private readonly CatalogEntityFinder $entityFinder,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly CategoryRepositoryInterface $categoryRepository,
        private readonly CategoryLinkRepositoryInterface $categoryLinkRepository,
        private readonly CategoryProductLinkInterfaceFactory $linkFactory
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getName(): string
    {
        return self::TOOL_NAME;
    }

    /**
     * @inheritDoc
     */
    public function getTitle(): string
    {
        return 'Update Product Categories';
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return 'Assign a product to categories and/or unassign it from categories. '
            . 'Identify the product with `id` or `sku`. Pass `add_category_ids` to '
            . 'assign and `remove_category_ids` to unassign; both can be used in one '
            . 'call to move a product from one category to another. Categories not '
            . 'listed are left untouched. Already-assigned adds and not-assigned '
            . 'removes are skipped, so the call is safe to repeat. Use this tool '
            . '(not `catalog.product.update`) to remove a product from a category.';
    }

    /**
     * @inheritDoc
     */
    public function getInputSchema(): array
    {
        return Schema::object()
            ->integer('id', fn (IntegerBuilder $i) => $i->minimum(1))
            ->string('sku', fn (StringBuilder $s) => $s->minLength(1))
            ->array('add_category_ids', fn (ArrayBuilder $a) => $a
                ->ofIntegers(fn (IntegerBuilder $i) => $i->minimum(1))
                ->maxItems(self::MAX_CATEGORIES_PER_LIST)
                ->description('Category ids to assign the product to.'))
            ->array('remove_category_ids', fn (ArrayBuilder $a) => $a
                ->ofIntegers(fn (IntegerBuilder $i) => $i->minimum(1))
                ->maxItems(self::MAX_CATEGORIES_PER_LIST)
                ->description('Category ids to unassign the product from.'))
            ->toArray();
    }

    /**
     * @inheritDoc
     */
    public function getAclResource(): string
    {
        return self::ACL_RESOURCE;
    }

    /**
     * @inheritDoc
     */
    public function getUnderlyingAclResource(): ?string
    {
        return 'Magento_Catalog::products';
    }

    /**
     * @inheritDoc
     */
    public function getWriteMode(): WriteMode
    {
        return WriteMode::WRITE;
    }

    /**
     * @inheritDoc
     */
    public function getConfirmationRequired(): bool
    {
        return true;
    }

    /**
     * @inheritDoc
     */
    public function execute(array $arguments): ToolResultInterface
    {
        $add = $this->idList($arguments, 'add_category_ids');
        $remove = $this->idList($arguments, 'remove_category_ids');

        if ($add === [] && $remove === []) {
            throw new LocalizedException(
                __('Provide at least one of "add_category_ids" or "remove_category_ids".')
            );
        }
        $overlap = array_values(array_intersect($add, $remove));
        if ($overlap !== []) {
            throw new LocalizedException(
                __(
                    'Category ids %1 appear in both add_category_ids and remove_category_ids.',
                    implode(', ', $overlap)
                )
            );
        }

        // Fail before touching anything if a category id is wrong.
        foreach (array_merge($add, $remove) as $categoryId) {
            try {
                $this->categoryRepository->get($categoryId);
            } catch (NoSuchEntityException $e) {
                throw new LocalizedException(__('Category %1 not found.', $categoryId), $e);
            }
        }

        $product = $this->entityFinder->productFrom($arguments);
        $sku = (string) $product->getSku();
        $productId = (int) $product->getId();
        $before = $this->currentCategoryIds($product);

        $removed = [];
        $added = [];
        $skipped = [];
        $failed = [];

        foreach ($remove as $categoryId) {
            if (!in_array($categoryId, $before, true)) {
                $skipped[] = ['category_id' => $categoryId, 'action' => 'remove', 'reason' => 'not assigned'];
                continue;
            }
            try {
                $this->categoryLinkRepository->deleteByIds($categoryId, $sku);
                $removed[] = $categoryId;
            } catch (Throwable $e) {
                $failed[] = ['category_id' => $categoryId, 'action' => 'remove', 'error' => $e->getMessage()];
            }
        }

        foreach ($add as $categoryId) {
            if (in_array($categoryId, $before, true)) {
                $skipped[] = ['category_id' => $categoryId, 'action' => 'add', 'reason' => 'already assigned'];
                continue;
            }
            try {
                $link = $this->linkFactory->create();
                $link->setSku($sku);
                $link->setCategoryId((string) $categoryId);
                $link->setPosition(0);
                $this->categoryLinkRepository->save($link);
                $added[] = $categoryId;
            } catch (Throwable $e) {
                $failed[] = ['category_id' => $categoryId, 'action' => 'add', 'error' => $e->getMessage()];
            }
        }

        $after = $this->reloadedCategoryIds($sku);

        $payload = [
            'entity_id' => $productId,
            'sku' => $sku,
            'categories_before' => $before,
            'categories_after' => $after,
            'added' => $added,
            'removed' => $removed,
            'skipped' => $skipped,
            'failed' => $failed,
        ];

        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new LocalizedException(__('Failed to encode category update result as JSON.'));
        }

        return new ToolResult(
            content: [['type' => 'text', 'text' => $json]],
            isError: $failed !== [],
            auditSummary: [
                'entity_id' => $productId,
                'sku' => $sku,
                'added' => $added,
                'removed' => $removed,
                'failed_count' => count($failed),
            ]
        );
    }

    /**
     * Validate and normalise one id-list argument into unique positive ints.
     *
     * @param array $arguments
     * @phpstan-param array<string, mixed> $arguments
     * @param string $key
     * @return array<int, int>
     * @throws LocalizedException
     */
    private function idList(array $arguments, string $key): array
    {
        if (!array_key_exists($key, $arguments) || $arguments[$key] === null) {
            return [];
        }
        if (!is_array($arguments[$key])) {
            throw new LocalizedException(__('"%1" must be an array of category ids.', $key));
        }
        if (count($arguments[$key]) > self::MAX_CATEGORIES_PER_LIST) {
            throw new LocalizedException(
                __('"%1" accepts at most %2 category ids.', $key, self::MAX_CATEGORIES_PER_LIST)
            );
        }
        $ids = [];
        foreach ($arguments[$key] as $id) {
            if (!is_numeric($id) || (int) $id < 1 || (string) (int) $id !== (string) $id) {
                throw new LocalizedException(__('"%1" must contain only positive integer ids.', $key));
            }
            $ids[] = (int) $id;
        }
        return array_values(array_unique($ids));
    }

    /**
     * @param \Magento\Catalog\Api\Data\ProductInterface $product
     * @return array<int, int>
     */
    private function currentCategoryIds($product): array
    {
        if ($product instanceof Product) {
            return $this->normalise($product->getCategoryIds());
        }
        return [];
    }

    /**
     * Re-read the assignments from the database; the repository instance cache
     * would otherwise return the pre-change product.
     *
     * @param string $sku
     * @return array<int, int>
     * @throws LocalizedException
     */
    private function reloadedCategoryIds(string $sku): array
    {
        try {
            $fresh = $this->productRepository->get($sku, false, 0, true);
        } catch (NoSuchEntityException $e) {
            throw new LocalizedException(__('Product with SKU "%1" not found.', $sku), $e);
        }
        return $this->currentCategoryIds($fresh);
    }

    /**
     * @param mixed $ids
     * @return array<int, int>
     */
    private function normalise(mixed $ids): array
    {
        if (!is_array($ids)) {
            return [];
        }
        $out = array_values(array_unique(array_map('intval', $ids)));
        sort($out);
        return $out;
    }
}
