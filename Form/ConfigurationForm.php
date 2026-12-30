<?php
/*************************************************************************************/
/*                                                                                   */
/*      Thelia	                                                                     */
/*                                                                                   */
/*      Copyright (c) OpenStudio                                                     */
/*      email : info@thelia.net                                                      */
/*      web : http://www.thelia.net                                                  */
/*                                                                                   */
/*      This program is free software; you can redistribute it and/or modify         */
/*      it under the terms of the GNU General Public License as published by         */
/*      the Free Software Foundation; either version 3 of the License                */
/*                                                                                   */
/*      This program is distributed in the hope that it will be useful,              */
/*      but WITHOUT ANY WARRANTY; without even the implied warranty of               */
/*      MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the                */
/*      GNU General Public License for more details.                                 */
/*                                                                                   */
/*      You should have received a copy of the GNU General Public License            */
/*	    along with this program. If not, see <http://www.gnu.org/licenses/>.         */
/*                                                                                   */
/*************************************************************************************/

namespace PayPal\Form;

use PayPal\PayPal;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\GreaterThanOrEqual;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Thelia\Form\BaseForm;

/**
 * Class ConfigurePaypal
 * @package Paypal\Form
 * @author Thelia <info@thelia.net>
 */
class ConfigurationForm extends BaseForm
{
    const FORM_NAME = 'paypal_form_configure';

    protected function buildForm()
    {
        $this->formBuilder
            ->add(
                'login',
                TextType::class,
                [
                    // Asked for by the server alone: a shop in sandbox mode has none yet.
                    'required' => false,
                    'constraints' => [ new Callback($this->requireLoginOutsideSandbox(...)) ],
                    'label' => $this->translator->trans('login', [], PayPal::DOMAIN_NAME),
                    'label_attr' => [
                        'help' =>  $this->translator->trans('Your Paypal login', [], PayPal::DOMAIN_NAME)
                    ]
                ]
            )
            ->add(
                'password',
                PasswordType::class,
                [
                    // The stored password is never written back into the page: an empty value keeps it
                    // (see ConfigurationController), so the field is checked there, not by NotBlank.
                    'required' => false,
                    'label' => $this->translator->trans('password', [], PayPal::DOMAIN_NAME),
                    'label_attr' => [
                        'help' => $this->translator->trans('Your Paypal password', [], PayPal::DOMAIN_NAME)
                    ]
                ]
            )
            ->add(
                'merchant_id',
                TextType::class,
                [
                    'required' => false,
                    'label' => $this->translator->trans('Merchant ID', [], PayPal::DOMAIN_NAME),
                    'label_attr' => [
                        'help' => $this->translator->trans('The Paypal <a target="_blank" href="%url">identity merchant account</a>', ['%url' => 'https://www.paypal.com/businessprofile/settings/'], PayPal::DOMAIN_NAME)
                    ]
                ]
            )
            ->add(
                'sandbox',
                CheckboxType::class,
                [
                    'value' => 1,
                    'required' => false,
                    'label' => $this->translator->trans('Activate sandbox mode', [], PayPal::DOMAIN_NAME),
                ]
            )
            ->add(
                'sandbox_login',
                TextType::class,
                [
                    'required' => false,
                    'label' => $this->translator->trans('login', [], PayPal::DOMAIN_NAME),
                    'label_attr' => [
                        'help' =>  $this->translator->trans('Your Paypal sandbox login', [], PayPal::DOMAIN_NAME)
                    ]
                ]
            )
            ->add(
                'sandbox_password',
                PasswordType::class,
                [
                    'required' => false,
                    'label' => $this->translator->trans('password', [], PayPal::DOMAIN_NAME),
                    'label_attr' => [
                        'help' => $this->translator->trans('Your Paypal sandbox password', [], PayPal::DOMAIN_NAME)
                    ]
                ]
            )
            ->add(
                'sandbox_merchant_id',
                TextType::class,
                [
                    'required' => false,
                    'label' => $this->translator->trans('Merchant ID', [], PayPal::DOMAIN_NAME),
                    'label_attr' => [
                        'help' => $this->translator->trans('The Paypal <a target="_blank" href="%url">identity merchant account</a>', ['%url' => 'https://www.paypal.com/businessprofile/settings/'], PayPal::DOMAIN_NAME)
                    ]
                ]
            )
            ->add(
                'allowed_ip_list',
                TextareaType::class,
                [
                    'required' => false,
                    'label' => $this->translator->trans('Allowed IPs in test mode', [], PayPal::DOMAIN_NAME),
                    'label_attr' => [
                        'help' => $this->translator->trans(
                            'List of IP addresses allowed to use this payment on the front-office when in test mode (your current IP is %ip). One address per line',
                            [ '%ip' => $this->getRequest()->getClientIp() ],
                            PayPal::DOMAIN_NAME
                        )
                    ],
                    'attr' => [
                        'rows' => 3
                    ]
                ]
            )
            ->add(
                'minimum_amount',
                TextType::class,
                [
                    'constraints' => [
                        new NotBlank(),
                        new GreaterThanOrEqual(array('value' => 0))
                    ],
                    'required' => false,
                    'label' => $this->translator->trans('Minimum order total', [], PayPal::DOMAIN_NAME),
                    'label_attr' => [
                        'help' => $this->translator->trans(
                            'Minimum order total in the default currency for which this payment method is available. Enter 0 for no minimum',
                            [],
                            PayPal::DOMAIN_NAME
                        )
                    ]
                ]
            )
            ->add(
                'maximum_amount',
                TextType::class,
                [
                    'constraints' => [
                        new NotBlank(),
                        new GreaterThanOrEqual(array('value' => 0))
                    ],
                    'required' => false,
                    'label' => $this->translator->trans('Maximum order total', [], PayPal::DOMAIN_NAME),
                    'label_attr' => [
                        'help' => $this->translator->trans(
                            'Maximum order total in the default currency for which this payment method is available. Enter 0 for no maximum',
                            [],
                            PayPal::DOMAIN_NAME
                        )
                    ]
                ]
            )
            ->add(
                'cart_item_count',
                TextType::class,
                [
                    'constraints' => [
                        new NotBlank(),
                        new GreaterThanOrEqual(array('value' => 0))
                    ],
                    'required' => false,
                    'label' => $this->translator->trans('Maximum items in cart', [], PayPal::DOMAIN_NAME),
                    'label_attr' => [
                        'help' => $this->translator->trans(
                            'Maximum number of items in the customer cart for which this payment method is available.',
                            [],
                            PayPal::DOMAIN_NAME
                        )
                    ]
                ]
            )
            ->add(
                'capture_mode',
                ChoiceType::class,
                [
                    'choices' => [
                        $this->translator->trans('Take the payment at once', [], PayPal::DOMAIN_NAME) => PayPal::CAPTURE_MODE_CAPTURE,
                        $this->translator->trans('Authorize first, capture from the order page', [], PayPal::DOMAIN_NAME) => PayPal::CAPTURE_MODE_AUTHORIZE,
                    ],
                    'required' => true,
                    // A configuration page that does not show the field (the Smarty back office)
                    // keeps the mode the shop chose, instead of switching it back to the default.
                    'empty_data' => PayPal::getConfigValue('capture_mode', PayPal::CAPTURE_MODE_CAPTURE),
                    'label' => $this->translator->trans('Capture of the payment', [], PayPal::DOMAIN_NAME),
                    'label_attr' => [
                        'help' => $this->translator->trans(
                            'Authorizing first, PayPal only holds the amount: the order waits for its capture, made in full or in part from the payment card of the order page or with the admin API.',
                            [],
                            PayPal::DOMAIN_NAME
                        )
                    ]
                ]
            )
            ->add(
                'method_paypal',
                CheckboxType::class,
                [
                    'value' => 1,
                    'required' => false,
                    'label' => $this->translator->trans('Activate payment with PayPal account', [], PayPal::DOMAIN_NAME),
                    'label_attr' => [
                        'help' => $this->translator->trans(
                            'If checked, the order can be paid by PayPal account.',
                            [],
                            PayPal::DOMAIN_NAME
                        )
                    ]
                ]
            )
            ->add(
                'method_paypal_with_in_context',
                CheckboxType::class,
                [
                    'value' => 1,
                    'required' => false,
                    'label' => $this->translator->trans('Use InContext mode for classic PayPal payment', [], PayPal::DOMAIN_NAME),
                    'label_attr' => [
                        'help' => $this->translator->trans(
                            'If checked, a PayPal popup will be used to execute the payment.',
                            [],
                            PayPal::DOMAIN_NAME
                        )
                    ]
                ]
            )
            ->add(
                'method_express_checkout',
                CheckboxType::class,
                [
                    'value' => 1,
                    'required' => false,
                    'label' => $this->translator->trans('Activate Express Checkout payment with PayPal', [], PayPal::DOMAIN_NAME),
                    'label_attr' => [
                        'help' => $this->translator->trans(
                            'If checked, the order can be paid directly from cart.',
                            [],
                            PayPal::DOMAIN_NAME
                        )
                    ]
                ]
            )
            ->add(
                'method_credit_card',
                CheckboxType::class,
                [
                    'value' => 1,
                    'required' => false,
                    'label' => $this->translator->trans('Activate payment with credit card', [], PayPal::DOMAIN_NAME),
                    'label_attr' => [
                        'help' => $this->translator->trans(
                            'If checked, the order can be paid by credit card.',
                            [],
                            PayPal::DOMAIN_NAME
                        )
                    ]
                ]
            )
            ->add(
                'method_planified_payment',
                CheckboxType::class,
                [
                    'value' => 1,
                    'required' => false,
                    'label' => $this->translator->trans('Activate payment with planified payment', [], PayPal::DOMAIN_NAME),
                    'label_attr' => [
                        'help' => $this->translator->trans(
                            'If checked, the order can be paid by planified payement.',
                            [],
                            PayPal::DOMAIN_NAME
                        )
                    ]
                ]
            )
            ->add(
                'send_confirmation_message_only_if_paid',
                CheckboxType::class,
                [
                    'value' => 1,
                    'required' => false,
                    'label' => $this->translator->trans('Send order confirmation on payment success', [], PayPal::DOMAIN_NAME),
                    'label_attr' => [
                        'help' => $this->translator->trans(
                            'If checked, the order confirmation message is sent to the customer only when the payment is successful. The order notification is always sent to the shop administrator',
                            [],
                            PayPal::DOMAIN_NAME
                        )
                    ]
                ]
            )
            ->add(
                'send_payment_confirmation_message',
                CheckboxType::class,
                [
                    'value' => 1,
                    'required' => false,
                    'label' => $this->translator->trans('Send a payment confirmation e-mail', [], PayPal::DOMAIN_NAME),
                    'label_attr' => [
                        'help' => $this->translator->trans(
                            'If checked, a payment confirmation e-mail is sent to the customer.',
                            [],
                            PayPal::DOMAIN_NAME
                        )
                    ]
                ]
            )
            ->add(
                'send_recursive_message',
                CheckboxType::class,
                [
                    'value' => 1,
                    'required' => false,
                    'label' => $this->translator->trans('Send a recursive payment confirmation e-mail', [], PayPal::DOMAIN_NAME),
                    'label_attr' => [
                        'help' => $this->translator->trans(
                            'If checked, a payment confirmation e-mail is sent to the customer after each PayPal transaction.',
                            [],
                            PayPal::DOMAIN_NAME
                        )
                    ]
                ]
            )
        ;
    }

    private function requireLoginOutsideSandbox(?string $login, ExecutionContextInterface $context): void
    {
        if (!$this->form->get('sandbox')->getData()) {
            $context->getValidator()->inContext($context)->validate($login, new NotBlank());
        }
    }

    /**
     * @return string the name of your form. This name must be unique
     */
    public static function getName(): string
    {
        return self::FORM_NAME;
    }
}
