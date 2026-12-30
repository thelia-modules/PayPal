<?php

declare(strict_types=1);

namespace PayPal\Tests\Integration;

use PayPal\Model\PaypalOrder;
use PayPal\PayPal;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\Module;
use Thelia\Model\ModuleQuery;
use Thelia\Model\OrderStatus;
use Thelia\Module\BaseModule;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\Flexy\CustomerSessionInjector;

/**
 * The checkout asks PayPal for nothing on an order that waits for no payment: one already paid
 * or authorized, or one the shop cancelled, neither when it creates the PayPal order nor when the
 * buyer comes back from approving it.
 */
final class PayApiTest extends WebIntegrationTestCase
{
    private CustomerSessionInjector $injector;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        (new \ReflectionProperty(BaseModule::class, 'moduleIds'))->setValue(null, []);

        if (null === ModuleQuery::create()->findOneByCode(PayPal::getModuleCode())) {
            (new Module())
                ->setCode(PayPal::getModuleCode())
                ->setFullNamespace(PayPal::class)
                ->setVersion('1.0.0')
                ->setType(BaseModule::PAYMENT_MODULE_TYPE)
                ->setCategory('payment')
                ->setActivate(BaseModule::IS_ACTIVATED)
                ->save($this->getPropelConnection());
        }

        $this->injector = new CustomerSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $this->factory = new FixtureFactory($this->getPropelConnection());
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function ordersWaitingForNoPayment(): iterable
    {
        yield 'paid' => [OrderStatus::CODE_PAID, 'already_paid'];
        yield 'cancelled' => [OrderStatus::CODE_CANCELED, null];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ordersWaitingForNoPayment')]
    public function testAnOrderWaitingForNoPaymentIsNotPaid(string $statusCode, ?string $expectedCode): void
    {
        $order = $this->factory->order(null, ['statusCode' => $statusCode, 'paymentModuleCode' => PayPal::getModuleCode()]);
        $this->injector->setCustomer($order->getCustomer());

        $this->client->request('POST', '/paypal/api/pay', content: json_encode(['order_id' => $order->getId()], \JSON_THROW_ON_ERROR));

        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        self::assertSame($expectedCode, $this->refusal()['code'] ?? null, 'what the payment page tells the buyer');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ordersWaitingForNoPayment')]
    public function testAnOrderWaitingForNoPaymentIsNotCapturedOnTheReturnOfTheBuyer(string $statusCode, ?string $expectedCode): void
    {
        $order = $this->factory->order(null, ['statusCode' => $statusCode, 'paymentModuleCode' => PayPal::getModuleCode()]);
        (new PaypalOrder())
            ->setId($order->getId())
            ->setPaymentId('PAYPAL-ORDER-1')
            ->setAmount('0')
            ->setPlanifiedTitle('')
            ->setPlanifiedFrequency('')
            ->setPlanifiedFrequencyInterval(0)
            ->setPlanifiedCycle(0)
            ->save($this->getPropelConnection());
        $this->injector->setCustomer($order->getCustomer());

        $this->client->request('POST', '/paypal/api/capture', content: json_encode(['order_id' => $order->getId()], \JSON_THROW_ON_ERROR));

        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        self::assertSame($expectedCode, $this->refusal()['code'] ?? null, 'what the payment page tells the buyer');
    }

    /**
     * The payment page reads the reason in this answer, a JSON document written in a JSON string.
     *
     * @return array<string, string>
     */
    private function refusal(): array
    {
        return json_decode(json_decode((string) $this->client->getResponse()->getContent(), false, 512, \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR);
    }
}
