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

use PHPUnit\Framework\Attributes\DataProvider;
use PayPal\EventListeners\OrderListener;
use PayPal\PayPal;
use PayPal\Service\PayPalAgreementService;
use PayPal\Service\PayPalPaymentService;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RequestStack;
use Thelia\Action\Order as OrderAction;
use Thelia\Core\Event\Order\OrderEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Mailer\MailerFactory;
use Thelia\Model\Order;
use Thelia\Model\OrderQuery;
use Thelia\Model\OrderStatus;
use Thelia\Model\OrderStatusQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * The confirmation of a payment goes out when the order becomes paid, and never again while it moves between the
 * statuses of a paid order: a first parcel leaving ("partially shipped") stands for "paid" too.
 */
final class PaymentConfirmationSentOnceTest extends IntegrationTestCase
{
    /** @var list<string> what the module sent or asked for, in order */
    private array $sent = [];

    /**
     * @param list<string> $moves
     */
    #[DataProvider('movesOfAPaidOrder')]
    public function testTheConfirmationIsNotSentAgainOnceTheOrderIsPaid(array $moves): void
    {
        PayPal::setConfigValue('send_payment_confirmation_message', '1');
        PayPal::setConfigValue('send_confirmation_message_only_if_paid', '1');
        $order = $this->createFixtureFactory()->order(null, ['postage' => 100, 'paymentModuleCode' => 'PayPal']);

        $this->move($order, OrderStatus::CODE_PAID);
        self::assertSame([PayPal::CONFIRMATION_MESSAGE_NAME, TheliaEvents::ORDER_SEND_CONFIRMATION_EMAIL], $this->sent);

        foreach ($moves as $statusCode) {
            $this->move($order, $statusCode);
        }

        self::assertSame([PayPal::CONFIRMATION_MESSAGE_NAME, TheliaEvents::ORDER_SEND_CONFIRMATION_EMAIL], $this->sent);
    }

    /**
     * The listener reads the status the core wrote, and the one the order had before: both are known only after it.
     */
    public function testTheListenerRunsAfterTheCoreHasWrittenTheNewStatus(): void
    {
        self::assertLessThan(
            OrderAction::getSubscribedEvents()[TheliaEvents::ORDER_UPDATE_STATUS][1],
            array_column(OrderListener::getSubscribedEvents()[TheliaEvents::ORDER_UPDATE_STATUS], 1, 0)['updateStatus'],
        );
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function movesOfAPaidOrder(): iterable
    {
        yield 'first parcel' => [['partially_shipped']];
        yield 'preparation, then first parcel' => [[OrderStatus::CODE_PROCESSING, 'partially_shipped']];
    }

    /**
     * The core changes the status, then the listener under test reads the event the core filled in.
     */
    private function move(Order $order, string $statusCode): void
    {
        $status = OrderStatusQuery::create()->findOneByCode($statusCode) ?? self::fail("No $statusCode status.");
        $current = OrderQuery::create()->findPk($order->getId()) ?? self::fail('The order is gone.');
        $event = (new OrderEvent($current))->setStatus($status->getId());

        static::getContainer()->get('event_dispatcher')->dispatch($event, TheliaEvents::ORDER_UPDATE_STATUS);
        (new OrderListener(
            $this->recordingMailer(),
            $this->recordingDispatcher(),
            new RequestStack(),
            $this->createStub(PayPalPaymentService::class),
            $this->createStub(PayPalAgreementService::class),
        ))->updateStatus($event);
    }

    private function recordingMailer(): MailerFactory
    {
        $mailer = $this->createStub(MailerFactory::class);
        $mailer->method('sendEmailToCustomer')->willReturnCallback(function (string $message): void {
            $this->sent[] = $message;
        });

        return $mailer;
    }

    private function recordingDispatcher(): EventDispatcher
    {
        $dispatcher = new EventDispatcher();

        foreach ([TheliaEvents::ORDER_SEND_CONFIRMATION_EMAIL] as $eventName) {
            $dispatcher->addListener($eventName, function () use ($eventName): void {
                $this->sent[] = $eventName;
            });
        }

        return $dispatcher;
    }
}
