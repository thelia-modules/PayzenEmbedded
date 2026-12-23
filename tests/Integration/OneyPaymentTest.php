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
namespace PayzenEmbedded\Tests\Integration;

use PayzenEmbedded\PayzenEmbedded;
use PayzenEmbedded\Service\CategoryProductTypes;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\Category;
use Thelia\Model\CustomerPaymentMethod;
use Thelia\Model\Order;

/**
 * What the module tells PayZen about the customer and the cart. Oney finances an order from the
 * addresses, the delivery and the lines of the cart, and the platform leaves it out of the form of a
 * payment created without them: a shop that offers Oney sends them, every other shop sends what it
 * always sent. The platform is replaced by a client that keeps the request it was sent.
 */
final class OneyPaymentTest extends PayzenIntegrationTestCase
{
    public function testAShopWithoutOneySendsTheEmailAndTheReferenceOfTheCustomerAndNothingElse(): void
    {
        $this->setModuleConfig('form_type', PayzenEmbedded::FORM_TYPE_SMART_FORM);
        $customer = $this->customer();

        $sent = $this->requestFor($this->orderWorth('100.000000', $customer));

        self::assertSame(['email' => $customer->getEmail(), 'reference' => $customer->getRef()], $sent['customer']);
    }

    public function testAShopThatOffersOneySendsWhoIsInvoicedWhoIsDeliveredAndTheCart(): void
    {
        $this->offerOney();
        $customer = $this->customer();
        $order = $this->payzenOrder($customer);
        $this->factory->orderProduct($order, ['quantity' => 2, 'price' => '49.990000', 'promoPrice' => '49.990000', 'title' => 'Kettle', 'productRef' => 'KETTLE-1']);

        $order->getOrderAddressRelatedByInvoiceOrderAddressId()
            ->setFirstname('Ada')->setLastname('Martin')->setAddress1('12 rue des Lilas')->setZipcode('63000')->setCity('Clermont-Ferrand')
            ->setPhone('0473000000')->setCellphone('0600000000')
            ->save($this->getPropelConnection());
        $order->getOrderAddressRelatedByDeliveryOrderAddressId()
            ->setFirstname('Lou')->setLastname('Martin')->setAddress1('Résidence du Parc')->setAddress2('Bâtiment B')->setZipcode('69001')->setCity('Lyon')
            ->setPhone('')->setCellphone('')
            ->save($this->getPropelConnection());

        $sent = $this->requestFor($order)['customer'];

        self::assertSame($customer->getEmail(), $sent['email'], 'What every payment carries is still there.');
        self::assertSame($customer->getRef(), $sent['reference']);

        self::assertSame([
            'language' => strtoupper((string) $order->getLang()->getCode()),
            'category' => 'PRIVATE',
            'phoneNumber' => '0473000000',
            'cellPhoneNumber' => '0600000000',
            'firstName' => 'Ada',
            'lastName' => 'Martin',
            'streetNumber' => '12',
            'address' => 'rue des Lilas',
            'zipCode' => '63000',
            'city' => 'Clermont-Ferrand',
            'country' => strtoupper((string) $order->getOrderAddressRelatedByInvoiceOrderAddressId()->getCountry()->getIsoalpha2()),
        ], $sent['billingDetails']);

        self::assertSame([
            'shippingMethod' => 'PACKAGE_DELIVERY_COMPANY',
            'shippingSpeed' => 'STANDARD',
            'phoneNumber' => '0473000000',
            'firstName' => 'Lou',
            'lastName' => 'Martin',
            'address' => 'Résidence du Parc',
            'address2' => 'Bâtiment B',
            'zipCode' => '69001',
            'city' => 'Lyon',
            'country' => strtoupper((string) $order->getOrderAddressRelatedByDeliveryOrderAddressId()->getCountry()->getIsoalpha2()),
        ], $sent['shippingDetails'], 'An address with no number sends none, and the recipient is called on the number of the invoice.');

        self::assertSame([[
            'productLabel' => 'Kettle',
            'productRef' => 'KETTLE-1',
            'productQty' => 2,
            'productAmount' => 4999,
            'productType' => 'HOME_APPLIANCE',
        ]], $sent['shoppingCart']['cartItemInfo'], 'A product the shop does not hold takes the default type.');
    }

    public function testALineSoldByWeightIsOneItemAtThePriceOfTheLine(): void
    {
        $this->offerOney();
        $order = $this->payzenOrder($this->customer());
        foreach (['0.5', '2.4', '3'] as $quantity) {
            $line = $this->factory->orderProduct($order, ['price' => '20.000000', 'promoPrice' => '20.000000']);
            $line->setQuantity((float) $quantity)->save($this->getPropelConnection());
        }

        $lines = $this->requestFor($order)['customer']['shoppingCart']['cartItemInfo'];

        self::assertSame([[1, 1000], [1, 4800], [3, 2000]], array_map(static fn (array $line): array => [$line['productQty'], $line['productAmount']], $lines));
    }

    public function testThePostageIsSentNextToTheLines(): void
    {
        $this->offerOney();
        $order = $this->orderWorth('100.000000', $this->customer());
        $order->setPostage('5.900000')->save($this->getPropelConnection());

        self::assertSame(590, $this->requestFor($order)['customer']['shoppingCart']['shippingAmount']);
    }

    public function testACompanyIsInvoicedUnderItsLegalName(): void
    {
        $this->offerOney();
        $order = $this->orderWorth('100.000000', $this->customer());
        $order->getOrderAddressRelatedByInvoiceOrderAddressId()->setCompany('Lilas SARL')->save($this->getPropelConnection());

        $billing = $this->requestFor($order)['customer']['billingDetails'];

        self::assertSame('COMPANY', $billing['category']);
        self::assertSame('Lilas SARL', $billing['legalName']);
    }

    public function testAProductTakesTheTypeOfItsCategoryThenOfTheCategoryAboveThenTheDefaultOne(): void
    {
        $this->offerOney();
        $clothes = $this->factory->category();
        $shoes = $this->factory->category(['parent' => $clothes->getId()]);
        $running = $this->factory->category(['parent' => $shoes->getId()]);
        $other = $this->factory->category();

        CategoryProductTypes::apply([$clothes->getId() => 'CLOTHING_AND_ACCESSORIES', $running->getId() => 'SPORTS']);

        $order = $this->payzenOrder($this->customer());
        foreach (['RUN' => $running, 'SHOE' => $shoes, 'OTHER' => $other] as $ref => $category) {
            $this->factory->orderProduct($order, ['productRef' => $this->productIn($category, $ref)]);
        }

        $types = array_column($this->requestFor($order)['customer']['shoppingCart']['cartItemInfo'], 'productType');

        self::assertSame(['SPORTS', 'CLOTHING_AND_ACCESSORIES', 'HOME_APPLIANCE'], $types);
    }

    public function testACategoryGivenNoTypeLosesTheOneItHad(): void
    {
        $category = $this->factory->category();
        CategoryProductTypes::apply([$category->getId() => 'SPORTS']);
        self::assertSame('SPORTS', CategoryProductTypes::ofCategory($category->getId()));

        CategoryProductTypes::apply([$category->getId() => null]);

        self::assertSame([], CategoryProductTypes::all());
        self::assertNull(CategoryProductTypes::ofCategory($category->getId()), 'No type of its own, none above, no default type.');
    }

    public function testATypeThePlatformDoesNotKnowIsNeverWritten(): void
    {
        $category = $this->factory->category();

        CategoryProductTypes::apply([$category->getId() => 'NOT_A_TYPE']);

        self::assertSame([], CategoryProductTypes::all());
    }

    public function testTheCardFormNeverShowsOneyAndIsSentNothingMore(): void
    {
        $this->offerOney();
        $this->setModuleConfig('form_type', PayzenEmbedded::FORM_TYPE_CARD);

        $sent = $this->requestFor($this->orderWorth('100.000000', $this->customer()));

        self::assertSame(['email', 'reference'], array_keys($sent['customer']));
    }

    public function testAShopThatSwitchedEveryOneyMethodOffIsSentNothingMore(): void
    {
        $this->offerOney();
        $this->setModuleConfig('excluded_payment_methods', 'ONEY_3X_4X;ONEY_10X_12X;ONEY_PAYLATER');

        $sent = $this->requestFor($this->orderWorth('100.000000', $this->customer()));

        self::assertSame(['email', 'reference'], array_keys($sent['customer']));
    }

    public function testAShopThatKeepsOneOneyMethodStillSendsTheDetails(): void
    {
        $this->offerOney();
        $this->setModuleConfig('excluded_payment_methods', 'ONEY_10X_12X;ONEY_PAYLATER');

        $sent = $this->requestFor($this->orderWorth('100.000000', $this->customer()));

        self::assertArrayHasKey('shoppingCart', $sent['customer']);
        self::assertSame(['ONEY_10X_12X', 'ONEY_PAYLATER'], $sent['excludedPaymentMethods']);
    }

    public function testAFormThatOpensOnAStoredCardIsSentNothingMore(): void
    {
        $this->offerOney();
        $customer = $this->customer();
        $method = (new CustomerPaymentMethod())
            ->setCustomerId($customer->getId())
            ->setPaymentModuleId($this->module->getId())
            ->setToken('stored-token-0123456789abcdef')
            ->setLabel('Visa •••• 4242')
            ->setIsDefault(true);
        $method->save($this->getPropelConnection());

        $sent = $this->requestFor($this->orderWorth('100.000000', $customer), $method);

        self::assertSame(['email', 'reference'], array_keys($sent['customer']));
    }

    private function offerOney(): void
    {
        $this->setModuleConfig('form_type', PayzenEmbedded::FORM_TYPE_SMART_FORM);
        $this->setModuleConfig('oney_enabled', '1');
        $this->setModuleConfig('oney_default_product_type', 'HOME_APPLIANCE');
    }

    /**
     * @return string the reference of a product of the shop whose default category is the one given
     */
    private function productIn(Category $category, string $ref): string
    {
        return (string) $this->factory->product($category, $this->factory->taxRule(), $this->factory->currency(), ['ref' => $ref . '-' . bin2hex(random_bytes(3))])->getRef();
    }

    /**
     * @return array<string, mixed> what Charge/CreatePayment was sent for the order
     */
    private function requestFor(Order $order, ?CustomerPaymentMethod $method = null): array
    {
        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = static::getContainer()->get('event_dispatcher');

        $client = new RecordingLyraClient($dispatcher);
        $client->payOrder($order, $method);

        self::assertSame('V4/Charge/CreatePayment', $client->sent[0] ?? null);

        return $client->sent[1];
    }
}
