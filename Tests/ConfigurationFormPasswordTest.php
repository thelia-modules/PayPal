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

use PayPal\Form\ConfigurationForm;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Csrf\TokenStorage\NativeSessionTokenStorage;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Validator\Validation;
use Thelia\Core\Translation\Translator;

/**
 * The API passwords of the configuration are masked and never written back into the page.
 */
final class ConfigurationFormPasswordTest extends TestCase
{
    private function buildView(): \Symfony\Component\Form\FormView
    {
        $form = new ConfigurationForm();
        $form->init(
            new Request(),
            new EventDispatcher(),
            new Translator(new RequestStack()),
            Forms::createFormFactoryBuilder(),
            Validation::createValidatorBuilder(),
            new NativeSessionTokenStorage(),
            FormType::class,
            ['password' => 'live-secret', 'sandbox_password' => 'sandbox-secret'],
            ['csrf_protection' => false],
        );

        return $form->createView()->getView();
    }

    public function testPasswordFieldsAreMasked(): void
    {
        $view = $this->buildView();

        foreach (['password', 'sandbox_password'] as $name) {
            self::assertContains('password', $view[$name]->vars['block_prefixes'], $name.' must be a PasswordType');
            self::assertSame('password', $view[$name]->vars['type'] ?? 'password');
        }
    }

    public function testStoredPasswordsAreNotRenderedInThePage(): void
    {
        $view = $this->buildView();

        self::assertSame('', $view['password']->vars['value']);
        self::assertSame('', $view['sandbox_password']->vars['value']);
    }

    public function testPasswordFieldsUsePasswordType(): void
    {
        $form = new ConfigurationForm();
        $form->init(
            new Request(),
            new EventDispatcher(),
            new Translator(new RequestStack()),
            Forms::createFormFactoryBuilder(),
            Validation::createValidatorBuilder(),
            new NativeSessionTokenStorage(),
            FormType::class,
            [],
            ['csrf_protection' => false],
        );

        foreach (['password', 'sandbox_password'] as $name) {
            self::assertInstanceOf(PasswordType::class, $form->getForm()->get($name)->getConfig()->getType()->getInnerType());
        }
    }
}
