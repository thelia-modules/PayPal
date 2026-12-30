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

require_once __DIR__.'/ActivatedPayPal.php';

use PayPal\PayPal;
use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Model\Order;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * The shop is told about every order when it is placed, once, whatever the setting that keeps the e-mail of the
 * customer for the payment: the help text of that setting says so.
 */
final class OrderNotificationEmailTest extends IntegrationTestCase
{
    use ActivatedPayPal;

    /** @var list<string> the e-mails that reached the core, in order */
    private array $sent = [];

    /**
     * @param list<string> $atPlacement
     * @param list<string> $atPayment
     */
    #[DataProvider('settings')]
    public function testTheShopIsNotifiedOnceWhenTheOrderIsPlaced(string $onlyIfPaid, array $atPlacement, array $atPayment): void
    {
        PayPal::setConfigValue('send_confirmation_message_only_if_paid', $onlyIfPaid);
        PayPal::setConfigValue('send_payment_confirmation_message', '');
        $this->recordTheEmails();
        $order = $this->createFixtureFactory()->order(null, ['statusCode' => OrderStatus::CODE_NOT_PAID, 'paymentModuleCode' => 'PayPal']);

        // What Thelia\Action\Order::create() dispatches once the order is written.
        $placed = new OrderEvent($order);
        $this->dispatcher()->dispatch(clone $placed, TheliaEvents::ORDER_SEND_CONFIRMATION_EMAIL);
        $this->dispatcher()->dispatch(clone $placed, TheliaEvents::ORDER_SEND_NOTIFICATION_EMAIL);
        self::assertSame($atPlacement, $this->sent, 'at the placement');

        $this->sent = [];
        $this->pay($order);
        self::assertSame($atPayment, $this->sent, 'at the payment');
    }

    /**
     * @return iterable<string, array{string, list<string>, list<string>}>
     */
    public static function settings(): iterable
    {
        yield 'confirmation at once' => ['', ['customer', 'shop'], []];
        yield 'confirmation once paid' => ['1', ['shop'], ['customer']];
    }

    private function pay(Order $order): void
    {
        $event = new OrderEvent(OrderQuery::create()->findPk($order->getId()) ?? self::fail('The order is gone.'));
        $event->setStatus((int) OrderStatusQuery::getPaidStatus()->getId());
        $this->dispatcher()->dispatch($event, TheliaEvents::ORDER_UPDATE_STATUS);
        self::assertTrue($event->getOrder()->isPaid());
    }

    private function recordTheEmails(): void
    {
        foreach ([TheliaEvents::ORDER_SEND_CONFIRMATION_EMAIL => 'customer', TheliaEvents::ORDER_SEND_NOTIFICATION_EMAIL => 'shop'] as $event => $recipient) {
            // In the place of the core, which sends the e-mail at 128: an event stopped before never gets there.
            $this->dispatcher()->addListener($event, function (OrderEvent $event) use ($recipient): void {
                $this->sent[] = $recipient;
                $event->stopPropagation();
            }, 128);
        }
    }

    private function dispatcher(): \Symfony\Component\EventDispatcher\EventDispatcherInterface
    {
        return static::getContainer()->get('event_dispatcher');
    }
}
