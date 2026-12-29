<?php

namespace PayPal\Controller;

use PayPal\Model\PaypalPlanifiedPaymentQuery;
use PayPal\PayPal;
use PayPal\Service\OrderOwnerGuard;
use PayPal\Service\Base\PayPalBaseService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Thelia\Controller\Front\BaseFrontController;
use Thelia\Model\CartQuery;
use Thelia\Model\OrderQuery;

#[Route("/order/paypal", name: "paypal_front_")]
class PayPalFrontController extends BaseFrontController
{
    /**
     * Session key historically populated by `OpenApi\Controller\Front\CheckoutController`
     * to remember the customer's payment module option selection. Kept as a
     * literal so PayPal stays backwards compatible with sessions seeded by the
     * legacy module while we migrate the checkout flow to API Platform 4.3.
     */
    private const PAYMENT_MODULE_OPTION_CHOICES_SESSION_KEY = 'payment_module_option_choices';

    #[Route("/pay", name: "pay")]
    public function showPayPalPaymentPage(Request $request, OrderOwnerGuard $orderOwnerGuard)
    {
        $templateData = [];
        $templateData['paypal_mode'] = PayPalBaseService::getMode();
        $templateData['paypal_merchant_id'] = PayPalBaseService::getMerchantId();
        $templateData['paypal_client_id'] = PayPalBaseService::getLogin();
        $paymentOptions = $request->getSession()->get(self::PAYMENT_MODULE_OPTION_CHOICES_SESSION_KEY);
        $lang = $request->getSession()->getLang();

        // The JavaScript SDK has to be loaded with the intent of the order the checkout creates.
        $templateData['intent'] = strtolower(PayPal::orderIntent());
        $templateData['planified_payment_id'] = null;

        $templateData['infos'] = PayPal::getInfo($lang->getLocale());

        $paymentType = $this->chosenPaymentType($paymentOptions);
        $plan = null;

        if (null !== $paymentType && str_starts_with($paymentType, 'PaypalPlanifiedPayment_')) {
            $planifiedPaymentId = (int) substr($paymentType, \strlen('PaypalPlanifiedPayment_'));
            $plan = PaypalPlanifiedPaymentQuery::create()->findPk($planifiedPaymentId);
        }

        if (null !== $plan) {
            $plan->setLocale($lang->getLocale());

            $templateData['intent'] = "subscription";
            $templateData['planified_payment_id'] = $planifiedPaymentId;
            $templateData['plan_title'] = $plan->getTitle();
            $templateData['plan_description'] = $plan->getDescription();
            $templateData['plan_frequency'] = $plan->getFrequency();
            $templateData['plan_frequency_interval'] = $plan->getFrequencyInterval();
            $templateData['plan_cycle'] = $plan->getCycle();
        }

        // The order id lands in the page's script: an integer only, and an order of the signed-in customer only.
        $order = OrderQuery::create()->findPk($request->query->getInt('order_id'));

        if (!$orderOwnerGuard->isOwnedBy($order, $this->getSession()->getCustomerUser())) {
            return $this->pageNotFound();
        }

        $templateData['order_id'] = $order->getId();
        // PayPal refuses an order in another currency than the one its JavaScript SDK was loaded with.
        $templateData['currency'] = $order->getCurrency()->getCode();
        $this->getSession()->setSessionCart(CartQuery::create()->findOneById($order->getCartId()));

        return $this->render("paypal-payment", $templateData);
    }

    /**
     * The option of the `paypal_type` group the buyer picked. A front stores the choices
     * as the core's PaymentModuleOptionChoice entries, `[{group, values}]`; an older one
     * stored a single `{code}`. Null when nothing was picked: the plain PayPal payment.
     */
    private function chosenPaymentType(mixed $paymentOptions): ?string
    {
        if (!\is_array($paymentOptions)) {
            return null;
        }

        if (\is_string($paymentOptions['code'] ?? null)) {
            return $paymentOptions['code'];
        }

        foreach ($paymentOptions as $choice) {
            if (\is_array($choice) && 'paypal_type' === ($choice['group'] ?? null) && \is_string($choice['values'][0] ?? null)) {
                return $choice['values'][0];
            }
        }

        return null;
    }
}
