<?php

declare(strict_types=1);

namespace PayPal\Service;

use PayPal\Model\PaypalOrder;
use PayPal\Model\PaypalOrderQuery;
use PayPal\Model\PaypalPlan;
use PayPal\Model\PaypalPlanifiedPayment;
use PayPal\Model\PaypalPlanQuery;
use Thelia\Model\Order;

/**
 * What a payment in several cycles leaves in the shop: the plan created at PayPal for the order, then the subscription
 * the buyer approved on it. The page the buyer pays from creates the subscription in their browser, so what it tells
 * is worth nothing until PayPal itself confirms it, on the plan the shop made.
 */
final readonly class PlannedPaymentAgreement
{
    public const string STATE_ACTIVE = 'ACTIVE';

    public function __construct(private ChargedAmount $chargedAmount)
    {
    }

    public function rememberPlan(Order $order, PaypalPlanifiedPayment $planifiedPayment, string $planId): void
    {
        $paypalOrder = PaypalOrderQuery::create()->filterById($order->getId())->findOneOrCreate();
        $paypalOrder
            ->setAmount((string) $this->chargedAmount->of($order))
            ->setPlanifiedTitle((string) $planifiedPayment->getTitle())
            ->setPlanifiedDescription($planifiedPayment->getDescription())
            ->setPlanifiedFrequency((string) $planifiedPayment->getFrequency())
            ->setPlanifiedFrequencyInterval((int) $planifiedPayment->getFrequencyInterval())
            ->setPlanifiedCycle((int) $planifiedPayment->getCycle())
            ->setPlanifiedMinAmount($planifiedPayment->getMinAmount())
            ->setPlanifiedMaxAmount($planifiedPayment->getMaxAmount())
            ->save();

        (new PaypalPlan())->setPaypalOrderId($order->getId())->setPlanId($planId)->save();
    }

    /**
     * Why the subscription does not pay the order, null when it does.
     *
     * @param array<string, mixed> $subscription the subscription as PayPal describes it
     */
    public function refusalOf(Order $order, array $subscription): ?string
    {
        $planId = PaypalPlanQuery::create()->filterByPaypalOrderId($order->getId())->orderById('desc')->findOne()?->getPlanId();
        $paypalOrder = PaypalOrderQuery::create()->findPk($order->getId());

        // An earlier plan of the order may charge an amount the order no longer has.
        if (null === $planId || null === $paypalOrder || $planId !== ($subscription['plan_id'] ?? null)) {
            return 'it is not on the last plan created for this order';
        }

        if (round((float) $paypalOrder->getAmount(), 2) !== $this->chargedAmount->forPayPal($order)) {
            return 'the amount to pay changed since the plan was created';
        }

        if (self::STATE_ACTIVE !== ($subscription['status'] ?? null)) {
            return sprintf('its status is %s', \is_string($subscription['status'] ?? null) ? $subscription['status'] : 'unknown');
        }

        // Both are open to the browser that creates the subscription: other prices, and a first payment put off.
        if (true === ($subscription['plan_overridden'] ?? false)) {
            return 'it does not follow the prices of the plan';
        }

        return $this->startsNow($subscription['start_time'] ?? null) ? null : 'its first payment is put off';
    }

    /**
     * @param array<string, mixed> $subscription
     */
    public function rememberSubscription(Order $order, array $subscription): void
    {
        $paypalOrder = PaypalOrderQuery::create()->findPk($order->getId());

        if (!$paypalOrder instanceof PaypalOrder) {
            return;
        }

        $payerId = $subscription['subscriber']['payer_id'] ?? null;
        $paypalOrder
            ->setAgreementId((string) $subscription['id'])
            ->setState(self::STATE_ACTIVE)
            ->setPayerId(\is_string($payerId) ? $payerId : null)
            ->save();
    }

    private function startsNow(mixed $startTime): bool
    {
        if (!\is_string($startTime) || '' === $startTime) {
            return false;
        }

        try {
            return new \DateTimeImmutable($startTime) <= new \DateTimeImmutable('+1 day');
        } catch (\Exception) {
            return false;
        }
    }
}
