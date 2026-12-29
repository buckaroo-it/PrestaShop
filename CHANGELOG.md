# Changelog

All notable changes to the Buckaroo PrestaShop module are documented in this file.

## Unreleased

### Added
- BTI-2371 Support for PrestaShop 9.2.2 on PHP 8.4 and 8.5; both are now part of the automated checks. On PrestaShop 9, update to 9.2.2 or later. If debug mode was ever enabled on a shop that is reachable from the internet, follow the PrestaShop 9.2.2 release notes and also generate a new Secret key in the Buckaroo Plaza and enter it in the module configuration.
- Support for JSON push messages (#267). Pushes sent as JSON are validated with the HMAC Authorization header and handled like form pushes: payments, refunds, gift card partial payments, Klarna reservations and iDIN.
- Log level setting under Settings > Logging (Error, Warning, Info, Debug; default Warning) (#269). The Buckaroo logs only contain entries at or above the chosen level. New installations and upgraded shops start at Warning (upgrade script 5.5.0).

### Improved
- BTI-1721 After a payment, the order confirmation and the restored cart are shown in the browser session that started the payment. When the customer returns in another browser or session, or opens the return page again, the payment is still handled and a general message is shown.
- BTI-2009 The Merchant name setting is removed from the Google Pay configuration, as in the other Buckaroo plugins. The Google Pay sheet shows the shop name (`PS_SHOP_NAME`). A merchant name stored by an earlier version is removed by the 5.5.0 upgrade and when the Google Pay settings are saved.
- BTI-1724 The Buckaroo back-office actions follow the employee profile permissions (Team > Permissions). The Buckaroo configuration uses the "Buckaroo Payments > Configure" tab: view for the country, card, giftcard and ordering lists, edit for settings, credentials, payment methods and their configuration and for changes. The Buckaroo refund, the payment fee refund option and the Klarna reservation actions need edit access to Orders. The Buckaroo refund button refunds only orders placed with Buckaroo and only their Buckaroo transactions, and shows an error when Buckaroo refunds are turned off in the settings.
- BTI-1720 Each push notification changes an order once, also when Buckaroo sends it again or when it arrives together with the customer return (new table `bk_push_claim`). Order state changes follow fixed rules: the customer return only completes an order that is awaiting payment, a cancelled or failed order is only set to paid by a successful payment push, and refund pushes only change orders that were paid. Refund push notifications are sent to the module's push URL; refund pushes of earlier refunds that still reach the customer return page are handled as refunds there and never complete an order. A failed refund push no longer changes the order, and a refund is booked as a negative payment once. Refund records have a unique transaction key; the 5.5.0 upgrade merges existing duplicate refund records first.
- BTI-1718 A paid push, customer return or payment response is reconciled with the order currency and total (with or without a payment fee, a cart split over carriers, or the rest after giftcards) before it changes the order state or books a payment; when it differs, the order is left as it is and a private order message names the transaction. A pending giftcard counts with the amount its confirmation paid, at most the amount requested. Order payment totals count payments in the order currency only. A giftcard paid in another currency than the cart no longer counts towards it; the customer is asked to switch back to that currency to complete the order, and checkout shows that notice instead of the giftcard amounts. A payment request without a payment fee for an existing order is stored as a 0.00 fee row; the payment fee of an order is its newest non-zero fee.
- BTI-2264 Push notifications and customer returns read their fields as Buckaroo signed them, and the customer return confirms only the order its invoice refers to.
- Routine push, return and request flow entries ("Request start", "Response start", "Return start", "Parse response", validation results, redirects) are logged at Debug. Errors stay at Error, payment status changes and order creation stay at Info, and a rejected push or response signature is logged as a Warning.
- BTI-1725 Buckaroo log entries are more compact: they hold identifiers (cart, order, invoice, transaction) and status values, and objects and exceptions are written as a short summary instead of in full. Daily log files are kept for 30 days and a log file stops growing at 10 MB; the 5.5.0 upgrade removes the daily files that are older.

### Fixed
- BTI-2371 The payment fee and its tax are rounded the same way on every PHP version. On PHP 8.4 and later an amount that falls exactly on half a cent (for example 6% tax on a 2.75 fee) was rounded down instead of up.
- BTI-1718 Buckaroo notes about a paid amount or currency that differs from the order, and the notes of an order created after payment, are shown in the messages of the order page as private messages. An order created after payment whose paid amount differs from the order total stays awaiting payment instead of moving to "Payment error", and a later paid push or customer return of that payment with the order total marks it paid.
- BTI-2268 When the push and the customer return of one payment arrive at the same time (#384), the order is marked paid once and the payment is booked once, with one invoice that holds all products. The push, the customer return and the payment response book a payment only while they hold the order lock, and a Buckaroo transaction key is booked on one order payment only. This applies to every payment method, with the order created before or after the payment.
- Payment service errors (template and JSON decode errors) and refund push fallback failures were written as Info entries; they are logged as Errors now, so they also appear at the default Warning level.

## v5.4.0

### Added
- BTI-1828 Apple Pay express button on the product, cart and checkout pages. The customer pays the selected product and quantity (product page) or the whole cart in the native Apple Pay sheet, chooses the shipping address and carrier there, and the shop calculates the carriers and the total for that address. Guests and logged-in customers are supported: the customer (a guest account for guests), the addresses and the order are created from the Apple Pay data, and the payment is sent to Buckaroo with the Apple Pay token. The authorized amount must match the PrestaShop order total, including shipping, taxes and the payment fee. New Apple Pay settings: "Show the express button on" (product, cart and checkout page; clear all options to hide the button), "List as payment method in checkout", GUID, button style and button type, with a live button preview. The button is shown only when Apple Pay is enabled, the GUID is filled in and the device and browser support Apple Pay. The Apple Pay domain association file is placed in `/.well-known/` on installation, on upgrade and when the Apple Pay settings are saved (an existing file of another provider is never replaced).
- BTI-1829 Google Pay express button on the product, cart and checkout pages, with the same placement settings as Apple Pay. The customer pays the selected product and quantity (product page) or the whole cart in the Google Pay sheet and chooses the shipping address and carrier there; the shop calculates the carriers and total for that address, creates the customer (or uses the signed-in one), the addresses and the order, and pays Buckaroo with the Google Pay token. New Google Pay settings: show the express button on (product, cart, checkout), list as payment method in checkout, button style (black, white) and button type (default "Pay with"), with a live preview; the Gateway Merchant ID is required, the Google Merchant ID only in live mode. The Apple Pay and Google Pay express buttons share their server side, and the Apple Pay button now also reads the product price on Hummingbird product pages.
- BTI-1830 PayPal express button on the product, cart and checkout pages, with the same placement settings as Apple Pay and Google Pay. The customer pays the selected product and quantity (product page) or the whole cart with PayPal and chooses the shipping address and carrier in PayPal; the shop calculates the carriers and the total for that address and updates the PayPal order. After the customer approved the payment, the customer (a guest account for guests, or the signed-in customer), the addresses and the order are created from the PayPal data, and Buckaroo is paid with the PayPal order ID. New PayPal settings: show the express button on (product, cart, checkout; nothing is selected after upgrading), merchant ID (required for live payments), sandbox merchant ID (optional, test mode), button style (gold, blue, silver, white, black), button type (plain, checkout, buy now, pay with) and a rounded button shape, with a live preview. PayPal stays available as a checkout payment method.
- BTI-1830 PayPal seller protection is enabled by default, on new installations and when upgrading, and also applies to PayPal express payments, with the shipping address the customer chose in PayPal.
- BTI-2018 The order is created only after a successful payment (#337) for iDEAL, Wero, Bancontact, cards, PayPal, Apple Pay, Google Pay, Click to Pay, PayByBank, EPS, Przelewy24, Trustly, Belfius, KBC, Alipay, WeChat Pay, BLIK, TWINT, Swish and Bizum. The payment is sent to Buckaroo with its own attempt reference (`BK<id>_<cart id>`) and tracked in the new `bk_payment_attempt` table. The order is created by the first verified successful push, customer return or direct payment response; a lock per cart prevents duplicate orders when they arrive together or are repeated. A cancelled or failed payment leaves no order, keeps the cart and does not reduce stock; the order confirmation is sent once the payment is confirmed. A pending payment shows a page that waits for the confirmation. When the paid amount no longer matches the cart (changed during the payment), the order is created on "Payment error" with a note, and a second payment for the same cart is reported on the order instead of being booked. Bank transfer, SEPA direct debit, PayPerEmail, Multibanco, MB WAY, pay later methods, giftcards (also a remainder after a giftcard) and iDIN keep creating the order first.
- BTI-1685 Added an option to hold the order confirmation email until the Buckaroo order is paid. The payment status email is still sent. Existing shops keep the current behavior until the option is enabled.

### Improved
- BTI-1040 Prepared the module for the PrestaShop Addons Marketplace (details under BTI-1730 to BTI-1735 below).
- BTI-1916 The module version is declared as a string literal and the module name is a stable "Buckaroo Payments" (PrestaShop Validator "Requirements" findings, #306). The version is shown on the configuration page instead, and the response-specific payment label no longer overwrites the module name.
- BTI-1916 Replaced static Context lookups with the context PrestaShop injects into the module, controllers and services (via the prestashop.adapter.legacy.context service, with a backward compatible fallback to the module instance).
- BTI-1916 Templates follow the PrestaShop Validator output guidelines, and payment fee and gift card amounts are formatted with the shop locale and order currency.
- BTI-1916 Every shipped directory carries an index.php, all first-party PHP files carry the PrestaShop execution guard and the generated JavaScript bundles carry the license header (PrestaShop Validator "Structure" and "Licenses" findings).
- BTI-1916 The release ZIP is now produced with git archive and validated automatically before it is attached to a release. Development files (tests, dev tooling, CI configuration, dotfiles) are no longer shipped.
- BTI-1916 Added PHPStan (PrestaShop 1.7.8, 8 and 9), a multi-version PHPUnit run and package checks to the pull request pipeline, plus a release checklist (RELEASE.md) that requires an official validator run.
- BTI-1931 The Composer vendor directory is no longer committed. The release ZIP is built by installing the dependencies pinned in composer.lock (with `composer install --no-dev --classmap-authoritative`) into the exported tree, so the shipped packages always match the lock file. A git clone now needs `composer install --no-dev` before the module works; merchants must install the buckaroo3.zip release asset, not the GitHub "Source code" archive.
- BTI-1735 The minimum PrestaShop version is 1.7.8, the first release that runs on PHP 7.4, which the module requires. The payment fee mode and frontend label are stored under the prefixed `BUCKAROO_PAYMENT_FEE_MODE` and `BUCKAROO_PAYMENT_FEE_FRONTEND_LABEL` keys (the upgrade copies the existing values and removes the old keys, uninstall removes both), the 3.3.8 upgrade step no longer alters the core customer and product tables or installs a Product override, and an unknown payment method now raises a dedicated `PaymentMethodNotFoundException`.
- BTI-1730 The release ZIP no longer ships README files, the PrestaShop 1.4 `logo.gif` (the order state icon moved to `views/img/order-state.gif`) or dotfiles from Composer packages; the package validator fails on any hidden file other than `.htaccess`.
- BTI-1731 Added `index.php` and `.htaccess` files and the PrestaShop execution guard where the PrestaShop Marketplace guidelines require them, including the bundled `vendor/` tree.
- BTI-1734 The release build prefixes every third-party namespace in `vendor/` (Guzzle, Monolog, PSR, Ramsey, brick/math, composer/ca-bundle) with `Buckaroo\PrestaShop\Vendor` using php-scoper, so the module always runs the dependency versions it ships instead of the ones PrestaShop loads first. The module's own namespaces and the Buckaroo SDK keep their names; the package validator fails on any unprefixed third-party class.
- BTI-1732 Request data is read through the PrestaShop `Tools` API, and the unused legacy bank list was removed from the iDIN template.
- The PHP code is formatted with PHP CS Fixer using the PrestaShop coding standard (the ruleset behind the validator's "Standards" section). The fixer is a dev dependency with `composer cs-check` / `composer cs-fix` scripts, and the check runs on every pull request.
- BTI-1925 Cleaned up the PrestaShop Validator "Compatibility" (static analysis) findings and aligned the CI static analysis settings with the validator.
- BTI-1717 Payment method availability rules (country, order amount, currency and similar settings) are also checked when the order is created. iDIN is required as soon as any product in the cart requires it.
- BTI-1716 Each payment uses the live or test mode of the payment method the shopper chose, including PayByBank payments sent as iDEAL for ING on mobile.
- BTI-1716 Improved handling of test and live mode payment responses.
- BTI-1715 Improved order status handling for payments that are not yet final.
- BTI-1714 Improved iDIN verification handling. iDIN pushes are now answered with 200 instead of 503. Verifications started before the upgrade must be repeated.
- BTI-1733 Buckaroo log files are now stored in `var/logs/buckaroo3/` under the shop root. The upgrade moves existing log files to the new location, and the Buckaroo log page in the back office reads from there.
- BTI-1727 The module no longer changes the shop's cookie SameSite setting on installation and upgrade.
- BTI-1926 Updated the bundled Guzzle HTTP client packages used by the Buckaroo SDK.

### Fixed
- BTI-1717 Starting a payment or applying a gift card failed on PrestaShop 1.7.8 and 8 ("non-existent service buckaroo.config.api.payment.service"): the front controllers now resolve the payment service from the module container.
- BTI-1717 A payment method whose Countries setting was cleared is offered for all countries again, as the setting describes (it was hidden for every country).
- BTI-1717 The iDIN age verification can be started on themes without the classic checkout markup (such as Hummingbird): the iDIN bank choice is a regular payment option form submitted by Place Order. After the verification the customer returns to the payment step with the result stored, instead of an "order could not be loaded" error.
- BTI-1717 The selected countries in the payment method settings show the country name instead of "countries.<name>".
- BTI-1916 The admin controllers (refund, Klarna reservation and the configuration API) no longer extend the deprecated FrameworkBundleAdminController; they extend Symfony's AbstractController, which exists on PrestaShop 1.7.8, 8 and 9. The refund and Klarna controllers are now wired as service subscribers, which fixes flash messages that failed on PrestaShop 1.7.8 and 8, and the container fallback boots FrontKernel on PrestaShop 9 where AppKernel is abstract.
- BTI-1629 The Klarna cancel history shows the correct date, and the reservation actions are hidden once the order is shipped.
- BTI-2051 The checkout total no longer differs by 1 cent from the order total when a payment fee is set; checkout and order use the same payment fee calculation.
- BTI-2052 A refund amount above the maximum refundable amount now shows a warning instead of refunding the full order.
- BTI-2053 The payment fee line is shown on the checkout and order confirmation page with the Hummingbird theme.
- BTI-2005 The order confirmation email no longer shows the payment fee rows when no payment fee applies.
- BTI-2035 Card, gift card and bank logos are shown at full size in the Cards, GiftCard and PayByBank selection with the Hummingbird theme.
- BTI-2036 The extra check mark next to the Riverty and In3 terms and conditions checkbox is no longer shown with the Hummingbird theme.
- BTI-2037 The Riverty date of birth year field is wide enough to show the full year.
- BTI-2039 The express checkout buttons are placed and spaced as one group with the Hummingbird theme.

## v5.3.0

### Added
- BTI-1209 Added support for PrestaShop 9.2.0.
- BTI-1102 Added Klarna (MoR) as a new payment method.
- BTI-1519 Implemented Click to Pay as a new payment method.
- BTI-99 Added the option to display gift cards inline.
- BTI-1061 The transaction key is now displayed for SEPA, Bank Transfer and PayPerEmail orders before the payment is marked as Paid.
- BTI-1623 Added allowed payment methods for gift card partial payments.

### Improved
- BTI-1188 Updated the iDIN logo to the co-branded iDIN | itsme logo.
- BTI-1438 Updated outdated payment method logos.
- BTI-1439 Updated the colours and logo to the new Buckaroo branding.
- BTI-1512 Removed the global test/live setting; the mode configured per payment method is now the single source of truth.
- BTI-1618 Refund pushes now require a valid signature, and validation in the return controller has been tightened.
- BTI-1587 Updated the Buckaroo PHP SDK to v1.24.5.

### Removed
- BTI-1048 Removed the "Payment fee incl. VAT" setting from the PayByBank payment method configuration.
- BTI-1342 Removed GoSettle as a payment method, as it is deprecated.
- BTI-1437 Removed the Payconiq payment method.
- BTI-1436 Removed the optional gender/salutation field for Klarna (MoR).
- BTI-1434 Removed obsolete Billink fields following the move to Billink One.

### Fixed
- BTI-1115 Fixed an invalid service name error and double stock mutation for credit card payments on PrestaShop 9.1.4.
- BTI-908 Fixed refunds for Fashioncheque orders failing due to an unhandled Buckaroo SDK exception.
- BTI-1199 Fixed payment logos not loading when the shop is installed in a subdirectory (#271).
- BTI-1502 Fixed an unexpected configuration error when refunding a SEPA Direct Debit order from the Back Office.
- BTI-885 Fixed payment fees not being refundable via PrestaShop's native refund functionality.

## v5.2.0

### Added
- BTI-605 Add support for Google Pay as a payment method.

### Improved
- BTI-101 Improve order state management logic.
- BTI-644 Remove API version setting for In3 payment method (enforce V3 API).
- BTI-645 Hide phone number field for In3/Riverty transactions when already provided in the address.
- BTI-867 Limit loading of JavaScript files to required PrestaShop pages.
- BTI-866 Reduce excessive logging introduced in v5.1.0.

### Fixed
- BTI-146 Fix issue where refunds initiated from Buckaroo Plaza do not update correctly in PrestaShop 9.
- BTI-109 Fix incorrect gift card configuration label and limited Grouped option in PrestaShop.
- BTI-735 Fix Riverty birth date format and repair broken terms and conditions link.
- BTI-833 Fix refund handling inconsistencies and cart duplication after successful Buckaroo payment.
- BTI-890 Fix payment fee not included in checkout totals but showing after order confirmation.
- BTI-875 Fix translations for BNPL payment methods and remove unnecessary text.

## v5.1.0

### Changed
- BTI-100 Update iDEAL to the co-branded payment method name iDEAL | Wero.

## v5.0.0

### Added
- BP-5140 Add support for the Wero payment method.
- BP-5137 Add support for the Twint payment method.
- BP-5139 Add support for the Bizum payment method.
- BP-5138 Add support for the Swish payment method.
- BP-4522 Add compatibility with PrestaShop 9.
- BP-3688 Introduce support for percentage-based payment fees.

### Improved
- BP-5130 Enhance container service access for PrestaShop 9.0.1.
- BP-4528 Include customer email in gift card transactions to enable retrieval after refunds.
- BP-5131 Improve CSRF token handling compatibility.
- BP-5132 Refactor payment processing to improve error handling.
- BP-5134 Refactor controllers and admin methods to use dependency injection.

### Fixed
- BP-5180 Fix refunds sent to Buckaroo not marked as refunded in PrestaShop.
- BP-5187 Fix order status not updating in admin after a partial refund.
- BP-5146 Fix duplicate payment fee and fee tax lines when switching payment methods.
- BP-5183 Fix error opening product details in PrestaShop 9 caused by BuckarooIdinTabType.
- BP-5145 Fix decimal values not being accepted for payment fees.
- BP-5148 Fix Buckaroo menu item overlapping PrestaShop 9 admin sidebar.
- BP-5210 Fix gift card refund error.
- BP-5147 Fix order totals showing lower than actual amount when using percentage-based payment fees.

## v4.5.0

- BP-3854 Add support for PrestaShop 8.2.0 and 8.2.1.
- BP-4235 Use new payment method logos for PayPerEmail, Transfer, and Giftcard.
- BP-4248 Rebrand Knaken Settle to goSettle.
- BP-4353 Update PHP SDK version used as a base for the plugin.
- BP-4256 Remove iDEAL show issuers option(s).
- BP-3783 Remove Giropay (discontinued).
- BP-4544 Rebrand iDEAL In3 back to In3.
- BP-4566 Add support for Billink V2 API.
- BP-4235 Fix failed/rejected Card payment redirect to payment selection when possible.

## v4.4.0

- BP-3743 Add support for PrestaShop 8.1.7.
- BP-3602 Add payment method Blik.
- BP-3758 Add Blik configs into the upgrade file.
- BP-3636 Add option to enable/disable automatic refunds via Buckaroo Plaza.
- BP-3672 Rename payment method Riverty/Afterpay to Riverty.
- BP-3713 Update payment method logo from Riverty/Afterpay to Riverty.
- BP-3691 Security enhancement for Axios requests.
- BP-3744 Fix missing translation for Riverty min/max order amount when using combined B2C/B2B.

## v4.3.0

- Add support for PrestaShop 8.1.6.
- BP-3506 Fix API stopped working error 2006.
- BP-3431 Fix prevention of transaction requests without selecting an issuer.
- BP-3480 Fix follow-redirects Proxy-Authorization header kept across hosts.
- BP-3509 Fix status changed from in backorder not paid to paid with backorders.
- BP-3482 Fix payment fee not visible in some places.
- BP-3520 Fix PrestaShop language support.
- BP-3512 Remove logo selection for In3 and iDEAL In3.
- BP-3503 Remove payment method Tinka.

## v4.2.0

- BP-3432 Add support for PrestaShop 8.1.4.
- BP-3439 Add product image URLs for Riverty/AfterPay invoices.
- BP-3464 Add payment method Knaken Settle.
- BP-3456 Update payment method logos.
- BP-3455 Remove button display type setting for cards.
- BP-3459 Remove old Mister Cash name references for Bancontact.
- BP-3431 Fix prevention of transaction requests without selecting an issuer.
- BP-3429 Fix new installation SQL errors caused by older MySQL versions.
- BP-3359 Fix Vite dev server option.
- BP-3419 Fix iDEAL without issuer not sending ContinueOnIncomplete (iDEAL 2.0 backward compatibility).
- BP-3410 Fix duplicate order when Buckaroo payment fails.
- BP-3478 Fix payment fee configuration causing error 500 for payment attempts (Klarna, Billink, Riverty).
- BP-3473 Fix status changed from in backorder not payed to payed instead of in backorder (paid).
- BP-3472 Fix inability to use decimals for payment fee settings.

## v4.1.1

- BP-3353 Enhanced security update.
- BP-3355 Fix Billink error: No recipient category found.

## v4.1.0

- Compatible from PrestaShop 1.7.x up to 8.1.2.
- BP-2985 Add payment method Multibanco.
- BP-3016 Add payment method MB WAY.
- BP-3091 Add financial warning setting for BNPL methods.
- BP-3108 Improve visuals for PayByBank, iDEAL, and CreditCards.
- BP-2995 and BP-3055 In3 V3 API improvements.
- BP-3028 Remove BIC/IBAN fields for Giropay.
- BP-3147 Add option to hide iDEAL issuer selection (iDEAL 2.0 preparation).
- BP-3131 Improve/refactor parts of the code.
- BP-3233 Update Revolut logos.
- BP-3264 Fix Klarna payment method name.
- BP-3271 Remove unsupported bank logos for Pay By Bank.
- BP-3275 Change Klarna payment flow.
- BP-3038 Fix Tinka frontend error.
- BP-3104 Fix payment methods visibility by specific countries.
- BP-3216 Fix modal CSS class overriding PrestaShop CSS settings.
- BP-3160 Fix Klarna transaction error: Configuration not found for Payment ID.
- BP-3241 Fix refunds for some payment methods from PrestaShop admin area.

## v4.0.1

- BP-3043 Fix issue creating products.

## v4.0.0

### Important
- This release introduced major code and design changes.
- Upgrade from older major versions was not supported; a clean installation was required.

### Added and Changed
- Compatible from PrestaShop 1.7.x up to 8.1.2.
- Plugin architecture and UI were fully refactored.
- Added direct refund initiation from PrestaShop admin to Buckaroo Plaza.
- Added payment method ordering by country.
- Added fixed and percentage payment fee configuration.
- Added min/max order amount display conditions for payment methods.
- Added support for PayPal Seller Protection.
- Updated iDEAL issuers (YourSafe, N26, Nationale Nederlanden).
- Added payment methods: Apple Pay, Alipay, Billink, EPS, In3 (V3 API), PayByBank, Payconiq, PayPerEmail, Przelewy24, Trustly, Tinka, WeChat Pay.
- Added card brands: Maestro, VISA Elektron, Carte Bancaire, Carte Bleue, Nexi, Dankort.
- Switched payment logos from PNG to SVG.
- Renamed Creditcards to Credit and debit card.
- Updated software header version reporting in Buckaroo requests.

### Fixed
- BP-1319 Fix empty cart on browser back with Klarna and PayPal.
- BP-2419 Fix SEPA payments.
- BP-2420 Fix redirect failures.
- BP-2476 Fix Riverty/AfterPay payment method.
- BP-2615 Fix Keep Cart Alive issues.
- BP-2577 Fix configuration page save behavior.
- BP-2741 Fix refund issue redirecting to internal server error 500.
- BP-2746 Fix partial refund issues.

## v3.4.0

- SQL error fix when no refund transaction is available.
- BP-1328 Fix wrong refund value when previous refund value was modified.
- BP-1327 Fix missing validation message for payment fields in checkout.
- BP-1321 Fix various UI problems.
- BP-1320 Add cookie SameSite switch.
- BP-1322 Fix refund message.
- BP-1354 Fix issues after installation.
- BP-1318 Fix warnings and notices during install and payment.
- BP-1232 Fix session issue with PrestaShop 1.7.8.2.
- BP-1233 Fix failed second request in partial refund flow.
- BP-1189 Update Sofort logo.
- Improve release archive packaging.
- Remove duplicate language setting.
- BP-1138 Fix reported errors and warnings.
- BP-1081 Fix payment fee not included in payment.
- BP-1092 Fix Klarna phone parameter problem.
- BP-1066 Fix order status not changing automatically.
- BP-987 Update SOAP certificate.

## v3.3.10

- BP-1041 Add translation for IDIN.
- BP-1033 Fix Klarna not working for a specific merchant.
- Fix icon path.
- Change icon size to 32x24.

## v3.3.9

- BP-820 Add payment method Belfius.
- BP-804 Add verification method iDIN (age verification).
- BP-919 Fix error notices in module settings.
- BP-908 Fix Buckaroo payments and refunds tab display issue.
- BP-909 Fix iDIN state not being remembered after successful identification.
- BP-920 Fix partial refund being impossible.
- BP-970 Add CreditCard brand PostePay.
- BP-965 Fix Plaza refunds not visible in PrestaShop.
- BP-941 Fix PayPal V2 cancellation returning to homepage.
- BP-948 Fix payment methods not working/visible.
