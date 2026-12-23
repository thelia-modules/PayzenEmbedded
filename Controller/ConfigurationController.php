<?php
/*************************************************************************************/
/*                                                                                   */
/*      Thelia 2 PayZen Embedded payment module                                      */
/*                                                                                   */
/*      Copyright (c) Lyra Networks                                                  */
/*                                                                                   */
/*      For the full copyright and license information, please view the LICENSE.txt  */
/*      file that was distributed with this source code.                             */
/*                                                                                   */
/*************************************************************************************/

/**
 * The configuration controller, tu update module's configuration.
 *
 * Created by Franck Allimant, CQFDev <franck@cqfdev.fr>
 * Date: 23/05/2019 17:12
 */
namespace PayzenEmbedded\Controller;

use PayzenEmbedded\Form\ConfigurationForm;
use PayzenEmbedded\Form\OneyCategoryProductTypeForm;
use PayzenEmbedded\Form\SaleUnitConfigurationForm;
use PayzenEmbedded\PayzenEmbedded;
use PayzenEmbedded\Service\CategoryProductTypes;
use PayzenEmbedded\Service\SaleUnitContractSettings;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Attribute\Route;
use Thelia\Controller\Admin\BaseAdminController;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Core\Translation\Translator;
use Thelia\Form\Exception\FormValidationException;
use Thelia\Tools\URL;

/**
 * Payzen payment module
 *
 * @author Franck Allimant <franck@cqfdev.fr>
 */
#[Route('/admin/module/payzen-embedded', name: 'payzen_embedded_')]
class ConfigurationController extends BaseAdminController
{
    #[Route('/configure', name: 'configure', methods:'POST')]
    public function configure(RequestStack $requestStack, Translator $translator)
    {
        if (null !== $response = $this->checkAuth(AdminResources::MODULE, 'PayzenEmbedded', AccessManager::UPDATE)) {
            return $response;
        }

        // Create the Form from the request
        $configurationForm = $this->createForm(ConfigurationForm::getName());

        try {
            // Check the form against constraints violations
            $form = $this->validateForm($configurationForm, "POST");

            // Get the form field values
            $data = $form->getData();

            // Save them in the module configuration data. We may store some useless data, but we don't care.
            foreach ($data as $name => $value) {
                if (is_array($value)) {
                    $value = implode(';', $value);
                }

                PayzenEmbedded::setConfigValue($name, $value);
            }

            // Log configuration modification
            $this->adminLogAppend(
                "payzen-embedded.configuration.message",
                AccessManager::UPDATE,
                sprintf("PayzenEmbedded configuration updated")
            );

            // Redirect to the success URL,
            $currentRequest = $requestStack->getCurrentRequest();
            if ($currentRequest?->attributes->get('save_mode', $currentRequest->query->get('save_mode', $currentRequest->request->get('save_mode'))) == 'stay') {
                // If we have to stay on the same page, redisplay the configuration page/
                $route = '/admin/module/PayzenEmbedded';
            } else {
                // If we have to close the page, go back to the module back-office page.
                $route = '/admin/modules';
            }

            return $this->generateRedirect(URL::getInstance()->absoluteUrl($route));
        } catch (FormValidationException $ex) {
            // Form cannot be validated. Create the error message using the BaseAdminController helper method.
            $error_msg = $this->createStandardFormValidationErrorMessage($ex);
        } catch (\Exception $ex) {
            // Any other error
             $error_msg = $ex->getMessage();
        }

        // At this point, the form has errors, and should be redisplayed.
        // Set up the Form error context, to make error information available in the template.
        $this->setupFormErrorContext(
            $translator->trans("PayzenEmbedded configuration", [], PayzenEmbedded::DOMAIN_NAME),
            $error_msg,
            $configurationForm,
            $ex
        );

        return $this->generateRedirect(URL::getInstance()->absoluteUrl('/admin/module/PayzenEmbedded'));
    }

    /**
     * The PayZen contract of one sale unit. What the unit leaves empty reads the national value.
     */
    #[Route('/configure-sale-unit', name: 'configure_sale_unit', methods: 'POST')]
    public function configureSaleUnit(Translator $translator, SaleUnitContractSettings $contracts)
    {
        if (null !== $response = $this->checkAuth(AdminResources::MODULE, 'PayzenEmbedded', AccessManager::UPDATE)) {
            return $response;
        }

        $configurationForm = $this->createForm(SaleUnitConfigurationForm::getName());
        $saleUnitId = 0;
        $ex = null;

        try {
            $data = $this->validateForm($configurationForm, "POST")->getData();
            $saleUnitId = (int) ($data['sale_unit_id'] ?? 0);

            // Unknown, or out of the units this administrator is restricted to: refused, nothing is written.
            if (!$contracts->allows($saleUnitId)) {
                throw new \InvalidArgumentException($translator->trans('This sale unit cannot be configured.', [], PayzenEmbedded::DOMAIN_NAME));
            }

            $contracts->apply($saleUnitId, $data);

            // Which settings changed is logged, never their values.
            $this->adminLogAppend(
                "payzen-embedded.configuration.message",
                AccessManager::UPDATE,
                sprintf("PayzenEmbedded contract of sale unit %d updated", $saleUnitId)
            );

            return $this->generateRedirect(URL::getInstance()->absoluteUrl('/admin/module/PayzenEmbedded', ['sale_unit_id' => $saleUnitId]));
        } catch (FormValidationException $ex) {
            $error_msg = $this->createStandardFormValidationErrorMessage($ex);
        } catch (\Exception $ex) {
            $error_msg = $ex->getMessage();
        }

        $this->setupFormErrorContext(
            $translator->trans("PayzenEmbedded configuration", [], PayzenEmbedded::DOMAIN_NAME),
            $error_msg,
            $configurationForm,
            $ex
        );

        return $this->generateRedirect(URL::getInstance()->absoluteUrl('/admin/module/PayzenEmbedded', $saleUnitId > 0 ? ['sale_unit_id' => $saleUnitId] : []));
    }

    /**
     * The type of product Oney is told for the products of each category.
     */
    #[Route('/configure-oney-categories', name: 'configure_oney_categories', methods: 'POST')]
    public function configureOneyCategories(Translator $translator)
    {
        if (null !== $response = $this->checkAuth(AdminResources::MODULE, 'PayzenEmbedded', AccessManager::UPDATE)) {
            return $response;
        }

        $configurationForm = $this->createForm(OneyCategoryProductTypeForm::getName());
        $ex = null;

        try {
            $types = [];

            foreach ($this->validateForm($configurationForm, "POST")->getData() as $name => $productType) {
                // The form carries its own fields too (the token, the URLs): only the categories are read.
                if (1 === preg_match('/^' . OneyCategoryProductTypeForm::FIELD_PREFIX . '(\d+)$/', (string) $name, $category)) {
                    $types[(int) $category[1]] = $productType;
                }
            }

            CategoryProductTypes::apply($types);

            $this->adminLogAppend(
                "payzen-embedded.configuration.message",
                AccessManager::UPDATE,
                sprintf("PayzenEmbedded Oney product types of the categories updated")
            );

            return $this->generateRedirect(URL::getInstance()->absoluteUrl('/admin/module/PayzenEmbedded') . '#payzen-embedded-oney-categories');
        } catch (FormValidationException $ex) {
            $error_msg = $this->createStandardFormValidationErrorMessage($ex);
        } catch (\Exception $ex) {
            $error_msg = $ex->getMessage();
        }

        $this->setupFormErrorContext(
            $translator->trans("PayzenEmbedded configuration", [], PayzenEmbedded::DOMAIN_NAME),
            $error_msg,
            $configurationForm,
            $ex
        );

        return $this->generateRedirect(URL::getInstance()->absoluteUrl('/admin/module/PayzenEmbedded') . '#payzen-embedded-oney-categories');
    }
}
