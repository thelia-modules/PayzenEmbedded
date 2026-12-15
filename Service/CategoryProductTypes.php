<?php

declare(strict_types=1);

/*************************************************************************************/
/*      This file is part of the Thelia package.                                     */
/*                                                                                   */
/*      Copyright (c) OpenStudio                                                     */
/*      email : dev@thelia.net                                                       */
/*      web : http://www.thelia.net                                                  */
/*                                                                                   */
/*      For the full copyright and license information, please view the LICENSE.txt  */
/*      file that was distributed with this source code.                             */
/*************************************************************************************/

namespace PayzenEmbedded\Service;

use PayzenEmbedded\LyraClient\Oney;
use PayzenEmbedded\Model\PayzenEmbeddedCategoryProductType;
use PayzenEmbedded\Model\PayzenEmbeddedCategoryProductTypeQuery;
use PayzenEmbedded\PayzenEmbedded;
use Propel\Runtime\Propel;
use Thelia\Model\CategoryQuery;
use Thelia\Model\Map\CategoryTableMap;
use Thelia\Model\ProductQuery;

/**
 * The type of product Oney asks for on each line of the cart. The shop holds nothing of the kind: the
 * type is set by category, a category that has none takes the one of its parent category, and what
 * no category answers takes the default type of the module configuration.
 */
final class CategoryProductTypes
{
    /**
     * The type of a product by its reference, as an order line holds it: the one of its default
     * category. A product the shop no longer holds takes the default type.
     *
     * @return string|null null when neither a category nor the configuration names a type
     */
    public static function ofProductRef(string $productRef): ?string
    {
        $product = '' === $productRef ? null : ProductQuery::create()->findOneByRef($productRef);

        return null === $product ? self::defaultType() : self::ofCategory((int) $product->getDefaultCategoryId());
    }

    /**
     * @return string|null null when neither the category, one above it, nor the configuration names a type
     */
    public static function ofCategory(int $categoryId): ?string
    {
        $types = self::all();
        $seen = [];

        // Up to the root. A category met twice is a loop in the tree: nothing more to read there.
        while ($categoryId > 0 && !isset($seen[$categoryId])) {
            if (isset($types[$categoryId])) {
                return $types[$categoryId];
            }

            $seen[$categoryId] = true;
            $category = CategoryQuery::create()->findPk($categoryId);
            $categoryId = null === $category ? 0 : (int) $category->getParent();
        }

        return self::defaultType();
    }

    public static function defaultType(): ?string
    {
        $default = (string) PayzenEmbedded::getConfigValue('oney_default_product_type', '');

        return Oney::isProductType($default) ? $default : null;
    }

    /**
     * @return array<int, string> the type each category was given, by category id
     */
    public static function all(): array
    {
        $types = [];

        foreach (PayzenEmbeddedCategoryProductTypeQuery::create()->find() as $row) {
            // A value the platform does not know (a table written by hand) is no type.
            if (Oney::isProductType($row->getProductType())) {
                $types[(int) $row->getCategoryId()] = (string) $row->getProductType();
            }
        }

        return $types;
    }

    /**
     * Write the type of each category given, a category given no type losing the one it had. A
     * category that is not given is left as it is.
     *
     * @param array<int, string|null> $types by category id
     */
    public static function apply(array $types): void
    {
        $connection = Propel::getWriteConnection(CategoryTableMap::DATABASE_NAME);

        $connection->transaction(static function () use ($types, $connection): void {
            foreach ($types as $categoryId => $productType) {
                $row = PayzenEmbeddedCategoryProductTypeQuery::create()->findPk((int) $categoryId, $connection);

                if (!Oney::isProductType($productType)) {
                    $row?->delete($connection);

                    continue;
                }

                ($row ?? (new PayzenEmbeddedCategoryProductType())->setCategoryId((int) $categoryId))
                    ->setProductType($productType)
                    ->save($connection);
            }
        });
    }

    /**
     * The categories of the shop as the back-office lists them, each under its parent.
     *
     * @return list<array{id: int, title: string, level: int}>
     */
    public static function tree(string $locale): array
    {
        $children = [];

        foreach (CategoryQuery::create()->joinWithI18n($locale)->orderByPosition()->find() as $category) {
            $title = trim((string) $category->setLocale($locale)->getTitle());

            $children[(int) $category->getParent()][] = [
                'id' => (int) $category->getId(),
                // A category not translated in this language is still to be given a type.
                'title' => '' === $title ? '#' . $category->getId() : $title,
            ];
        }

        $tree = [];
        $descend = static function (int $parentId, int $level) use (&$descend, &$tree, &$children): void {
            $siblings = $children[$parentId] ?? [];
            // Read once: a category that is its own ancestor is not listed again.
            unset($children[$parentId]);

            foreach ($siblings as $category) {
                $tree[] = $category + ['level' => $level];
                $descend($category['id'], $level + 1);
            }
        };

        $descend(0, 0);

        return $tree;
    }
}
