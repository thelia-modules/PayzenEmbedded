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
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\ModuleConfigQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The Oney part of the module configuration page, as an administrator gets it: the box that says
 * the shop offers Oney, and, once it is checked, the type of product of each category.
 *
 * Runs in thelia/thelia, whose tests hold what signs an administrator in; skipped in a shop.
 */
final class OneyConfigurationScreenTest extends WebIntegrationTestCase
{
    private const PAGE = '/admin/module/PayzenEmbedded';

    private ?AdminSessionInjector $injector = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (!class_exists(AdminSessionInjector::class)) {
            self::markTestSkipped('No administrator session outside the tests of thelia/thelia.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);

        // Not createFixtureFactory(): it pushes a request the security context would read its session from.
        $admin = (new FixtureFactory($this->getPropelConnection()))->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);

        ModuleConfigQuery::resetConfigCache();
    }

    protected function tearDown(): void
    {
        $this->injector?->clear();
        ModuleConfigQuery::resetConfigCache();

        parent::tearDown();
    }

    public function testAShopWithoutOneyIsOfferedTheBoxAndNoCategoryTable(): void
    {
        $this->assertPageRenders(self::PAGE);

        $crawler = $this->client->getCrawler();

        self::assertCount(1, $crawler->filter('input[type="checkbox"][name$="[oney_enabled]"]'));
        self::assertCount(17, $crawler->filter('select[name$="[oney_default_product_type]"] option'), 'The sixteen types of the platform, and the empty choice.');
        self::assertCount(0, $crawler->filter('#payzen-embedded-oney-categories'));
    }

    public function testAShopThatOffersOneyGivesEachCategoryItsType(): void
    {
        $factory = new FixtureFactory($this->getPropelConnection());
        $typed = $factory->category();
        $untyped = $factory->category(['parent' => $typed->getId()]);
        CategoryProductTypes::apply([$typed->getId() => 'SPORTS']);
        $this->setModuleConfig('oney_enabled', '1');

        $this->assertPageRenders(self::PAGE);

        $section = $this->client->getCrawler()->filter('#payzen-embedded-oney-categories');
        self::assertCount(1, $section);
        self::assertSame('SPORTS', $section->filter('select[name$="[category_' . $typed->getId() . ']"] option[selected]')->attr('value'));
        self::assertCount(0, $section->filter('select[name$="[category_' . $untyped->getId() . ']"] option[selected]'), 'A category with no type of its own shows the empty choice.');

        $form = $section->filter('form')->form();
        $name = $section->filter('select[name$="[category_' . $untyped->getId() . ']"]')->attr('name');
        $form[$name]->select('TELEPHONY');
        $form[$section->filter('select[name$="[category_' . $typed->getId() . ']"]')->attr('name')]->select('');
        $this->client->submit($form);

        self::assertTrue($this->client->getResponse()->isRedirect(), (string) $this->client->getResponse()->getContent());
        self::assertSame([$untyped->getId() => 'TELEPHONY'], array_intersect_key(CategoryProductTypes::all(), [$typed->getId() => true, $untyped->getId() => true]));
    }

    public function testOneyIsNotSwitchedOnWithoutTheTypeOfTheProductsSold(): void
    {
        $this->assertPageRenders(self::PAGE);

        $form = $this->client->getCrawler()->filter('form.payzen-embedded-config-form')->form();
        $enabled = $this->client->getCrawler()->filter('input[name$="[oney_enabled]"]')->attr('name');
        $type = $this->client->getCrawler()->filter('select[name$="[oney_default_product_type]"]')->attr('name');
        $form[$enabled]->tick();
        $this->client->submit($form);

        ModuleConfigQuery::resetConfigCache();
        self::assertFalse((bool) PayzenEmbedded::getConfigValue('oney_enabled', false), 'Refused: nothing of the form is written.');

        $form[$type]->select('HOME_APPLIANCE');
        $this->client->submit($form);

        ModuleConfigQuery::resetConfigCache();
        self::assertTrue((bool) PayzenEmbedded::getConfigValue('oney_enabled', false));
        self::assertSame('HOME_APPLIANCE', PayzenEmbedded::getConfigValue('oney_default_product_type'));
    }

    private function setModuleConfig(string $name, string $value): void
    {
        PayzenEmbedded::setConfigValue($name, $value);
        ModuleConfigQuery::resetConfigCache();
    }
}
