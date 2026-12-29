<?php

declare(strict_types=1);

namespace PayPal\Tests;

use PayPal\Controller\PayPalFrontController;
use PayPal\PayPal;
use PayPal\Service\OrderOwnerGuard;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Thelia\Core\HttpFoundation\Request;
use Thelia\Core\HttpFoundation\Session\Session;
use Thelia\Model\Currency;
use Thelia\Model\LangQuery;
use Thelia\Test\ActionIntegrationTestCase;

/**
 * The payment page loads the JavaScript SDK of PayPal in one currency: the one of the order to pay.
 */
final class PaymentPageCurrencyTest extends ActionIntegrationTestCase
{
    public function testThePageIsLoadedInTheCurrencyOfTheOrder(): void
    {
        $currency = (new Currency())->setCode('CHF')->setSymbol('CHF')->setFormat('%n %s')->setRate(1.0)->setVisible(1);
        $currency->setLocale('en_US')->setName('Swiss franc')->save();
        $order = $this->factory->order(null, ['postage' => 100, 'paymentModuleCode' => PayPal::getModuleCode()]);
        $order->setCurrencyId($currency->getId())->save();

        $session = new Session(new MockArraySessionStorage());
        $session->setLang(LangQuery::create()->findOneByByDefault(1));
        $session->setCustomerUser($order->getCustomer());
        $request = new Request(['order_id' => $order->getId()]);
        $request->setSession($session);
        $controller = new class($session) extends PayPalFrontController {
            /** @var array<string, mixed> */
            public array $page = [];

            public function __construct(private readonly Session $session)
            {
            }

            protected function getSession(): Session
            {
                return $this->session;
            }

            protected function render($templateName, $args = [], $status = 200): Response
            {
                $this->page = $args;

                return new Response();
            }
        };

        $controller->showPayPalPaymentPage($request, new OrderOwnerGuard());

        self::assertSame('CHF', $controller->page['currency']);
    }
}
