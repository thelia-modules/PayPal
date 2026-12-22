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
require_once __DIR__.'/ActivatedPayPal.php';

use PayPal\PayPal;
use PHPUnit\Framework\Attributes\DataProvider;
use Thelia\Mailer\MailerFactory;
use Thelia\Model\ConfigQuery;
use Thelia\Test\IntegrationTestCase;

/**
 * The two payment confirmation messages render with the mail theme of Thelia 3, in HTML and in text.
 *
 * Run from the root of the Thelia project the module is installed in, against a disposable database (see bootstrap.php).
 */
final class PaymentConfirmationEmailTest extends IntegrationTestCase
{
    use ActivatedPayPal;

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function messages(): iterable
    {
        yield 'payment' => [PayPal::CONFIRMATION_MESSAGE_NAME];
        yield 'recurring payment' => [PayPal::RECURSIVE_MESSAGE_NAME];
    }

    #[DataProvider('messages')]
    public function testTheMessageRendersInHtmlAndInText(string $messageName): void
    {
        $email = static::getContainer()->get(MailerFactory::class)->createEmailMessage(
            $messageName,
            ['shop@example.com' => 'Shop'],
            ['customer@example.com' => 'Customer'],
            ['order_id' => 1, 'order_ref' => 'ORD-PAYPAL-106'],
            'en_US',
        );

        $html = (string) $email->getHtmlBody();
        $text = (string) $email->getTextBody();

        self::assertStringContainsString('ORD-PAYPAL-106', (string) $email->getSubject());
        self::assertStringContainsString('The payment of your order ORD-PAYPAL-106 is confirmed', $html);
        self::assertMatchesRegularExpression('#<a href="[^"]*/account">#', $html);
        self::assertStringContainsString('This is a confirmation of the payment of your order ORD-PAYPAL-106 via Paypal on our shop.', $text);
        self::assertStringContainsString('in your customer account at '.ConfigQuery::read('url_site'), $text);
        self::assertStringNotContainsString('{', $text);
        self::assertStringNotContainsString('%', $text);
    }

    #[DataProvider('messages')]
    public function testTheMessageIsTranslatedInFrench(string $messageName): void
    {
        $email = static::getContainer()->get(MailerFactory::class)->createEmailMessage(
            $messageName,
            ['shop@example.com' => 'Shop'],
            ['customer@example.com' => 'Customer'],
            ['order_id' => 1, 'order_ref' => 'ORD-PAYPAL-106'],
            'fr_FR',
        );

        $html = (string) $email->getHtmlBody();
        $text = (string) $email->getTextBody();

        self::assertSame('Confirmation du paiement de votre commande ORD-PAYPAL-106', (string) $email->getSubject());
        self::assertStringContainsString('Le paiement de votre commande ORD-PAYPAL-106 est confirmé', $html);
        self::assertStringContainsString('Merci encore pour votre achat.', $html);
        self::assertStringContainsString('Cher client,', $text);
        self::assertStringContainsString('Nous vous confirmons le paiement de votre commande ORD-PAYPAL-106 par PayPal sur notre boutique.', $text);
        self::assertStringContainsString('Votre facture est disponible dans votre compte client sur', $text);
    }
}
