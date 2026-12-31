# Complete plugin guide

[Español](guia.es.md) · **English** · [Português](guia.pt-BR.md)

Documented version: 0.1.3. Last updated: December 31, 2026.

## 1. Summary

This plugin takes card payments in WooCommerce stores in Argentina through [Payway](https://documentacion-ventasonline.payway.com.ar) (formerly Decidir). It is designed to work with [Antifraude ClearSale para WooCommerce](https://github.com/Pablovildo/clearsale-woocommerce): it gives that plugin all the card data the fraud analysis needs.

**Status:** ready for a technical team to validate. **It must not be used in production yet**, because the tests in [section 10](#10-what-is-tested-and-what-is-missing) are missing.

This is an independent project, written from scratch. It is not an official Payway or ClearSale product.

## 2. How it works

1. **The customer enters the card.** The number and the security code go straight from the browser to Payway, which returns a single-use token.
2. **The store charges.** The server sends the token, the amount and the installments to Payway with the private key.
3. **Payway replies.** The plugin saves the result, requests the confirmed card data, and only then marks the order as paid.
4. **ClearSale receives the order** with the complete card data, and the personal data is deleted from the store.

### One or two steps

Payway configures each merchant in one of these modes. The plugin recognizes it from the response: there is nothing to choose.

| Mode | On payment | With ClearSale |
|---|---|---|
| One step | The card is charged. The order changes to "Processing" | The analysis happens after the charge. If it is rejected, the merchant decides whether to refund |
| Two steps | The payment is authorized but not charged. The order stays "On hold" | The analysis happens **before** the charge. If approved, it is charged; if rejected, it is voided |

**Recommendation:** ask Payway for the two-step mode. It avoids charging and refunding fraudulent purchases. Payway allows 15 calendar days to charge an authorization. Visa Débito does not support this mode.

### Protection against double charges

- Each attempt carries a unique reference. If Payway's response is lost, the plugin looks for the payment by that reference instead of charging again.
- If the result is unknown, the order stays "On hold" and is checked automatically for about 40 hours: after 2 minutes the first time, then with longer waits. The customer sees that the payment is being confirmed.
- If Payway does not know the payment after three checks, the order changes to "Failed" and the customer can try again.
- A double click does not create two charges.
- If the order is cancelled while the payment is in doubt and an authorization appears later, it is voided. If a charge appears, the order returns to "Processing" with an **ATENCIÓN** (attention) note: prepare the order or return the money.
- If the customer also pays with another method at the same time, the order keeps that other payment. A Payway authorization is voided automatically; a charge is reported with an **ATENCIÓN** note so you can refund it in Payway's panel.
- While the payment is unconfirmed, the order is not sent to ClearSale. A ClearSale approval does not mark an order without a payment as paid.
- If the scheduled task is interrupted or the plugin was inactive, a daily review resumes the checks, and also any pending charges and voids.

## 3. Requirements

- WordPress 6.5, WooCommerce 8.2 and PHP 7.4, or later versions.
- A store in Argentine pesos (ARS), with HTTPS in production.
- A Payway public key and private key for each environment. soporte@payway.com.ar provides them.
- A working WP-Cron, to confirm payments without a response and to retry failed charges or voids.
- For the fraud analysis, Antifraude ClearSale para WooCommerce 0.7.2 or later. Update both plugins together.

It works with the classic checkout, the block-based checkout, the "Pay for order" page, and HPOS.

## 4. Installation

1. Upload the ZIP in **Plugins > Add New > Upload Plugin** and activate it.
2. Open **WooCommerce > Settings > Payments > Payway**.
3. Keep the test environment enabled and enter its keys. Saving checks the connection.
4. Fill in the plans of the cards you have enabled.
5. Enable the gateway and make a test purchase.

It can coexist with another Payway plugin: it uses its own identifier, `pwfw`. To avoid showing the same method twice, enable only one.

To build the ZIP from the repository, run `bin/build.sh`. The file is saved in `dist/`.

## 5. Settings

The settings screen is in Spanish. The translation is in parentheses.

| Setting | Use |
|---|---|
| Activar (Enable) | Shows the gateway in the store |
| Título y Descripción (Title and Description) | Texts the customer sees |
| Ambiente (Environment) | Test or production. A payment is always refunded in the environment where it was charged |
| Claves (Keys) | Public and private keys for each environment. The private key is never shown after it is saved, not even in the WooCommerce API |
| Nombre en el resumen (Statement name) | Up to 25 characters, for the card statement |
| Tarjetas y cuotas (Cards and installments) | Plans for each card |
| ClearSale | In two steps, charges on approval and voids on rejection. The screen warns if something is not configured |
| Cybersource | Asks Payway not to use Cybersource. Only needed if payments are rejected with `cybersource_error` |

The keys can also be defined in `wp-config.php`, which is safer:

```php
define( 'PWFW_PUBLIC_KEY_LIVE', '…' );
define( 'PWFW_PRIVATE_KEY_LIVE', '…' );
define( 'PWFW_PUBLIC_KEY_TEST', '…' );
define( 'PWFW_PRIVATE_KEY_TEST', '…' );
```

### Installment plans

Each plan is written `installments=code:rate`. The code and the rate are optional.

| Text | What it offers |
|---|---|
| `1` | One payment |
| `1, 3, 6` | 1, 3 and 6 installments with no surcharge |
| `1, 6:1.15` | 1 payment, or 6 installments with a 15% surcharge |
| `3=13` | 3 installments, reported to Payway with plan code 13 |
| Empty | The card is not offered |

- The surcharge is added to the order as "Costo de financiación" (financing cost), without taxes. Ask your accountant whether taxes apply.
- If the customer switches to another payment method, the surcharge is removed from the order.
- Payway and ClearSale receive the same total that the order shows.
- Debit and prepaid cards only accept 1 installment.
- The merchant is responsible for disclosing the total financial cost required by Argentine regulations. The plugin shows the installment and the total, not the CFT.

## 6. Use with ClearSale

1. Install and configure Antifraude ClearSale para WooCommerce.
2. In its settings, choose **Payway (pwfw)** in "Medios de pago a analizar" (Payment methods to analyze).
3. If you operate in two steps, add **En espera** (On hold) in "Estados que inician el análisis" (Statuses that start the analysis).
4. Turn off passive mode when you want decisions to be applied. In passive mode, authorizations are charged or voided by hand.

### Data ClearSale receives

| Data | ClearSale field | Source |
|---|---|---|
| First 6 digits (BIN) | `CardBin` | Payway |
| Last 4 digits | `CardEndNumber` | Payway |
| Cardholder | `CardHolderName` | Payway |
| Cardholder's DNI | `LegalDocument` | Payway |
| Expiration date | `CardExpirationDate` | Form |
| Brand | `CardType` | Chosen card, validated by Payway |
| Installments | `QtyInstallments` | Chosen plan |
| Ticket | `Nsu` | Payway |
| Payment ID | `TRANSACTION_ID` | Payway |
| Amount with surcharge | `Amount`, `TotalOrder` | Order |

"Payway" means the data is requested from Payway after the payment: what the browser sent is not trusted. If that request fails, the form data is used.

If a custom field for the buyer's document is configured in ClearSale, it takes priority over the cardholder's DNI.

## 7. Daily operation

| Task | How to do it |
|---|---|
| Refund all or part | The order's **Refund** button |
| Charge an authorization | The action "Payway: cobrar la autorización", or change the order to "Processing" or "Completed" |
| Void an authorization | The action "Payway: anular la autorización y cancelar", or cancel the order |
| Find out about an unconfirmed payment | The action "Payway: consultar el pago" |

- The current order total is charged. Payway can reject an amount outside the range configured for the merchant.
- If it cannot be charged, the order goes back to "On hold" and the reason is saved in the notes. When the order status or the ClearSale decision calls for the charge or the void, it is retried automatically for about 40 hours. If that fails too, an **ATENCIÓN** (attention) note asks you to check it in the Payway panel.
- Cancelling an order that was already charged does **not** return the money: use **Refund**.
- A ClearSale decision does not charge an order that was already cancelled, failed or refunded. If someone changed the status first, a note says that the authorization has been neither charged nor voided.
- If the order is cancelled while Payway is charging the authorization, the charge may still go through. The order changes to "Processing" with an **ATENCIÓN** (attention) note: prepare it or return the money.
- If you turn "charge on approval" back on after having it off, the daily review charges the active authorizations that ClearSale approved in the meantime.
- If Payway rejects a refund or a void, it is not recorded as done and the reason is shown. When you cancel an authorized order, check the note: if the void failed, the authorization stays active until a retry voids it. You can also use the void action or the Payway panel.
- If Payway does not confirm a refund, check the payment in its panel before repeating it. When you repeat it, the plugin compares the balance with Payway: if it was already done, it only records it; if the amounts do not match, it refunds nothing.

## 8. Security and privacy

- The full number and the security code never reach the store. The fields have no name, so WooCommerce cannot send or save them.
- The token is not saved.
- The cardholder, DNI and expiration date are saved only if ClearSale analyzes the gateway. They are deleted when ClearSale receives the order, or if the payment fails, is cancelled or is refunded; if the order is abandoned, after seven days. Also when the plugin is uninstalled.
- The order keeps the BIN, last 4 digits, brand, installments, ticket and IDs as history.
- The logs (**WooCommerce > Status > Logs**, source `payway`) contain no personal data, card data or keys.
- The WooCommerce REST API and its webhooks do not include the cardholder, DNI or expiration date. Saving the settings through the API without a private key keeps the existing one.
- The form is on the store's page, so the merchant still has PCI DSS obligations. Confirm with Payway which questionnaire applies.
- Mention Payway and ClearSale in the privacy policy.

## 9. Common problems

| Symptom | Likely cause |
|---|---|
| The gateway does not appear | Keys or plans are missing, the currency is not ARS, or production has no HTTPS |
| "No pudimos conectar con Payway" in the form | Wrong public key, no connection, or a content security policy (CSP) that blocks Payway |
| "El número no corresponde a la tarjeta elegida" | The customer chose credit with a debit card, or the other way around |
| Rejection with `cybersource_error` | The merchant has Cybersource enabled: use the "Cybersource" setting or ask Payway to disable it |
| Order "On hold" and not charged | Two-step merchant, or unconfirmed payment. Check the "Payway" block in the order |
| ClearSale does not receive the order | Check the notice in the "ClearSale" setting |

If you use a CSP, allow in `connect-src`: `https://ventasonline.payway.com.ar` and, for tests, `https://developers.decidir.com`.

## 10. What is tested and what is missing

| Test | Result |
|---|---|
| Purchase in Payway's real test environment, classic page, one step, 6 installments with surcharge | Correct |
| Real test purchase in "Pay for order" and in blocks, two steps | Correct |
| Charging and voiding authorizations, partial and total refunds in Payway | Correct |
| Sending those orders to the real ClearSale sandbox | Accepted with all the data in the table above |
| No request from the browser to the store contains the number or the code | Checked on all three pages |
| Rejections, lost responses, double click and interruptions, with simulated responses | Correct |
| WordPress 7.2 with WooCommerce 11.4 (with and without HPOS) and WordPress 6.5 with WooCommerce 8.2 (the latter with version 0.1.0) | Correct, with PHP 8.3 |

Two clarifications about those purchases:

- Payway blocks automated browsers. In the test, an intermediary program made the token request with the exact form data. It still has to be repeated by hand in a regular browser.
- ClearSale's final decision was simulated: its sandbox replied "received".

Missing before production:

- [ ] Manual purchase with a computer browser and a phone browser.
- [ ] Purchase with the merchant's own test keys.
- [ ] Real card rejection: Payway's test environment approves everything.
- [ ] ClearSale decision received by webhook.
- [ ] First low-value purchase in production, with its refund.
- [ ] Each card and plan that will be offered, including plan codes.
- [ ] PHP 7.4.

## 11. Limitations

- **3D Secure:** not included. Payway's public documentation explains how to start it, but the second step is not available with the public test keys. Adding it requires keys from a merchant with 3DS enabled.
- **Cybersource:** its data is not sent. ClearSale does the analysis. The data can be added with the `pwfw_payment_request` filter.
- **Not included:** saved cards, subscriptions, cash payments, payment links, split payments or other currencies.
- **No notifications from Payway:** its documentation does not offer a webhook. A refund made in Payway's panel is not reflected in WooCommerce.
- **Two cards in one purchase:** not supported.

## 12. Contract for other plugins

The data is read from the order with WooCommerce functions (`$order->get_meta()`), compatible with HPOS. It is already saved when the order changes status.

| Metadata | Content |
|---|---|
| `_pwfw_payment` | `id`, `state` (`captured`, `authorized` or `voided`), `mode`, `reference`, `cents`, `refunded`, `returned`, `method_id`, `brand`, `bin`, `last4`, `installments`, `rate`, `ticket`, `authorization`, `time` |
| `_pwfw_card` | `holder`, `document`, `expiry` (MM/YYYY). Temporary |
| `_pwfw_pending` | Open attempt. It is deleted once the order finishes changing status |

| Filter | Use |
|---|---|
| `pwfw_payment_request` | Complete the payment before sending it to Payway |
| `pwfw_cards` | Change cards and plans |
| `pwfw_keep_card_data` | Save the cardholder, DNI and expiration date even if ClearSale is not active |

With the ClearSale plugin it uses that plugin's extension points: `csfw_payment_data`, `csfw_legal_document`, `csfw_order_submitted` and `csfw_status_received`.

## 13. Code structure

| File | Function |
|---|---|
| `src/Gateway.php` | Gateway, settings and form validation |
| `src/Blocks.php` | Block-based checkout |
| `src/Payments.php` | Charge, confirm, capture, void and refund |
| `src/Api.php`, `src/ApiException.php` | Payway API client |
| `src/Cards.php` | Payment methods and plans |
| `src/CardData.php` | Temporary cardholder data |
| `src/ClearSale.php` | ClearSale integration |
| `src/Messages.php` | Rejection messages |
| `src/OrderAdmin.php` | Order block and actions |
| `assets/` | Card form |
| `tests/integration.php` | Automated tests |

```bash
WP_PATH=/path/to/a/test/wordpress php tests/integration.php
```

Use a disposable site: the test creates orders and changes the settings.
