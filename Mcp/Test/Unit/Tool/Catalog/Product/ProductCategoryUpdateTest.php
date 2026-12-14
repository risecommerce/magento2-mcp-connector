<?php
/**
 * @author    Risecommerce <info@risecommerce.com>
 * @copyright Copyright (c) Risecommerce, Ltd. (https://risecommerce.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Risecommerce\Mcp\Test\Unit\Tool\Catalog\Product;

use Risecommerce\Mcp\Model\CatalogEntityFinder;
use Risecommerce\Mcp\Tool\Catalog\Product\ProductCategoryUpdate;
use Magento\Catalog\Api\CategoryLinkRepositoryInterface;
use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryProductLinkInterface;
use Magento\Catalog\Api\Data\CategoryProductLinkInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ProductCategoryUpdateTest extends TestCase
{
    /** @var ProductRepositoryInterface&MockObject */
    private ProductRepositoryInterface $productRepository;

    /** @var CategoryRepositoryInterface&MockObject */
    private CategoryRepositoryInterface $categoryRepository;

    /** @var CategoryLinkRepositoryInterface&MockObject */
    private CategoryLinkRepositoryInterface $linkRepository;

    /** @var CategoryProductLinkInterfaceFactory&MockObject */
    private CategoryProductLinkInterfaceFactory $linkFactory;

    private ProductCategoryUpdate $tool;

    protected function setUp(): void
    {
        $this->productRepository = $this->createMock(ProductRepositoryInterface::class);
        $this->categoryRepository = $this->createMock(CategoryRepositoryInterface::class);
        $this->linkRepository = $this->createMock(CategoryLinkRepositoryInterface::class);
        $this->linkFactory = $this->createMock(CategoryProductLinkInterfaceFactory::class);

        $this->tool = new ProductCategoryUpdate(
            new CatalogEntityFinder($this->productRepository, $this->categoryRepository),
            $this->productRepository,
            $this->categoryRepository,
            $this->linkRepository,
            $this->linkFactory
        );
    }

    public function testSchemaExposesAddAndRemoveLists(): void
    {
        $schema = $this->tool->getInputSchema();
        $this->assertArrayHasKey('add_category_ids', $schema['properties']);
        $this->assertArrayHasKey('remove_category_ids', $schema['properties']);
        $this->assertSame('array', $schema['properties']['remove_category_ids']['type']);
    }

    public function testRequiresAtLeastOneList(): void
    {
        $this->expectException(LocalizedException::class);
        $this->tool->execute(['sku' => 'A']);
    }

    public function testRejectsIdInBothLists(): void
    {
        $this->expectException(LocalizedException::class);
        $this->tool->execute(['sku' => 'A', 'add_category_ids' => [5], 'remove_category_ids' => [5]]);
    }

    public function testUnknownCategoryAbortsBeforeAnyWrite(): void
    {
        $this->categoryRepository->method('get')->willThrowException(new NoSuchEntityException());
        $this->linkRepository->expects($this->never())->method('deleteByIds');
        $this->linkRepository->expects($this->never())->method('save');

        $this->expectException(LocalizedException::class);
        $this->tool->execute(['sku' => 'A', 'remove_category_ids' => [999]]);
    }

    public function testMovesProductBetweenCategories(): void
    {
        $before = $this->productMock('A', [3, 5]);
        $after = $this->productMock('A', [3, 12]);
        $queue = [$before, $after];
        $this->productRepository->method('get')->willReturnCallback(
            function () use (&$queue) {
                return array_shift($queue);
            }
        );

        $this->linkRepository->expects($this->once())->method('deleteByIds')->with(5, 'A');

        $link = $this->createMock(CategoryProductLinkInterface::class);
        $link->expects($this->once())->method('setSku')->with('A');
        $link->expects($this->once())->method('setCategoryId')->with('12');
        $this->linkFactory->method('create')->willReturn($link);
        $this->linkRepository->expects($this->once())->method('save')->with($link);

        $result = $this->tool->execute([
            'sku' => 'A',
            'remove_category_ids' => [5],
            'add_category_ids' => [12],
        ]);

        $data = json_decode($result->getContent()[0]['text'], true);
        $this->assertFalse($result->isError());
        $this->assertSame([3, 5], $data['categories_before']);
        $this->assertSame([3, 12], $data['categories_after']);
        $this->assertSame([5], $data['removed']);
        $this->assertSame([12], $data['added']);
    }

    public function testSkipsNoOpChanges(): void
    {
        $this->productRepository->method('get')->willReturn($this->productMock('A', [3]));
        $this->linkRepository->expects($this->never())->method('deleteByIds');
        $this->linkRepository->expects($this->never())->method('save');

        $result = $this->tool->execute([
            'sku' => 'A',
            'remove_category_ids' => [8],
            'add_category_ids' => [3],
        ]);

        $data = json_decode($result->getContent()[0]['text'], true);
        $this->assertCount(2, $data['skipped']);
        $this->assertSame([], $data['added']);
        $this->assertSame([], $data['removed']);
    }

    public function testFailureIsReportedAsError(): void
    {
        $this->productRepository->method('get')->willReturn($this->productMock('A', [5]));
        $this->linkRepository->method('deleteByIds')->willThrowException(new \RuntimeException('boom'));

        $result = $this->tool->execute(['sku' => 'A', 'remove_category_ids' => [5]]);

        $data = json_decode($result->getContent()[0]['text'], true);
        $this->assertTrue($result->isError());
        $this->assertSame('boom', $data['failed'][0]['error']);
    }

    /**
     * @param string $sku
     * @param array<int, int> $categoryIds
     * @return Product&MockObject
     */
    private function productMock(string $sku, array $categoryIds): Product
    {
        $product = $this->createMock(Product::class);
        $product->method('getSku')->willReturn($sku);
        $product->method('getId')->willReturn(42);
        $product->method('getCategoryIds')->willReturn($categoryIds);
        return $product;
    }
}
