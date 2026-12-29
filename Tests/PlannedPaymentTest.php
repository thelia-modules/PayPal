<?php

declare(strict_types=1);

namespace PayPal\Tests;

use PayPal\Controller\PayPalApiController;
use PayPal\Model\PaypalOrderQuery;
use PayPal\Model\PaypalPlanifiedPayment;
use PayPal\PayPal;
use PayPal\Service\ChargedAmount;
use PayPal\Service\OrderOwnerGuard;
use PayPal\Service\PayPalApiService;
use PayPal\Service\PlannedPaymentAgreement;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Model\Customer;
use Thelia\Model\LangQuery;
use Thelia\Model\Order;
use Thelia\Model\OrderQuery;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * A payment in several cycles: the plan the shop creates at PayPal, the subscription the buyer approves in their
 * browser, and the order PayPal's own answer pays. Needs the models of the module; nothing here calls PayPal.
 */
final class PlannedPaymentTest extends ActionIntegrationTestCase
{
    /** @var list<string> what was asked of PayPal, in order */
    private array $asked = [];

    /** @var array<string, mixed> the subscription as PayPal describes it */
    private array $subscription = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['login', 'password', 'sandbox_login', 'sandbox_password'] as $name) {
            PayPal::setConfigValue($name, 'test');
        }

        $this->subscription = ['id' => 'I-SUB1', 'plan_id' => 'P-PLAN1', 'status' => 'ACTIVE', 'plan_overridden' => false, 'start_time' => gmdate('Y-m-d\TH:i:s\Z')];
    }

    public function testTheOrderIsPaidOnceTheBuyerApprovedTheSubscription(): void
    {
        $order = $this->orderWithItsPlan();
        self::assertFalse($this->reread($order)->isPaid(), 'A plan is no payment.');

        $response = $this->confirm($order, $order->getCustomer());

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertTrue($this->reread($order)->isPaid());
        self::assertSame('I-SUB1', PaypalOrderQuery::create()->findPk($order->getId())?->getAgreementId());
        self::assertStringEndsWith('GET https://api-m.paypal.com/v1/billing/subscriptions/I-SUB1', end($this->asked) ?: '');
    }

    /**
     * @param array<string, mixed> $said
     */
    #[DataProvider('subscriptionsThatDoNotPayTheOrder')]
    public function testASubscriptionPayPalDoesNotConfirmLeavesTheOrderUnpaid(array $said): void
    {
        $order = $this->orderWithItsPlan();
        $this->subscription = $said + $this->subscription;

        self::assertSame(409, $this->confirm($order, $order->getCustomer())->getStatusCode());
        self::assertFalse($this->reread($order)->isPaid());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function subscriptionsThatDoNotPayTheOrder(): iterable
    {
        yield 'on another plan' => [['plan_id' => 'P-CHEAPER']];
        yield 'not approved' => [['status' => 'APPROVAL_PENDING']];
        yield 'at other prices' => [['plan_overridden' => true]];
        yield 'to begin in a year' => [['start_time' => gmdate('Y-m-d\TH:i:s\Z', time() + 31536000)]];
        yield 'another subscription' => [['id' => 'I-OTHER']];
    }

    public function testTheAmountOfTheOrderChangedSinceItsPlanLeavesItUnpaid(): void
    {
        $order = $this->orderWithItsPlan();
        $this->reread($order)->setPostage('150')->save();

        self::assertSame(409, $this->confirm($order, $order->getCustomer())->getStatusCode());
        self::assertFalse($this->reread($order)->isPaid());
    }

    public function testOnlyTheBuyerConfirmsTheirOrder(): void
    {
        $order = $this->orderWithItsPlan();
        $this->asked = [];

        self::assertSame(404, $this->confirm($order, $this->factory->customer($this->factory->customerTitle()))->getStatusCode());
        self::assertSame([], $this->asked);
    }

    private function orderWithItsPlan(): Order
    {
        $order = $this->factory->order(null, ['postage' => 120, 'paymentModuleCode' => PayPal::getModuleCode()]);
        $plan = (new PaypalPlanifiedPayment())->setFrequency('MONTH')->setFrequencyInterval(1)->setCycle(3)->setPaypalId('PROD-1');
        $plan->setLocale('en_US')->setTitle('Three times')->save();

        $request = $this->request($order->getCustomer(), []);
        $chargedAmount = new ChargedAmount($this->getService(EventDispatcherInterface::class));
        $response = $this->controller($request)->createPlan(
            $request,
            $this->payPal(),
            ['order_id' => $order->getId(), 'planified_payment_id' => $plan->getId()],
            new OrderOwnerGuard(),
            $chargedAmount,
        );
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return $order;
    }

    private function confirm(Order $order, Customer $customer): Response
    {
        $request = $this->request($customer, ['order_id' => $order->getId(), 'subscription_id' => 'I-SUB1']);
        $dispatcher = $this->getService(EventDispatcherInterface::class);

        return $this->controller($request)->confirmSubscription($request, $this->payPal(), $dispatcher, new OrderOwnerGuard(), new PlannedPaymentAgreement(new ChargedAmount($dispatcher)));
    }

    private function payPal(): PayPalApiService
    {
        return new PayPalApiService(new MockHttpClient(function (string $method, string $url): JsonMockResponse {
            $this->asked[] = $method.' '.str_replace('.sandbox', '', $url);

            return new JsonMockResponse(match (true) {
                str_ends_with($url, '/v1/oauth2/token') => ['access_token' => 'token'],
                str_ends_with($url, '/v1/billing/plans') => ['id' => 'P-PLAN1', 'status' => 'ACTIVE'],
                str_contains($url, '/v1/billing/subscriptions/') => $this->subscription,
                default => self::fail('Not expected: '.$url),
            });
        }));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function request(Customer $customer, array $body): Request
    {
        $session = new Session(new MockArraySessionStorage());
        $session->setLang(LangQuery::create()->findOneByByDefault(1));
        $session->setCustomerUser($customer);
        $request = new Request(content: json_encode($body, \JSON_THROW_ON_ERROR));
        $request->setSession($session);

        return $request;
    }

    private function controller(Request $request): PayPalApiController
    {
        return new class($request->getSession()) extends PayPalApiController {
            public function __construct(private readonly Session $session)
            {
            }

            protected function getSession(): Session
            {
                return $this->session;
            }
        };
    }

    private function reread(Order $order): Order
    {
        \Thelia\Model\Map\OrderTableMap::clearInstancePool();

        return OrderQuery::create()->findPk($order->getId()) ?? self::fail('The order is gone.');
    }
}
