# PayPal

* I)   Install notes
* II)  Configure your PayPal account
* III) Module options payments

## I)  Installation

### Composer

> **WARNING** : A console access is required to update dependencies. If you don't have a console access, please get the latest 2.x version of the module here : https://github.com/thelia-modules/Paypal/tree/2.x

To install the module with Composer, open a console, navigate to the Thelia diorectory and type the following command to add the dependency to Thelia composer.json file.

```
composer require thelia/paypal-module:~4.0.0
```

## II) Configure your PayPal account

- Log In on [developer.paypal.com] (https://developer.paypal.com "developer.paypal.com")
- Create REST API apps [here] (https://developer.paypal.com/developer/applications/ "here")
- Click on Create App
- Fill the fields : App Name & Sandbox developer account
- Click on Create App
- Note the Client ID to use it later in the module configuration
- Note the Client SECRET to use it later in the module configuration

#### In SANDBOX WEBHOOKS
- To fill this part, go to your module configuration page to see the urls to implement

#### In SANDBOX APP SETTINGS
- To fill this part, go to your module configuration page to see the urls to implement


## III) Module options payments

#### Classic PayPal payment
![alt classic paypal payment](https://github.com/thelia-modules/Paypal/blob/master/images/payment_classic.png?raw=true)
- This method will redirect to the PayPal platform to proceed payment

#### InContext Classic PayPal payment
![alt classic paypal payment](https://github.com/thelia-modules/Paypal/blob/master/images/payment_classic_incontext.png?raw=true)
- This method will allow the customer to pay from a PayPal inContext popup directly from your website (no redirection to the PayPal plateform)

#### Credit card
![alt classic paypal payment](https://github.com/thelia-modules/Paypal/blob/master/images/payment_credit_card.png?raw=true)
- This method allow the customer to pay directly by a credit card without a PayPal account. 'The merchant must have a Pro PayPal account UK and the website must be in HTTPS'

#### Recursive payment
![alt classic paypal payment](https://github.com/thelia-modules/Paypal/blob/master/images/payment_recursive.png?raw=true)
- This method use the 'PayPal AGRREMENTS' and allow you to use recursive payments on your website. If you want to log all PayPal actions, you need to configure the PayPal webhooks and to have a wabsite in HTTPS
- The order is paid once the buyer approved the payment and PayPal confirmed the subscription is active, on the plan and at the prices the shop created for this order. PayPal then collects one cycle after the other: the shop is not told about a later cycle that fails, to be followed from the PayPal dashboard. A subscription that does not pay its order is written to the log.

#### Express checkout
![alt classic paypal payment](https://github.com/thelia-modules/Paypal/blob/master/images/payment_express_checkout.png?raw=true)
- This method allow the customer to proceed the payment directly from the cart from a PayPal inContext popup.

#### Authorize first, capture from Thelia

Requires Thelia 3.4. With "Capture of the payment" set to "Authorize first, capture from the order page", the PayPal
order is created with the `AUTHORIZE` intent: once the buyer approves it, PayPal holds the amount and the order waits
for its capture.

- The authorization is written to the payment journal of the order, which moves to "Awaiting capture".
- The capture, in full or in part, is made from the payment card of the order page (right "Order payment capture") or
  with Thelia's admin API (`POST /api/admin/orders/{orderId}/capture`). The module asks PayPal's Payments API
  (`POST /v2/payments/authorizations/{id}/capture`, `final_capture: false`, so the rest stays open for a later
  capture). Cancelling the order voids what the authorization still holds.
- PayPal's refusal of a capture is shown to the merchant and written to the journal; the refusal of a void (asked when
  the order is cancelled) is written to the journal and logged. A call PayPal did not answer, or answered in words the
  module cannot read, leaves the movement pending.
- An order already paid or authorized is neither paid again nor authorized a second time, and an authorization in
  another currency than the order's is refused; one of another amount is written as PayPal holds it, and logged.
- What a partial capture leaves on the authorization stays held until it is captured, or until the order is cancelled,
  which releases it: Thelia offers no separate release of the rest yet.
- Every call carries a `PayPal-Request-Id`, so a retried capture is never taken twice; the authorization's names the
  PayPal order too, so that a buyer who pays again is not answered with the first order.
- An authorization PayPal granted that the journal could not write fails the checkout and is voided, so that paying
  again does not hold the amount twice; the log names the Thelia order, the PayPal order and the authorization, and
  says when the void failed too, for the merchant to void it from the PayPal dashboard.
- A PayPal order is authorized or captured as it was created, whatever the capture mode became during the checkout:
  the intent is kept in the buyer's session, so a checkout given up on leaves nothing behind.

PayPal keeps an authorization valid for a limited time (see its documentation): capture before it expires. The
webhook does not report expirations, captures PayPal leaves `PENDING` (under review), or captures made from the PayPal
dashboard yet: such a line stays pending in the journal, and holds what it asked for, until the merchant records the
outcome read in the PayPal dashboard from the payment card of the order page (same right as the capture).

Only the Twig back office shows the capture mode: saving the configuration from the Smarty one keeps the mode chosen.

With "Take the payment at once" (the default), the order is still paid at once; an order already paid or cancelled is no
longer paid again.
