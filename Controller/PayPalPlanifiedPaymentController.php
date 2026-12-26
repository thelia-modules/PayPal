<?php
/*************************************************************************************/
/*                                                                                   */
/*      Thelia	                                                                     */
/*                                                                                   */
/*      Copyright (c) OpenStudio                                                     */
/*      email : info@thelia.net                                                      */
/*      web : http://www.thelia.net                                                  */
/*                                                                                   */
/*      This program is free software; you can redistribute it and/or modify         */
/*      it under the terms of the GNU General Public License as published by         */
/*      the Free Software Foundation; either version 3 of the License                */
/*                                                                                   */
/*      This program is distributed in the hope that it will be useful,              */
/*      but WITHOUT ANY WARRANTY; without even the implied warranty of               */
/*      MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the                */
/*      GNU General Public License for more details.                                 */
/*                                                                                   */
/*      You should have received a copy of the GNU General Public License            */
/*	    along with this program. If not, see <http://www.gnu.org/licenses/>.         */
/*                                                                                   */
/*************************************************************************************/

namespace PayPal\Controller;

use PayPal\Event\PayPalEvents;
use PayPal\Event\PayPalPlanifiedPaymentEvent;
use PayPal\Form\PayPalFormFields;
use PayPal\Form\PayPalPlanifiedPaymentCreateForm;
use PayPal\Form\PayPalPlanifiedPaymentUpdateForm;
use PayPal\Model\PaypalPlanifiedPayment;
use PayPal\Model\PaypalPlanifiedPaymentQuery;
use PayPal\PayPal;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Controller\Admin\AbstractCrudController;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Template\ParserContext;
use Symfony\Component\Routing\Attribute\Route;
use Thelia\Model\LangQuery;
use Thelia\Tools\TokenProvider;
use Thelia\Tools\URL;

/**
 * Class PayPalPlanifiedPaymentController
 * @package PayPal\Controller
 */
#[Route('/admin/module/paypal/configure/planified', name: 'configure_planified')]
class PayPalPlanifiedPaymentController extends AbstractCrudController
{
    /** @var string */
    protected string $currentRouter = PayPal::ROUTER;

    /**
     * PayPalPlanifiedPaymentController constructor.
     */
    public function __construct(private readonly \Twig\Environment $twig)
    {
        parent::__construct(
            'team',
            'id',
            'order',
            'paypal.back.planified.payment',
            PayPalEvents::PAYPAL_PLANIFIED_PAYMENT_CREATE,
            PayPalEvents::PAYPAL_PLANIFIED_PAYMENT_UPDATE,
            PayPalEvents::PAYPAL_PLANIFIED_PAYMENT_DELETE
        );
    }

    /**
     * The default action is displaying the list.
     *
     * @return Response
     */
    #[Route('', name: '_render', methods: ['GET'])]
    public function defaultAction(): \Symfony\Component\HttpFoundation\Response
    {
        // Check current user authorization
        if (null !== $response = $this->checkAuth($this->resourceCode, $this->getModuleCode(), AccessManager::VIEW)) {
            return $response;
        }

        return $this->renderList();
    }

    /**
    */
    #[Route('/create', name: '_create', methods: ['POST'])]
    public function createAction(EventDispatcherInterface $eventDispatcher, TranslatorInterface $translator): \Symfony\Component\HttpFoundation\RedirectResponse|\Symfony\Component\HttpFoundation\Response
    {
        return parent::createAction($eventDispatcher, $translator);
    }

    /**
     */
    #[Route('/create/delete', name: '_delete', methods: ['POST'])]
    public function deleteAction(Request $request, TokenProvider $tokenProvider, EventDispatcherInterface $eventDispatcher, ParserContext $parserContext): \Symfony\Component\HttpFoundation\Response|\Symfony\Component\HttpFoundation\RedirectResponse
    {
        return parent::deleteAction($request, $tokenProvider, $eventDispatcher, $parserContext);
    }

    /**
     */
    #[Route('/{planifiedPaymentId}', name: '_update', methods: ['GET'])]
    public function updateAction(ParserContext $parserContext): \Symfony\Component\HttpFoundation\Response
    {
        return parent::updateAction($parserContext);
    }

    /**
     */
    #[Route('/{planifiedPaymentId}', name: '_process_update', methods: ['POST'])]
    public function processUpdateAction(Request $request, EventDispatcherInterface $eventDispatcher, TranslatorInterface $translator): \Symfony\Component\HttpFoundation\Response|\Symfony\Component\HttpFoundation\RedirectResponse
    {
        return parent::processUpdateAction($request, $eventDispatcher, $translator);
    }


    /**
     * Return the creation form for this object
     * @return PayPalPlanifiedPaymentCreateForm
     */
    protected function getCreationForm(): ?\Thelia\Form\BaseForm
    {
        return $this->createForm(PayPalPlanifiedPaymentCreateForm::getName());
    }

    /**
     * Return the update form for this object
     * @return PayPalPlanifiedPaymentUpdateForm
     */
    protected function getUpdateForm(): ?\Thelia\Form\BaseForm
    {
        return $this->createForm(PayPalPlanifiedPaymentUpdateForm::getName());
    }

    /**
     * Hydrate the update form for this object, before passing it to the update template
     *
     * @param PaypalPlanifiedPayment $object
     * @return PayPalPlanifiedPaymentUpdateForm
     */
    protected function hydrateObjectForm(ParserContext $parserContext, \Propel\Runtime\ActiveRecord\ActiveRecordInterface $object): \Thelia\Form\BaseForm
    {
        /** @var \Thelia\Model\Lang $lang */
        $lang = $parserContext->getSession()->get('thelia.admin.edition.lang');
        $request = $this->getRequest();
        $editLanguageId = $request->attributes->get('edit_language_id', $request->query->get('edit_language_id', $request->request->get('edit_language_id')));

        if (
            null !== $editLanguageId &&
            null !== $editLang = LangQuery::create()->findPk($editLanguageId)
        ){
            $lang = $editLang;
        }

        $object->setLocale($lang->getLocale());

        $data = [
            PayPalFormFields::FIELD_PP_ID => $object->getId(),
            PayPalFormFields::FIELD_PP_TITLE => $object->getTitle(),
            PayPalFormFields::FIELD_PP_DESCRIPTION => $object->getDescription(),
            PayPalFormFields::FIELD_PP_FREQUENCY => $object->getFrequency(),
            PayPalFormFields::FIELD_PP_FREQUENCY_INTERVAL => $object->getFrequencyInterval(),
            PayPalFormFields::FIELD_PP_CYCLE => $object->getCycle(),
            PayPalFormFields::FIELD_PP_MIN_AMOUNT => $object->getMinAmount(),
            PayPalFormFields::FIELD_PP_MAX_AMOUNT => $object->getMaxAmount(),
            PayPalFormFields::FIELD_PP_POSITION => $object->getPosition()
        ];

        return $this->createForm(PayPalPlanifiedPaymentUpdateForm::getName(), FormType::class, $data);
    }

    /**
     * Creates the creation event with the provided form data
     *
     * @param mixed $formData
     * @return PayPalPlanifiedPaymentEvent
     */
    protected function getCreationEvent(array $formData): \Thelia\Core\Event\ActionEvent|\Propel\Runtime\Event\ActiveRecordEvent|null
    {
        $planifiedPayment = new PaypalPlanifiedPayment();

        $planifiedPayment = $this->fillObjectWithDataForm($planifiedPayment, $formData);

        $planifiedPaymentEvent = new PayPalPlanifiedPaymentEvent($planifiedPayment);

        return $planifiedPaymentEvent;
    }

    /**
     * Creates the update event with the provided form data
     *
     * @param mixed $formData
     * @return PayPalPlanifiedPaymentEvent
     */
    protected function getUpdateEvent(array $formData): \Thelia\Core\Event\ActionEvent|\Propel\Runtime\Event\ActiveRecordEvent|null
    {
        if (null === $planifiedPayment = PaypalPlanifiedPaymentQuery::create()->findOneById($formData[PayPalFormFields::FIELD_PP_ID])) {
            throw new \InvalidArgumentException(
                $this->getTranslator()->trans(
                    'Invalid planified payment id : %id',
                    ['%id' => $formData[PayPalFormFields::FIELD_PP_ID]],
                    PayPal::DOMAIN_NAME
                )
            );
        }

        $planifiedPayment = $this->fillObjectWithDataForm($planifiedPayment, $formData);

        $planifiedPaymentEvent = new PayPalPlanifiedPaymentEvent($planifiedPayment);

        return $planifiedPaymentEvent;
    }

    /**
     * @param PaypalPlanifiedPayment $planifiedPayment
     * @param $formData
     * @return PaypalPlanifiedPayment
     */
    protected function fillObjectWithDataForm(PaypalPlanifiedPayment $planifiedPayment, $formData)
    {
        $planifiedPayment
            ->setFrequency($formData[PayPalFormFields::FIELD_PP_FREQUENCY])
            ->setFrequencyInterval($formData[PayPalFormFields::FIELD_PP_FREQUENCY_INTERVAL])
            ->setCycle($formData[PayPalFormFields::FIELD_PP_CYCLE])
            ->setMinAmount($formData[PayPalFormFields::FIELD_PP_MIN_AMOUNT])
            ->setMaxAmount($formData[PayPalFormFields::FIELD_PP_MAX_AMOUNT])
            ->setLocale($formData[PayPalFormFields::FIELD_PP_LOCALE])
            ->setTitle($formData[PayPalFormFields::FIELD_PP_TITLE])
            ->setDescription($formData[PayPalFormFields::FIELD_PP_DESCRIPTION])
        ;

        return $planifiedPayment;
    }

    /**
     * Creates the delete event with the provided form data
     * @return PayPalPlanifiedPaymentEvent
     */
    protected function getDeleteEvent(): \Propel\Runtime\Event\ActiveRecordEvent|\Thelia\Core\Event\ActionEvent|null
    {
        return new PayPalPlanifiedPaymentEvent(
            $this->getExistingObject()
        );
    }

    /**
     * Return true if the event contains the object, e.g. the action has updated the object in the event.
     *
     * @param PayPalPlanifiedPaymentEvent $event
     * @return bool
     */
    protected function eventContainsObject(\Symfony\Contracts\EventDispatcher\Event $event): bool
    {
        return $event->getPayPalPlanifiedPayment() ? true : false;
    }

    /**
     * Get the created object from an event.
     * @param PayPalPlanifiedPaymentEvent $event
     * @return PaypalPlanifiedPayment
     */
    protected function getObjectFromEvent(\Symfony\Contracts\EventDispatcher\Event $event): mixed
    {
        return $event->getPayPalPlanifiedPayment();
    }

    /**
     * Load an existing object from the database
     * @return PaypalPlanifiedPayment
     */
    protected function getExistingObject(): ?\Propel\Runtime\ActiveRecord\ActiveRecordInterface
    {
        $request = $this->getRequest();
        $planifiedPaymentId = (int)$request->attributes->get('planifiedPaymentId', $request->query->get('planifiedPaymentId', $request->request->get('planifiedPaymentId')));
        if (null === $planifiedPayment = PaypalPlanifiedPaymentQuery::create()->findOneById($planifiedPaymentId)) {
            throw new \InvalidArgumentException(
                $this->getTranslator()->trans('Invalid planified payment id : %id',
                    ['%id' => $planifiedPaymentId], PayPal::DOMAIN_NAME)
            );
        }

        return $planifiedPayment;
    }

    /**
     * Returns the object label form the object event (name, title, etc.)
     *
     * @param PaypalPlanifiedPayment $object
     * @return string
     */
    protected function getObjectLabel(\Propel\Runtime\ActiveRecord\ActiveRecordInterface $object): ?string
    {
        return $object->getTitle();
    }

    /**
     * Returns the object ID from the object
     *
     * @param PaypalPlanifiedPayment $object
     * @return int
     */
    protected function getObjectId(\Propel\Runtime\ActiveRecord\ActiveRecordInterface $object): int
    {
        return $object->getId();
    }

    /**
     * Render the main list template
     *
     * @param mixed $currentOrder , if any, null otherwise.
     * @return Response
     */
    protected function renderListTemplate(string $currentOrder): \Symfony\Component\HttpFoundation\Response
    {
        $this->getListOrderFromSession('planified_payment', 'order', 'manual');

        $locale = $this->getSession()->getLang()->getLocale();

        $query = PaypalPlanifiedPaymentQuery::create();
        if ($currentOrder === 'order-reverse') {
            $query->orderById(\Propel\Runtime\ActiveQuery\Criteria::DESC);
        } else {
            $query->orderById();
        }

        $planifiedPayments = [];
        foreach ($query->find() as $planifiedPayment) {
            $planifiedPayment->setLocale($locale);
            $planifiedPayments[] = [
                'id' => $planifiedPayment->getId(),
                'title' => $planifiedPayment->getTitle(),
                'description' => $planifiedPayment->getDescription(),
                'frequency_interval' => $planifiedPayment->getFrequencyInterval(),
                'frequency' => $planifiedPayment->getFrequency(),
                'cycle' => $planifiedPayment->getCycle(),
                'min_amount' => $planifiedPayment->getMinAmount(),
                'max_amount' => $planifiedPayment->getMaxAmount(),
            ];
        }

        $createForm = $this->createForm(PayPalPlanifiedPaymentCreateForm::getName());

        return new Response(
            $this->getTwig()->render('@PayPalModule/backOffice/default-twig/PayPal/planified-payment.html.twig', [
                'order' => $currentOrder,
                'selected_menu' => 'planified',
                'planified_payments' => $planifiedPayments,
                'create_form' => $createForm->getForm()->createView(),
            ])
        );
    }

    /**
     * Render the edition template
     * @return Response
     */
    protected function renderEditionTemplate(): \Symfony\Component\HttpFoundation\Response
    {
        $args = $this->getEditionArguments();

        $object = $this->getExistingObject();
        $locale = $this->getSession()->getLang()->getLocale();
        $object->setLocale($locale);

        $updateForm = $this->hydrateObjectForm($this->getParserContext(), $object);

        $args['planifiedPayment'] = [
            'id' => $object->getId(),
            'title' => $object->getTitle(),
            'create_date' => $object->getCreatedAt(),
            'update_date' => $object->getUpdatedAt(),
        ];
        $args['update_form'] = $updateForm->getForm()->createView();

        return new Response(
            $this->getTwig()->render('@PayPalModule/backOffice/default-twig/PayPal/planified-payment-edit.html.twig', $args)
        );
    }

    private function getTwig(): \Twig\Environment
    {
        return $this->twig;
    }

    /**
     * Must return a RedirectResponse instance
     * @return Response
     */
    protected function redirectToEditionTemplate(): \Symfony\Component\HttpFoundation\Response|\Symfony\Component\HttpFoundation\RedirectResponse
    {
        $result = $this->getEditionArguments();
        return $this->generateRedirect(URL::getInstance()->absoluteUrl('/admin/module/paypal/configure/planified/'.$result['planifiedPaymentId']));

    }

    /**
     * Must return a RedirectResponse instance
     * @return Response
     */
    protected function redirectToListTemplate(): \Symfony\Component\HttpFoundation\Response|\Symfony\Component\HttpFoundation\RedirectResponse
    {
        return $this->generateRedirect(URL::getInstance()->absoluteUrl('/admin/module/paypal/configure/planified'));
    }

    /**
     * @return array
     */
    private function getEditionArguments()
    {
        $request = $this->getRequest();

        return [
            'planifiedPaymentId' => (int)$request->attributes->get('planifiedPaymentId', $request->query->get('planifiedPaymentId', $request->request->get('planifiedPaymentId')))
        ];
    }
}
