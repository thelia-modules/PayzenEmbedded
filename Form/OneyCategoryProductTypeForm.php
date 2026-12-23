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
namespace PayzenEmbedded\Form;

use PayzenEmbedded\PayzenEmbedded;
use PayzenEmbedded\Service\CategoryProductTypes;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Thelia\Form\BaseForm;
use Thelia\Model\CategoryQuery;
use Thelia\Model\Map\CategoryTableMap;

/**
 * The type of product Oney is told for the products of each category: one choice per category,
 * left empty by a category that takes the type of the category above it.
 */
class OneyCategoryProductTypeForm extends BaseForm
{
    use OneyProductTypeChoices;

    public const FIELD_PREFIX = 'category_';

    protected function buildForm(): void
    {
        $types = CategoryProductTypes::all();
        $choices = $this->productTypeChoices();

        foreach (CategoryQuery::create()->select([CategoryTableMap::COL_ID])->find() as $categoryId) {
            $this->formBuilder->add(self::FIELD_PREFIX . (int) $categoryId, ChoiceType::class, [
                'required' => false,
                'choices' => $choices,
                'placeholder' => $this->trans('Same as the category above'),
                'data' => $types[(int) $categoryId] ?? null,
                'label' => false,
            ]);
        }
    }

    protected function trans($string, $args = []): string
    {
        return $this->translator->trans($string, $args, PayzenEmbedded::DOMAIN_NAME);
    }
}
