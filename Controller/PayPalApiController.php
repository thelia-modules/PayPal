<?php

namespace PayPal\Controller;

use PayPal\Event\PayPalEvents;
use PayPal\Event\PayPalOrderEvent;
use PayPal\Model\PaypalOrderQuery;
use PayPal\Model\PaypalPlanifiedPaymentQuery;
use PayPal\PayPal;
use PayPal\Service\ChargedAmount;
use PayPal\Service\OrderOwnerGuard;
use PayPal\Service\PayPalApiService;
use PayPal\Service\PayPalDeferredCapture;
use PayPal\Service\PlannedPaymentAgreement;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Controller\Front\BaseFrontController;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Core\Translation\Translator;
use Thelia\Domain\Payment\Exception\PaymentRefusedException;
use Thelia\Log\Tlog;
use Thelia\Model\Base\OrderStatusQuery;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatus;

#[Route("/paypal/api", name: "paypal_api_")]
class PayPalApiController extends BaseFrontController
{
    /** Tells the payment page to say that the order is paid, and to link to its confirmation. */
    private const ERROR_ALREADY_PAID = 'already_paid';

    #[Route("/pay", name: "pay", methods: "POST")]
    public function createPaypalOrder(Request $request, PayPalApiService $payPalApiService, EventDispatcherInterface $eventDispatcher, OrderOwnerGuard $orderOwnerGuard, ChargedAmount $chargedAmount, PayPalDeferredCapture $deferredCapture, ?PlannedPaymentAgreement $plannedPaymentAgreement = null)
    {
        $data = json_decode($request->getContent(), true);

        if (!\is_array($data)) {
            return $this->errorResponse('Invalid request body', 400);
        }

        // An order already paid, or authorized, waits for no payment, whatever the way it is paid;
        // a cancelled one is paid no more: the money would be taken on an order the shop dropped.
        $order = $this->findOrder($data);

        if (null !== $order && $orderOwnerGuard->isOwnedBy($order, $this->getSession()->getCustomerUser())) {
            if ($order->isPaymentSecured()) {
                return $this->errorResponse('This order is already paid.', 409, self::ERROR_ALREADY_PAID);
            }

            if ($order->isCancelled(false)) {
                return $this->errorResponse('This order is cancelled and can no longer be paid.', 409);
            }
        }

        if (array_key_exists('planified_payment_id', $data) && !empty($data['planified_payment_id'])) {
            return $this->createPlan($request, $payPalApiService, $data, $orderOwnerGuard, $chargedAmount, $plannedPaymentAgreement);
        }

        return $this->createOrder($request, $payPalApiService, $eventDispatcher, $data, $orderOwnerGuard, $chargedAmount, $deferredCapture);
    }


    public function createOrder(Request $request, PayPalApiService $payPalApiService, EventDispatcherInterface $eventDispatcher, $data, OrderOwnerGuard $orderOwnerGuard, ChargedAmount $chargedAmount, PayPalDeferredCapture $deferredCapture)
    {
        try {
            $order = $this->findOrder($data);

            if (!$orderOwnerGuard->isOwnedBy($order, $this->getSession()->getCustomerUser())) {
                return new JsonResponse(json_encode(['error' => 'Order not found']), 404);
            }

            // An order already paid, or authorized, waits for no payment.
            if ($order->isPaymentSecured()) {
                return $this->errorResponse('This order is already paid.', 409, self::ERROR_ALREADY_PAID);
            }

            $currency = CurrencyQuery::create()->findPk($order->getCurrencyId());

            $amount = $chargedAmount->forPayPal($order);

            // PayPal refuses an amount of nothing: an order whose parts cover everything is paid by the core and never
            // reaches this route, so a request that does is not one to send on.
            if ($amount <= 0) {
                return $this->errorResponse('Nothing left to pay on this order', 409);
            }

            $body = $this->orderRequestBody($order->getRef(), $currency?->getCode(), $amount);
            $intent = $body['intent'];

            $body['payment_source'] = [
                'paypal' => [
                    'experience_context' => [
                        'landing_page' => 'NO_PREFERENCE',
                        'user_action' => 'PAY_NOW',
                        'payment_method_preference' => 'IMMEDIATE_PAYMENT_REQUIRED',
                        'return_url' => $data['return_url'],
                        'cancel_url' => $data['cancel_url'],
                    ]
                ]
            ];

            if (!empty($data['use_card']) && true === (bool)$data['use_card']) {
                $body['payment_source'] = [
                    'card' => [
                        'card_name' => $data['name'],
                        'card_number' => $data['number'],
                        'card_security_code' => $data['security_code'],
                        'card_expiry' => $data['expiry']
                    ]
                ];
            }

            $response = $payPalApiService->sendPostResquest($body, PayPal::getBaseUrl() . PayPal::PAYPAL_API_CREATE_ORDER_URL);
            $responseContent = $response->getContent();
            $responseInfo = json_decode($responseContent, true, 512, \JSON_THROW_ON_ERROR);

            // Without the id of the order PayPal created, the buyer could never come back to it.
            if (!\is_array($responseInfo) || '' === (string) ($responseInfo['id'] ?? '')) {
                Tlog::getInstance()->error(sprintf('PayPal answered the creation of the payment of order %s without its id.', $order->getRef()));

                return $this->errorResponse('The payment could not be created: please try again.', 502);
            }

            $paypalOrder = PaypalOrderQuery::create()
                ->filterById($order->getId())
                ->findOneOrCreate();

            $paypalOrder->setPaymentId($responseInfo['id']);
            // The buyer comes back to this order: it is then authorized or captured as created.
            $deferredCapture->rememberIntent($this->getSession(), (string) $responseInfo['id'], $intent);

            $paypalOrder
                ->setPlanifiedTitle("")
                ->setPlanifiedFrequency("")
                ->setPlanifiedFrequencyInterval(0)
                ->setPlanifiedCycle(0)
                ->setPlanifiedMinAmount(0)
                ->setPlanifiedMaxAmount(0);

            $payPalOrderEvent = new PayPalOrderEvent($paypalOrder);
            $eventDispatcher->dispatch($payPalOrderEvent, PayPalEvents::PAYPAL_ORDER_CREATE);

            // The cart stays the session cart: nothing is paid yet, and a buyer who closes the PayPal window comes
            // back to it. The core replaces it with an empty one once an order that names it is paid
            // (Session::getSessionCart()).

            return new JsonResponse($responseContent);
        } catch (\Exception $exception) {
            Tlog::getInstance()->error($exception->getMessage());
            return $this->errorResponse($exception->getMessage(), $this->errorStatus($exception));
        }

    }

    /**
     * The order sent to PayPal: the balance of the order as its only amount, with no breakdown (items, shipping, tax,
     * discount) that could disagree with it.
     */
    public function orderRequestBody(?string $reference, ?string $currencyCode, float $amount): array
    {
        return [
            'intent' => PayPal::orderIntent(),
            'purchase_units' => [
                [
                    'reference_id' => $reference,
                    'amount' => [
                        'currency_code' => $currencyCode,
                        'value' => $amount,
                    ],
                ],
            ],
        ];
    }

    #[Route("/capture", name: "capture", methods: "POST")]
    public function captureOrder(Request $request, PayPalApiService $payPalApiService, EventDispatcherInterface $dispatcher, OrderOwnerGuard $orderOwnerGuard, PayPalDeferredCapture $deferredCapture)
    {
        try {
            $data = json_decode($request->getContent(), true);

            $order = \is_array($data) ? $this->findOrder($data) : null;

            if (!$orderOwnerGuard->isOwnedBy($order, $this->getSession()->getCustomerUser())
                || null === $paypalOrder = PaypalOrderQuery::create()->findPk($order->getId())) {
                return $this->errorResponse('Order not found', 404);
            }

            // The buyer approves at PayPal after the order was created there: the shop may have paid
            // or cancelled it meanwhile, and the money is then taken from them no more.
            if ($order->isPaymentSecured()) {
                return $this->errorResponse('This order is already paid.', 409, self::ERROR_ALREADY_PAID);
            }

            if ($order->isCancelled(false)) {
                return $this->errorResponse('This order is cancelled and can no longer be paid.', 409);
            }

            // Authorizing first, the approved order is authorized, not captured: the authorization is
            // written to Thelia's payment journal, which holds the order for its capture. Decided on
            // the intent the PayPal order was created with, which the capture mode may have left since.
            if ('AUTHORIZE' === $deferredCapture->intentOf($this->getSession(), (string) $paypalOrder->getPaymentId())) {
                try {
                    $answer = $deferredCapture->authorize($paypalOrder->getOrder(), (string) $paypalOrder->getPaymentId());
                } catch (PaymentRefusedException $refused) {
                    Tlog::getInstance()->error(sprintf('PayPal refused the authorization of order %s: %s', $paypalOrder->getOrder()->getRef(), $refused->getMessage()));

                    return $this->errorResponse('PayPal refused the payment.', 422);
                } catch (\Throwable $failure) {
                    // The cause is in the log, written by the service: the buyer is not shown the
                    // words of the journal or of the database.
                    Tlog::getInstance()->error(sprintf('The authorization of order %s failed: %s', $paypalOrder->getOrder()->getRef(), $failure->getMessage()));

                    return $this->errorResponse('The payment could not be authorized: please try again.', 502);
                }

                $deferredCapture->forgetIntent($this->getSession(), (string) $paypalOrder->getPaymentId());

                return new JsonResponse(json_encode($answer, \JSON_THROW_ON_ERROR));
            }

            $response = $payPalApiService->sendPostResquest(
                null,
                PayPal::getBaseUrl() . PayPal::PAYPAL_API_CREATE_ORDER_URL . '/' . $paypalOrder->getPaymentId() . '/capture'
            );

            $responseContent = $response->getContent();
            $status = json_decode($responseContent, true)['status'];

            // PayPal completes its order even when no money was taken.
            if ("COMPLETED" === $status && $this->hasOnlyFailedCaptures(json_decode($responseContent, true))) {
                Tlog::getInstance()->error(sprintf('PayPal declined the capture of order %s (PayPal order %s): the order is not paid.', $order->getRef(), $paypalOrder->getPaymentId()));

                return $this->errorResponse('PayPal declined the payment.', 422);
            }

            if ("COMPLETED" === $status) {
                // Kept otherwise: a retry of this order is captured as it was created.
                $deferredCapture->forgetIntent($this->getSession(), (string) $paypalOrder->getPaymentId());
                $event = new OrderEvent($paypalOrder->getOrder());
                $event->setStatus(OrderStatusQuery::create()->filterByCode(OrderStatus::CODE_PAID)->findOne()?->getId());
                $event->setSourceModuleCode(PayPal::getModuleCode());
                $dispatcher->dispatch($event, TheliaEvents::ORDER_UPDATE_STATUS);
            }
            return new JsonResponse($responseContent);
        } catch (\Exception $exception) {
            Tlog::getInstance()->error($exception->getMessage());
            return $this->errorResponse($exception->getMessage(), $this->errorStatus($exception));
        }
    }

    /**
     * The buyer approved the payment in several cycles: the order is paid once PayPal itself says the subscription is
     * active, on the plan created for this order.
     */
    #[Route("/subscription", name: "subscription", methods: "POST")]
    public function confirmSubscription(Request $request, PayPalApiService $payPalApiService, EventDispatcherInterface $dispatcher, OrderOwnerGuard $orderOwnerGuard, PlannedPaymentAgreement $plannedPaymentAgreement): JsonResponse
    {
        try {
            $data = json_decode($request->getContent(), true);
            $order = \is_array($data) ? $this->findOrder($data) : null;

            if (!$orderOwnerGuard->isOwnedBy($order, $this->getSession()->getCustomerUser())) {
                return $this->errorResponse('Order not found', 404);
            }

            $subscriptionId = $data['subscription_id'] ?? null;

            if (!\is_string($subscriptionId) || 1 !== preg_match('/^[A-Za-z0-9-]{3,50}$/', $subscriptionId)) {
                return $this->errorResponse('Invalid request body', 400);
            }

            if ($order->isPaymentSecured() || $order->isCancelled(false)) {
                Tlog::getInstance()->error(sprintf('PayPal subscription %s was approved for order %s, which waits for no payment: check it at PayPal.', $subscriptionId, $order->getRef()));

                return $this->errorResponse($order->isPaymentSecured() ? 'This order is already paid.' : 'This order is cancelled and can no longer be paid.', 409);
            }

            $subscription = $payPalApiService->sendGetRequest(PayPal::getBaseUrl() . PayPal::PAYPAL_API_SUBSCRIPTION_URL . '/' . $subscriptionId)->toArray();
            $refusal = $subscriptionId === ($subscription['id'] ?? null) ? $plannedPaymentAgreement->refusalOf($order, $subscription) : 'PayPal answered about another one';

            if (null !== $refusal) {
                Tlog::getInstance()->error(sprintf('PayPal subscription %s does not pay order %s: %s.', $subscriptionId, $order->getRef(), $refusal));

                return $this->errorResponse('This subscription does not pay the order.', 409);
            }

            $plannedPaymentAgreement->rememberSubscription($order, $subscription);

            $event = new OrderEvent($order);
            $event->setStatus(OrderStatusQuery::create()->filterByCode(OrderStatus::CODE_PAID)->findOne()?->getId());
            $event->setSourceModuleCode(PayPal::getModuleCode());
            $dispatcher->dispatch($event, TheliaEvents::ORDER_UPDATE_STATUS);

            return new JsonResponse(json_encode(['id' => $subscriptionId, 'status' => PlannedPaymentAgreement::STATE_ACTIVE], \JSON_THROW_ON_ERROR));
        } catch (\Exception $exception) {
            Tlog::getInstance()->error($exception->getMessage());

            return $this->errorResponse('The payment could not be confirmed.', $this->errorStatus($exception));
        }
    }

    public function createPlan(Request $request, PayPalApiService $payPalApiService, $data, OrderOwnerGuard $orderOwnerGuard, ChargedAmount $chargedAmount, ?PlannedPaymentAgreement $plannedPaymentAgreement = null)
    {
        try {
            $lang = $request->getSession()->getLang();

            $order = $this->findOrder($data);

            if (!$orderOwnerGuard->isOwnedBy($order, $this->getSession()->getCustomerUser())) {
                return new JsonResponse(json_encode(['error' => 'Order not found']), 404);
            }

            // Each cycle of the plan would charge a share of the balance while the order, copied at each cycle, keeps
            // its full prices and no part: a recurring payment is not combined with another payment means. The order
            // is left unpaid, and its cancellation gives the parts back.
            if ($chargedAmount->isPaidInParts($order)) {
                return $this->errorResponse(
                    Translator::getInstance()->trans('A recurring payment cannot be combined with another payment means', [], PayPal::DOMAIN_NAME),
                    409
                );
            }

            $planifiedPayment = PaypalPlanifiedPaymentQuery::create()->findPk($data["planified_payment_id"]);
            $planifiedPayment->setLocale($lang?->getLocale());

            $cycleAmount = round($chargedAmount->forPayPal($order) / $planifiedPayment->getCycle(), 2);

            $currency = CurrencyQuery::create()->findPk($order->getCurrencyId());

            $body = [
                "product_id" => $planifiedPayment->getPaypalId(),
                "name" => $planifiedPayment->getTitle(),
                "description" => $planifiedPayment->getDescription(),
                "billing_cycles" => [[
                    "tenure_type" => 'REGULAR',
                    "sequence" => 1,
                    "total_cycles" => $planifiedPayment->getCycle(),
                    "frequency" => [
                        "interval_unit" => $planifiedPayment->getFrequency(),
                        "interval_count" => $planifiedPayment->getFrequencyInterval(),
                    ],
                    "pricing_scheme" => [
                        "fixed_price" => [
                            "currency_code" => $currency->getCode(),
                            "value" => $cycleAmount
                        ]
                    ]
                ]],
                "payment_preferences" => [
                    "setup_fee" => [
                        "currency_code" => $currency->getCode(),
                        "value" => 0,
                    ]
                ]
            ];

            $response = $payPalApiService->sendPostResquest($body, PayPal::getBaseUrl() . PayPal::PAYPAL_API_CREATE_PLAN_URL);
            $responseContent = $response->getContent();
            $planId = json_decode($responseContent, true)['id'] ?? null;

            // Without the id of the plan, the subscription of the buyer could never be told to pay this order.
            if (!\is_string($planId) || '' === $planId) {
                Tlog::getInstance()->error(sprintf('PayPal answered the creation of the payment plan of order %s without its id.', $order->getRef()));

                return $this->errorResponse('The payment could not be created: please try again.', 502);
            }

            ($plannedPaymentAgreement ?? new PlannedPaymentAgreement($chargedAmount))->rememberPlan($order, $planifiedPayment, $planId);

            return new JsonResponse($responseContent);
        } catch (\Exception $exception) {
            Tlog::getInstance()->error($exception->getMessage());
            return $this->errorResponse($exception->getMessage(), $this->errorStatus($exception));
        }

    }

    /**
     * Whether PayPal says that every capture of its order was declined or failed. A capture it says anything else of,
     * or no capture at all, is no failure.
     *
     * @param array<string, mixed> $payPalOrder
     */
    private function hasOnlyFailedCaptures(array $payPalOrder): bool
    {
        $units = $payPalOrder['purchase_units'] ?? null;
        $failed = false;

        foreach (\is_array($units) ? $units : [] as $unit) {
            $captures = $unit['payments']['captures'] ?? null;

            foreach (\is_array($captures) ? $captures : [] as $capture) {
                if (!\in_array($capture['status'] ?? null, ['DECLINED', 'FAILED'], true)) {
                    return false;
                }

                $failed = true;
            }
        }

        return $failed;
    }

    private function findOrder(array $data): ?Order
    {
        $orderId = $data['order_id'] ?? null;

        return is_numeric($orderId) ? OrderQuery::create()->findPk((int) $orderId) : null;
    }

    /**
     * An exception code is not an HTTP status (most are 0): only a real error status is kept.
     */
    private function errorStatus(\Throwable $exception): int
    {
        $code = $exception->getCode();

        return \is_int($code) && $code >= 400 && $code <= 599 ? $code : 500;
    }

    private function errorResponse(string $message, int $status, ?string $code = null): JsonResponse
    {
        return new JsonResponse(json_encode(['error' => $message] + (null === $code ? [] : ['code' => $code])), $status);
    }
}
