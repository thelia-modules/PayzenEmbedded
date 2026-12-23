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

namespace PayzenEmbedded\LyraClient;

/**
 * What the platform names of the Oney payments in instalments: its payment methods, and the values
 * it accepts for what Oney asks about the cart and the delivery.
 *
 * Oney is only offered in the SmartForm, to a payment created with the addresses of the customer,
 * the cart line by line and the delivery, see OneyPaymentDetails.
 */
final readonly class Oney
{
    /** The payment methods of Oney: in 3 or 4 instalments, in 10 or 12, and the payment later. */
    public const PAYMENT_METHODS = ['ONEY_3X_4X', 'ONEY_10X_12X', 'ONEY_PAYLATER'];

    /** The types of product of a cart line (customer.shoppingCart.cartItemInfo.productType). */
    public const PRODUCT_TYPES = [
        'FOOD_AND_GROCERY',
        'AUTOMOTIVE',
        'ENTERTAINMENT',
        'HOME_AND_GARDEN',
        'HOME_APPLIANCE',
        'AUCTION_AND_GROUP_BUYING',
        'FLOWERS_AND_GIFTS',
        'COMPUTER_AND_SOFTWARE',
        'HEALTH_AND_BEAUTY',
        'SERVICE_FOR_INDIVIDUAL',
        'SERVICE_FOR_BUSINESS',
        'SPORTS',
        'CLOTHING_AND_ACCESSORIES',
        'TRAVEL',
        'HOME_AUDIO_PHOTO_VIDEO',
        'TELEPHONY',
    ];

    /** A carrier brings the parcel to the address of the customer. */
    public const SHIPPING_PACKAGE_DELIVERY_COMPANY = 'PACKAGE_DELIVERY_COMPANY';

    /** The customer fetches the parcel in a pickup point of a carrier. */
    public const SHIPPING_RELAY_POINT = 'RELAY_POINT';

    /** The customer fetches the goods in the shop. */
    public const SHIPPING_RECLAIM_IN_SHOP = 'RECLAIM_IN_SHOP';

    public const SHIPPING_SPEED_STANDARD = 'STANDARD';

    public static function isProductType(?string $productType): bool
    {
        return null !== $productType && \in_array($productType, self::PRODUCT_TYPES, true);
    }
}
