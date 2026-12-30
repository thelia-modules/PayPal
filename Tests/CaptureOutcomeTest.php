<?php

declare(strict_types=1);

namespace PayPal\Tests;

require_once __DIR__.'/ActivatedPayPal.php';

use PayPal\Controller\PayPalApiController;
use PayPal\Model\PaypalOrder;
use PayPal\PayPal;
use PayPal\Service\OrderOwnerGuard;
use PayPal\Service\PayPalApiService;
use PayPal\Service\PayPalDeferredCapture;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Domain\Payment\Service\PaymentTransactionRecorder;
use Thelia\Model\Map\OrderTableMap;
use Thelia\Model\Order;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatus;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * What the shop makes of PayPal's answer to the capture. Nothing here calls PayPal.
 */
final class CaptureOutcomeTest extends ActionIntegrationTestCase
{
    use ActivatedPayPal;

    private Session $session;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['login', 'password', 'sandbox_login', 'sandbox_password'] as $name) {
            PayPal::setConfigValue($name, 'test');
        }
        PayPal::setConfigValue('sandbox', '1');
        PayPal::setConfigValue('capture_mode', PayPal::CAPTURE_MODE_CAPTURE);
        $this->session = new Session(new MockArraySessionStorage());
    }

    /**
     * @return iterable<string, array{MockResponse, int}>
     */
    public static function failedCaptures(): iterable
    {
        yield 'card refused' => [new JsonMockResponse(['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => 'INSTRUMENT_DECLINED']]], ['http_code' => 422]), 422];
        yield 'PayPal down' => [new JsonMockResponse(['name' => 'INTERNAL_SERVER_ERROR'], ['http_code' => 500]), 500];
        yield 'connection lost' => [new MockResponse((static function (): \Generator { yield new TransportException('lost'); })()), 500];
    }

    #[DataProvider('failedCaptures')]
    public function testAFailedCaptureLeavesTheOrderAsItIs(MockResponse $answer, int $expectedStatus): void
    {
        $order = $this->orderAtPayPal();

        [$status, $body] = $this->capture($order, $answer);

        self::assertSame($expectedStatus, $status);
        self::assertArrayNotHasKey('code', $body);
        self::assertTrue($this->reread($order)->isNotPaid());
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function completedOrders(): iterable
    {
        yield 'captured' => [self::units(['COMPLETED']), true];
        yield 'pending' => [self::units(['PENDING']), true];
        yield 'unknown status' => [self::units(['ANYTHING']), true];
        yield 'no status' => [self::units([null]), true];
        yield 'no capture' => [self::units([]), true];
        yield 'no detail' => [null, true];
        yield 'one of two captured' => [self::units(['DECLINED', 'COMPLETED']), true];
        yield 'one of two captured, in another unit' => [self::units(['FAILED'], ['COMPLETED']), true];
        yield 'one of two pending' => [self::units(['DECLINED', 'PENDING']), true];
        yield 'declined' => [self::units(['DECLINED']), false];
        yield 'failed' => [self::units(['FAILED']), false];
        yield 'all declined or failed' => [self::units(['DECLINED'], ['FAILED']), false];
    }

    /**
     * PayPal completes its order even when the card is declined: the money is in the status of the capture.
     */
    #[DataProvider('completedOrders')]
    public function testACompletedPayPalOrderPaysTheOrderUnlessEveryCaptureFailed(mixed $units, bool $paid): void
    {
        $order = $this->orderAtPayPal();
        $answer = ['id' => 'PAYPAL-ORDER-1', 'status' => 'COMPLETED'] + (null === $units ? [] : ['purchase_units' => $units]);

        [$status, $body] = $this->capture($order, new JsonMockResponse($answer));

        self::assertSame($paid ? 200 : 422, $status);
        self::assertArrayNotHasKey('code', $body);
        self::assertSame($paid, $this->reread($order)->isPaid());
        self::assertSame(!$paid, $this->reread($order)->isNotPaid());
    }

    /**
     * @param list<string|null> ...$statusesByUnit
     *
     * @return list<array<string, mixed>>
     */
    private static function units(array ...$statusesByUnit): array
    {
        return array_map(static fn (array $statuses): array => ['payments' => ['captures' => array_map(
            static fn (?string $status): array => ['id' => 'CAP'] + (null === $status ? [] : ['status' => $status]),
            $statuses,
        )]], array_values($statusesByUnit));
    }

    private function orderAtPayPal(): Order
    {
        $order = $this->factory->order(null, ['statusCode' => OrderStatus::CODE_NOT_PAID, 'postage' => 100, 'paymentModuleCode' => 'PayPal']);
        (new PaypalOrder())
            ->setId($order->getId())
            ->setPaymentId('PAYPAL-ORDER-1')
            ->setAmount('100')
            ->setPlanifiedTitle('')
            ->setPlanifiedFrequency('')
            ->setPlanifiedFrequencyInterval(0)
            ->setPlanifiedCycle(0)
            ->save($this->getPropelConnection());

        return $order;
    }

    /**
     * @return array{int, array<string, mixed>}
     */
    private function capture(Order $order, MockResponse $answer): array
    {
        $this->session->setCustomerUser($order->getCustomer());
        $request = new Request(content: json_encode(['order_id' => $order->getId()], \JSON_THROW_ON_ERROR));
        $request->setSession($this->session);
        $api = new PayPalApiService(new MockHttpClient(function (string $method, string $url) use ($answer): MockResponse {
            if (str_ends_with($url, PayPal::PAYPAL_API_AUTH_URL)) {
                return new JsonMockResponse(['access_token' => 'token']);
            }

            self::assertStringEndsWith('/v2/checkout/orders/PAYPAL-ORDER-1/capture', $url);

            return $answer;
        }));
        $controller = new class($this->session) extends PayPalApiController {
            public function __construct(private readonly Session $session)
            {
            }

            protected function getSession(): Session
            {
                return $this->session;
            }
        };

        $dispatcher = static::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $response = $controller->captureOrder($request, $api, $dispatcher, new OrderOwnerGuard(), new PayPalDeferredCapture($api, $this->getService(PaymentTransactionRecorder::class)));
        self::assertInstanceOf(Response::class, $response);

        return [$response->getStatusCode(), json_decode(json_decode((string) $response->getContent(), false, 512, \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR)];
    }

    private function reread(Order $order): Order
    {
        OrderTableMap::clearInstancePool();

        return OrderQuery::create()->findPk($order->getId()) ?? self::fail('The order is gone.');
    }
}
