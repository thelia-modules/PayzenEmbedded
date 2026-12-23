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

use PayzenEmbedded\Service\CategoryProductTypes;
use Thelia\Model\Order;
use Thelia\Model\OrderAddress;
use Thelia\Model\OrderProduct;

/**
 * What Oney studies before it finances an order, and the platform requires to offer it: who is
 * invoiced, who receives the order and how, and the cart line by line. Sent in the customer of
 * Charge/CreatePayment, next to the e-mail and the reference every payment carries.
 *
 * Read from the order, never from the session: the addresses and the lines are those the customer
 * validated, whoever asks for the payment form.
 */
final readonly class OneyPaymentDetails
{
    /** The delivery mode a delivery module of the shop declares, and how the platform names it. */
    private const SHIPPING_METHODS = [
        'delivery' => Oney::SHIPPING_PACKAGE_DELIVERY_COMPANY,
        'pickup' => Oney::SHIPPING_RELAY_POINT,
        'localPickup' => Oney::SHIPPING_RECLAIM_IN_SHOP,
    ];

    /**
     * @return array{billingDetails: array<string, string>, shippingDetails: array<string, string>, shoppingCart: array{shippingAmount: int, cartItemInfo: list<array<string, int|string>>}}
     */
    public static function ofOrder(Order $order): array
    {
        $invoiceAddress = $order->getOrderAddressRelatedByInvoiceOrderAddressId();
        $deliveryAddress = $order->getOrderAddressRelatedByDeliveryOrderAddressId();
        $currencyCode = (string) $order->getCurrency()->getCode();

        $company = trim((string) $invoiceAddress->getCompany());

        $billingDetails = [
            'language' => strtoupper((string) $order->getLang()?->getCode()),
            'category' => '' === $company ? 'PRIVATE' : 'COMPANY',
            'legalName' => $company,
            'phoneNumber' => self::firstFilled($invoiceAddress->getPhone(), $invoiceAddress->getCellphone()),
            'cellPhoneNumber' => trim((string) $invoiceAddress->getCellphone()),
        ] + self::addressOf($invoiceAddress);

        $shippingDetails = [
            'shippingMethod' => self::shippingMethodOf($order),
            'shippingSpeed' => Oney::SHIPPING_SPEED_STANDARD,
            // Oney calls the recipient: the number of the invoice stands in for a delivery address that has none.
            'phoneNumber' => self::firstFilled(
                $deliveryAddress->getPhone(),
                $deliveryAddress->getCellphone(),
                $invoiceAddress->getPhone(),
                $invoiceAddress->getCellphone()
            ),
        ] + self::addressOf($deliveryAddress);

        return [
            'billingDetails' => self::filled($billingDetails),
            'shippingDetails' => self::filled($shippingDetails),
            'shoppingCart' => [
                'shippingAmount' => RefundAmount::fromMajor((float) $order->getPostage(), $currencyCode),
                'cartItemInfo' => array_map(
                    static fn (OrderProduct $line): array => self::lineOf($line, $currencyCode),
                    array_values(iterator_to_array($order->getOrderProducts()))
                ),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function addressOf(OrderAddress $address): array
    {
        $street = trim((string) $address->getAddress1());
        $streetNumber = '';

        // The shop holds the number in the first line of the address, the platform wants it apart.
        if (1 === preg_match('/^(\d{1,5})\s*,?\s+(\S.*)$/u', $street, $parts)) {
            [, $streetNumber, $street] = $parts;
        }

        return [
            'firstName' => trim((string) $address->getFirstname()),
            'lastName' => trim((string) $address->getLastname()),
            'streetNumber' => $streetNumber,
            'address' => $street,
            // The second line carries the name of the pickup point of an order delivered to one.
            'address2' => trim((string) $address->getAddress2()),
            'zipCode' => trim((string) $address->getZipcode()),
            'city' => trim((string) $address->getCity()),
            'country' => strtoupper((string) $address->getCountry()?->getIsoalpha2()),
        ];
    }

    /**
     * @return array<string, int|string>
     */
    private static function lineOf(OrderProduct $line, string $currencyCode): array
    {
        $onPromo = (bool) $line->getWasInPromo();
        $unitPrice = (float) ($onPromo ? $line->getPromoPrice() : $line->getPrice());

        foreach ($line->getOrderProductTaxes() as $tax) {
            $unitPrice += (float) ($onPromo ? $tax->getPromoAmount() : $tax->getAmount());
        }

        $quantity = (float) $line->getQuantity();

        // The platform counts whole items: 0.5 kg is one item at the price of the line, not one kilo.
        if ($quantity <= 0.0 || floor($quantity) !== $quantity) {
            $unitPrice *= $quantity;
            $quantity = 1;
        }

        return self::filled([
            'productLabel' => mb_substr(trim((string) $line->getTitle()), 0, 255),
            'productRef' => mb_substr(trim((string) $line->getProductRef()), 0, 64),
            'productQty' => (int) $quantity,
            'productAmount' => RefundAmount::fromMajor($unitPrice, $currencyCode),
            'productType' => (string) CategoryProductTypes::ofProductRef((string) $line->getProductRef()),
        ]);
    }

    /**
     * How the order reaches the customer, from what its delivery module declares. A module that
     * can no longer be asked (removed from the shop since) is a carrier.
     */
    private static function shippingMethodOf(Order $order): string
    {
        try {
            $deliveryMode = (string) $order->getModuleRelatedByDeliveryModuleId()?->createInstance()->getDeliveryMode();
        } catch (\Throwable) {
            $deliveryMode = '';
        }

        return self::SHIPPING_METHODS[$deliveryMode] ?? Oney::SHIPPING_PACKAGE_DELIVERY_COMPANY;
    }

    private static function firstFilled(?string ...$values): string
    {
        foreach ($values as $value) {
            if ('' !== trim((string) $value)) {
                return trim((string) $value);
            }
        }

        return '';
    }

    /**
     * What the shop does not hold is left out rather than sent empty.
     *
     * @template T of array
     *
     * @param T $values
     *
     * @return T
     */
    private static function filled(array $values): array
    {
        return array_filter($values, static fn (mixed $value): bool => '' !== $value);
    }
}
