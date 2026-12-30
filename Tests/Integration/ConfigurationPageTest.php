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

namespace PayPal\Tests\Integration;

require_once __DIR__.'/../ActivatedPayPal.php';

use PayPal\Form\ConfigurationForm;
use PayPal\PayPal;
use PayPal\Tests\ActivatedPayPal;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Template\ParserContext;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The configuration page of the back office: a shop can be set up with its sandbox credentials alone, and a save
 * that is refused says why and leaves every setting as it was.
 */
final class ConfigurationPageTest extends WebIntegrationTestCase
{
    use ActivatedPayPal;

    private AdminSessionInjector $injector;

    protected function setUp(): void
    {
        parent::setUp();

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $admin = (new FixtureFactory($this->getPropelConnection()))->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);

        foreach (['login', 'password', 'merchant_id', 'sandbox', 'sandbox_login', 'sandbox_password'] as $setting) {
            PayPal::setConfigValue($setting, '');
        }
        PayPal::setConfigValue('minimum_amount', '0');
        PayPal::setConfigValue('maximum_amount', '0');
        PayPal::setConfigValue('cart_item_count', '999');
    }

    protected function tearDown(): void
    {
        $this->injector->clear();
        parent::tearDown();
    }

    public function testAShopIsSetUpWithItsSandboxCredentialsAlone(): void
    {
        $page = $this->page();

        foreach (['login', 'password', 'merchant_id'] as $field) {
            self::assertNull($page->filter('#paypal_form_configure_'.$field)->attr('required'), $field.' must not stop the browser');
        }

        $page = $this->save(['sandbox' => '1', 'sandbox_login' => 'sandbox-id', 'sandbox_password' => 'sandbox-secret']);

        self::assertCount(0, $page->filter('form[action$="/admin/module/paypal/configure"] .invalid-feedback, form[action$="/admin/module/paypal/configure"] li'), $page->filter('form')->text());
        self::assertSame('1', PayPal::getConfigValue('sandbox'));
        self::assertSame('sandbox-id', PayPal::getConfigValue('sandbox_login'));
        self::assertSame('sandbox-secret', PayPal::getConfigValue('sandbox_password'));
    }

    /**
     * @param array<string, string> $credentials
     */
    #[DataProvider('incompleteProductionCredentials')]
    public function testOutsideTheSandboxARefusedSaveSaysWhyAndWritesNothing(array $credentials, string $expected): void
    {
        $page = $this->save($credentials + ['minimum_amount' => '12']);

        self::assertStringContainsString($expected, $page->filter('form[action$="/admin/module/paypal/configure"]')->text());
        self::assertSame('', (string) PayPal::getConfigValue('login'));
        self::assertSame('0', PayPal::getConfigValue('minimum_amount'));
        self::assertStringNotContainsString('live-secret', $page->html());

        // Said once: the page opened again shows the stored settings.
        self::assertStringNotContainsString($expected, $this->page()->filter('form[action$="/admin/module/paypal/configure"]')->text());
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function incompleteProductionCredentials(): iterable
    {
        yield 'no login' => [['password' => 'live-secret'], 'This value should not be blank'];
        yield 'no password' => [['login' => 'live-id'], 'Please enter your Paypal password'];
    }

    public function testTheProductionCredentialsAreStillSaved(): void
    {
        $this->save(['login' => 'live-id', 'password' => 'live-secret']);
        // The stored password is kept when the field is left empty.
        $this->save(['login' => 'live-id-2']);

        self::assertSame('live-id-2', PayPal::getConfigValue('login'));
        self::assertSame('live-secret', PayPal::getConfigValue('password'));
    }

    /**
     * @param array<string, string> $values
     */
    private function save(array $values): Crawler
    {
        $form = $this->page()->filter('form[action$="/admin/module/paypal/configure"]')->form();

        foreach ($values as $field => $value) {
            $form['paypal_form_configure['.$field.']'] = $value;
        }

        $this->client->submit($form);
        self::assertTrue($this->client->getResponse()->isRedirect());

        return $this->page();
    }

    private function page(): Crawler
    {
        // The client keeps the container between two requests, a shop does not: what the page shows of a refused save
        // comes from the session.
        $this->getService(ParserContext::class)->remove(ConfigurationForm::class.':'.FormType::class);
        $page = $this->client->request('GET', '/admin/module/PayPal');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        return $page;
    }
}
