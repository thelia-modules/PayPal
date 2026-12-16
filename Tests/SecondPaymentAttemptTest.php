<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PayPal\Tests;

// The tests are found by their path, not by an autoload: the shared fixtures are loaded the same way.
require_once __DIR__.'/PaymentPartsFixtures.php';
require_once __DIR__.'/ActivatedPayPal.php';

use PayPal\Model\PaypalOrderQuery;
use PayPal\Service\Base\PayPalBaseService;
use Thelia\Test\IntegrationTestCase;

/**
 * The PaypalOrder of an order is keyed by the id of the order: the buyer who comes back from PayPal without paying and
 * tries again must reach PayPal with the same row, not fail on a duplicate primary key, and the payment of the first
 * attempt, still in flight, must stay found by the return until the new payment replaces it.
 *
 * Needs the models of the module, generated when setUpBeforeClass() activates it. Nothing here calls PayPal.
 *
 * Run from the root of the Thelia project the module is installed in, against a disposable database (see bootstrap.php).
 */
final class SecondPaymentAttemptTest extends IntegrationTestCase
{
    use ActivatedPayPal;
    use PaymentPartsFixtures;

    public function testASecondAttemptOnTheSameOrderReusesItsPayPalOrder(): void
    {
        $order = $this->orderOf100();
        $service = $this->service();

        $service->generatePayPalOrder($order);
        $service->updatePayPalOrder(PaypalOrderQuery::create()->findPk($order->getId()), 'created', 'PAY-FIRST');

        // The attempt goes on, with a balance that changed in the meantime.
        $this->payInParts($order, '30.000000', '70.000000');
        $retried = $service->generatePayPalOrder($order)->getPayPalOrder();

        self::assertSame(1, PaypalOrderQuery::create()->filterById($order->getId())->count());
        self::assertSame($order->getId(), $retried->getId());
        self::assertSame(70.0, (float) PaypalOrderQuery::create()->findPk($order->getId())->getAmount(), 'the amount follows the new attempt');
        self::assertSame('PAY-FIRST', PaypalOrderQuery::create()->findPk($order->getId())->getPaymentId(), 'the payment in flight is still found by the return until the new one replaces it');

        $service->updatePayPalOrder($retried, 'created', 'PAY-SECOND');

        self::assertSame('PAY-SECOND', PaypalOrderQuery::create()->findOneById($order->getId())->getPaymentId());
    }

    public function testTheFirstAttemptStillCreatesItsPayPalOrder(): void
    {
        $order = $this->orderOf100();

        $created = $this->service()->generatePayPalOrder($order)->getPayPalOrder();

        self::assertSame(1, PaypalOrderQuery::create()->filterById($order->getId())->count());
        self::assertSame(100.0, (float) $created->getAmount());
    }

    private function service(): PayPalBaseService
    {
        $service = (new \ReflectionClass(PayPalBaseService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(PayPalBaseService::class, 'dispatcher'))->setValue($service, static::getContainer()->get('event_dispatcher'));

        return $service;
    }
}
