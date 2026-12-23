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

/**
 * The types of product Oney knows, labelled for the back-office.
 */
trait OneyProductTypeChoices
{
    /**
     * @return array<string, string> the type by its label
     */
    protected function productTypeChoices(): array
    {
        return [
            $this->trans('Food and grocery') => 'FOOD_AND_GROCERY',
            $this->trans('Cars and motorbikes') => 'AUTOMOTIVE',
            $this->trans('Entertainment and culture') => 'ENTERTAINMENT',
            $this->trans('Home and garden') => 'HOME_AND_GARDEN',
            $this->trans('Home appliances') => 'HOME_APPLIANCE',
            $this->trans('Auctions and group buying') => 'AUCTION_AND_GROUP_BUYING',
            $this->trans('Flowers and gifts') => 'FLOWERS_AND_GIFTS',
            $this->trans('Computers and software') => 'COMPUTER_AND_SOFTWARE',
            $this->trans('Health and beauty') => 'HEALTH_AND_BEAUTY',
            $this->trans('Services for individuals') => 'SERVICE_FOR_INDIVIDUAL',
            $this->trans('Services for businesses') => 'SERVICE_FOR_BUSINESS',
            $this->trans('Sports') => 'SPORTS',
            $this->trans('Clothing and accessories') => 'CLOTHING_AND_ACCESSORIES',
            $this->trans('Travel') => 'TRAVEL',
            $this->trans('Audio, photo and video') => 'HOME_AUDIO_PHOTO_VIDEO',
            $this->trans('Telephony') => 'TELEPHONY',
        ];
    }
}
