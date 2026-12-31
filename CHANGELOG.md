# Changelog

Alle nennenswerten Änderungen an diesem Paket.

Das Format orientiert sich an [Keep a Changelog](https://keepachangelog.com/de/1.1.0/),
die Versionierung an [Semantic Versioning](https://semver.org/lang/de/).

## [0.11.1] – 2026-12-31

### Added

- A warning on the start page and in `consho:check` for an extension to report: another system has not taken any changes
  for days.

## [0.11.0] – 2026-12-30

### Added

- Groundwork for connecting other systems, such as an inventory management or accounting software. The shop itself
  works as before; an extension that offers the interface uses these services:
  - `Order\Read\OrderReader` reads an order in full, with or without the customer's personal data.
  - `Catalog\Read\ProductReader` reads the products of a shop with variants, prices and titles in every language, and
    `Document\Read\DocumentReader` the documents with their amounts per tax rate as they were issued.
  - `Order\ExternalShipment` reports a shipment. It is refused for an order that is cancelled, anonymised, held by its
    status, with an undecided withdrawal, or unpaid where the payment method is paid before shipping.
  - `Order\OrderAddressLock` says which address fields of an order can still be changed, and why not;
    `Order\ExternalAddressChange` changes them and keeps a version of the order.
  - `Stock\ExternalStock` books a change or a count; what the shop sold since the count is taken into account.
  - `Customer\MemberEmailUpdate` and `Customer\MemberVatIdUpdate::change()` change the e-mail address and the VAT ID of
    a customer account with the same consequences as **Persönliche Daten**; `Customer\ExternalMember` reads and changes
    an account that has an order in the shop.
- The stock can be kept by another system. An extension says so through `Stock\StockLeaderInterface`; the stock field,
  the goods receipt of purchase lists and `consho:stock:book` are then locked and name that system. Purchases,
  cancellations and returns go on booking.
- Stock movements know the reason **external**, for bookings by another system.

### Fixed

- Two clicks on **Als versandt melden** at the same moment could report a delivery twice, with two mails, on a database that
  runs with MariaDB's default isolation level. The same went for resolving a refund made at the payment provider: two
  operators at once could both record it. The second request now sees what the first one did.
- The net price groups given for a verified VAT ID are no longer added if the customer changed the VAT ID while it was
  being checked.

## [0.10.0] – 2026-12-29

### Before updating

- Composer does not offer this version by itself if your `composer.json` asks for `^0.9`. Change the constraint of
  `webwerkwien/contao-consho-bundle` to `>=0.10 <1.0`, in the Contao Manager or in the file; later versions below 1.0
  then arrive without another change.
- Run the database update: new table `tl_consho_change`, new field `tl_consho_payment.payoutRetries`.

### Added

- **Change log.** The new table `tl_consho_change` records which order, which product and which article's stock has
  changed. It is the groundwork for connecting other systems, such as an inventory management or accounting
  software; nothing reads it yet. It holds no personal data and no figures, and a daily cron keeps it small.
  - For an **order**: every change of the order itself, its lines, documents, deliveries, payments and refunds,
    withdrawals and complaints, in the back end, in the shop or by a payment provider. Anonymising an order and
    noting an erasure request count as changes, too. An order imported from a previous shop is recorded, one
    replaced or rolled back as deleted. A withdrawal without an order is recorded once it is assigned to one.
  - For a **product**: every change of the product, its variants, prices, translations, shops and properties.
  - For the **stock**: purchases, cancellations, returns, bookings by hand, purchase lists and saving the product.
- An extension that writes orders, products or stock itself uses the service `Change\TrackedWrites` instead of the
  database connection. A change written past it works as before, but is missing from the change log.
- `PaymentRefund::$retries`: how often a refund the provider refused was sent again with **Erneut versuchen**; 0 the first time. A payment module whose provider keeps the answer to an idempotency key takes it into the key, so that the new request is not answered with the old refusal. Existing modules are not affected: the field is optional and defaults to 0.

### Changed

- A follow-up order of a subscription whose charge is still pending after 7 days is no longer put "on account" while the provider still clears the charge. Before it lapses, its pending charge is asked about once more, if the payment module can be asked (`PollingPaymentHandlerInterface`): still under way, the order waits for the next hourly run; paid, it is booked; refused, it goes "on account" as before. A provider that cannot be reached does not hold the order back. Modules that cannot be asked lapse after 7 days as before.
- Payments, deliveries and complaints can no longer be moved to another order with **Edit multiple**.

### Fixed

- A variant given another main product outside the mask, for example through Consho Connect, kept the prices and the stock assignment of its old one until it was saved again. `consho:price:rebuild` corrects such prices, saving the variant corrects its stock.
- A main product whose last variant was deleted or given to another product got its own stock back only with its next save. Until then it counted as sold out, or with a key pool was sold without a limit. Saving such a product once corrects it. A variant moved to a product without stock kept being listed under **Lagerstand** of the old one.
- Cancelling an order with several articles while someone buys the same ones could end one of the two with a deadlock: the purchase locks all its stock rows at once, the cancellation took them one after the other. It now does the same, and so do the goods returned with a withdrawal or a complaint.
- A payment the provider still holds back is no longer listed as an error in the system log: it is noted once, when the provider reports it, as a general entry. Asking the provider again every hour leaves no entry while nothing has changed.
- An erasure request emptied the notes, rejection reasons and defects of a customer's complaints, but their earlier versions kept the texts until the order was anonymised. The versions now go with the request. For a request made before, run it again for that customer.

## [0.9.26] – 2026-12-29

### Added

- **E-Mail berichtigen** in the list of orders: a mistyped address can be corrected at any time, also after the invoice — with prepayment the invoice is issued with the order, and until now it locked the address for good. The page asks for a reason, which goes into the system log with the user; the version of the order keeps the old address. All links to the order sent so far stop working, and the confirmation goes to the new address right away unless the box is unticked. Documents already issued and the customer account stay as they are. Needs the right to edit the order and its field **E-Mail**. `Order\OrderEmailCorrection` does the work.

### Changed

- **E-Mail** and **Land** (billing and delivery) are read-only on the order in every state, and saving refuses them too. Changing the country recalculated neither tax nor shipping costs; an order to the wrong country is cancelled and placed again. The address has its own page, see above.

## [0.9.25] – 2026-12-22

### Added

- Orders carry their origin: empty for the checkout, otherwise placed through Consho Connect or brought over from a previous shop, with the old order's id, invoice number and status for reference. Shown read-only and in words on the order (**Import-Informationen**), and only where there is one. New column `tl_consho_order.origin` — run `contao:migrate`. `OrderDraft::$origin` sets it; existing callers are not affected. (BA-1)
- Orders taken by phone or e-mail can be placed as a guest order by `Order\Manual\ManualOrder`, for Consho Connect: `quote()` fills a basket of its own and returns the lines, shipping, payment and total; `place()` orders that basket through the checkout's purchase if the total is still the one quoted, sends the confirmation and starts the payment. A second `place()` returns the same order. Refused, with what applies instead: shops without guest checkout, digital content, vouchers, products with an age limit, subscriptions, and payment methods with a provider — only prepayment, invoice and cash on delivery. `PurchaseHandlerInterface::place()` takes an optional origin. (BA-3)
- Orders from a previous shop can be taken over by `Order\Import\HistoricalOrderImport`, for Consho Connect: one JSON object per order, with its old number, dates, addresses, lines and totals, written as they were — nothing is priced again, no stock is booked, no document or mail goes out. A completed order gets a locked payment and every line delivered — physical lines on the shipping date, digital lines, vouchers and services on the payment date, services also marked performed — a cancelled one its cancellation date. An order still open in the previous shop is refused and named: it is finished or cancelled there, where its payment and invoice are, and taken by a later run of the same import. Where the previous shop issued the invoice, Consho issues no second one. A refund of such an order — a withdrawal or a complaint — pays the money back and issues no document either: the old invoice is corrected where it was issued, as the page says after booking, and the OSS report takes the credited lines back when the refund is booked. New columns `tl_consho_withdrawal.refundLines` and `tl_consho_complaint.refundLines` — run `contao:migrate`. Deliveries brought over show no date under **Benachrichtigung**. Every order is checked to add up and refused on its own, with the reason; numbers inside the shop's own order range above its counter are refused, and the report says how far to raise the counter so that the shop issues no number of the previous shop again, those of open orders included. A second run leaves imported orders alone, `replace` swaps one nothing has happened to since, and `rollback` removes a source's orders under the same condition. Orders already past their retention period are skipped. The origin of an imported order also records the day of the import. The shop findings do not list imported orders as unconfirmed. (BA-4)

### Changed

- The help texts on the order are shown in full on a phone and on devices without hover, that of **Sprache** at any width. They were cut to one line, with the rest on hover only.

## [0.9.24] – 2026-12-17

### Added

- Contribution guidelines (`CONTRIBUTING.md`) and templates for issues and pull requests: bugs and suggestions go into an issue, a pull request follows once the change is agreed there. Security issues are reported privately through the repository's security tab. Nothing changes in the installed package.

## [0.9.23] – 2026-12-17

### Fixed

- The link from the error message at the top of the checkout, cancellation and withdrawal forms to the first marked field leads to that field. It was a bare `#id`, which resolves against the `<base href>` Contao sets and opened the start page instead; it now carries the page's own address, as Contao's skip links do. The address comes from the new macro `href()` in `component/_consho_field_error.html.twig`.

## [0.9.22] – 2026-12-17

### Added

- Checkout errors are shown at the field as well (WCAG 3.3.1). When a submitted step comes back with problems, every field they concern gets Contao's form markup — class `error` on the row and the field, the message in a `<span class="error">` before the field — plus `aria-invalid="true"` and `aria-describedby` pointing to the message. An empty required field says Contao's own "Please fill in the field" with the field's label (`ERR.mandatory`); a country not delivered to, an invalid VAT ID, an insert tag, a missing date of birth or too young keep the checkout's own text. The list at the top stays and links each problem to its first field. Fields are only marked after the step was sent (`consho_check=1` on the redirect), not on the first visit. Theme overrides of `consho_checkout.html.twig` get the new variable `field_errors`; the markup comes from the macros in `component/_consho_field_error.html.twig`, imported by name.
- The cancellation form ("Verträge hier kündigen", "Meine Abos") and "Vertrag widerrufen" mark the fields an error concerns in the same way, with `<p class="error">` before the field, which is Contao's own markup. Empty required fields get Contao's "mandatory" message, an invalid address in the withdrawal form Contao's e-mail message (`ERR.email`). The message at the top links to the first marked field. Theme overrides get the variable `field_errors` and use the same macros; the cancellation form's partial also expects `field_errors` from its include.

### Fixed

- The checkout's address fields name their purpose with valid autofill tokens (`given-name`, `family-name`, `address-line1`, `postal-code`, `address-level2`, `address-level1`, `organization`, `tel`), so browsers and assistive tools can fill them in (WCAG 1.3.5). They carried the field names before (`billing lastname`), which no browser understands. The billing phone field is now of type `tel`.
- A customer registering with a valid VAT ID keeps the net price group it earns. With "activate accounts immediately" on the registration module, the activation rewrote the member's groups from the form data and could remove the group the VAT check had just added. The activation now keeps the groups already stored, and the VAT check runs after it. Members it affected still carry the note "added automatically" without the group; save them in the back end with the group ticked.

## [0.9.21] – 2026-12-17

### Changed

- PHP 8.5 is listed as supported alongside 8.4; the test suite runs on both without deprecations.

### Fixed

- No deprecation notice on PHP 8.6 from the sitemap listener, which declared a class constant named `NAMESPACE`.

## [0.9.20] – 2026-12-16

### Changed

- The withdrawal button in the order list, for an order without a withdrawal, is no longer locked: like the
  complaint button it is grey, turns green on hover and leads to the order's withdrawals, where "Record withdrawal"
  takes a withdrawal received by e-mail, letter or phone. It stays locked without the permission "After-sales" and
  on an anonymised order, with a title that says why.

## [0.9.19] – 2026-12-16

### Before updating

- Run `contao:migrate` afterwards. A migration adds the new permission "After-sales" to users and user groups and
  grants it once to everyone who could already do that work: groups and users with their own rights that may edit
  orders, or that have one of the modules subscriptions, withdrawals, complaints or vouchers. Nobody loses a
  function with the update; narrow the permission down afterwards under "Consho permissions" in the user groups.

### Added

- A permission "After-sales" at users and user groups ("Consho permissions"). It covers everything that changes
  money or a contract after the purchase: refunds on every path (the refund dialog, "Pay out again", "Settled by hand",
  "Correct", and the refunds of withdrawals and complaints), deciding and recording withdrawals, recording and
  deciding complaints, cancelling and pausing subscriptions, deciding a customer's cancellation and resending that
  decision, and lowering a voucher balance. Raising a balance stays with administrators. Without the permission
  these pages answer "access denied", the decision of a cancellation stays read-only, and the buttons are greyed
  out, or left out where Contao has no greyed icon for them. Viewing orders, payments, withdrawals, complaints,
  subscriptions and vouchers stays as it was (Block Rechte).

## [0.9.18] – 2026-12-16

### Added

- Insert tags for product links in any text: `{{consho_product_url::<id>}}` gives the address of a product page,
  `{{consho_product_link::<id>}}` a link with the product title, `{{consho_product_link::<id>::<text>}}` one with your
  own text. The address is the one of the current site and language; a variant opens with `?variant=`. A product
  that cannot be seen there (unpublished, not in this shop, no detail page) gives an empty output instead of a dead
  link (Block B, 4.6).
- "Products" in the link dialog of the editor, for users who may open the product module: picking a product writes
  `{{consho_product_url::<id>}}` (Block B, 4.6).
- Dashboard: a full-width Consho Connect tile for administrators. Without Connect it says what Connect does and
  links to its page in the Consho shop; with Connect installed and licensed a small tile confirms it is ready; with
  an invalid licence it names the reason and links to the licence page. Nothing is loaded from elsewhere, and the
  animation stops with reduced motion. Extensions report their state through `Dashboard\ExtensionStatusInterface`
  (Block Dashboard).
## [0.9.17] – 2026-12-14

### Fixed

- The way to the payment provider works with a content security policy that says `form-action 'self'`. Until now
  Chromium-based browsers dropped the redirect after "Buy now", "Try again" and a change of payment method without a
  word, and the buyer stayed on the page with the order already placed. A short page of the shop now leads on to the
  provider, without JavaScript and with a link in case the browser stays there. The policy and the payment modules
  need no change. The page is `consho/provider_redirect.html.twig`, its texts are under `CONSHO.providerRedirect`.
- A payment the buyer cancelled at the provider reads as cancelled on the order page, no longer as failed, also where
  the provider's notification arrives as well.

## [0.9.16] – 2026-12-13

### Changed

- The basket offers the field for a discount code only while the shop has a code that could work: published, in its
  period, for this shop and currency, uses left in total. The field for a gift voucher appears only while a voucher
  exists that could pay in this shop: not blocked, not expired, with a balance, in this currency. A code that does not
  fit this basket or this customer does not hide the field — whoever types it is told why. A code or voucher already
  in the basket stays visible and can be removed. An own version of `consho_cart.html.twig` hides both areas as they
  are; to hide the voucher field beside vouchers already typed, adopt `voucher_offered`.

### Fixed

- A basket, checkout, order or shipping costs page below an unpublished page no longer counts as a page nobody can
  open, and no longer closes the checkout: Contao opens such a page as usual. What counts is the page itself —
  published and in its start/stop window — and its start point. To pause a shop, unpublish the basket and checkout
  pages themselves; unpublishing the page above them is not enough.
- The same holds for the login page and the "Lost password" page: below an unpublished page they are linked and no
  longer named as missing. A protected page above them still counts, since Contao hands protection down.
- The note on start points without a "Close account" page, and the link to it in the confirmation of a registration
  activated at once, now also look at the start/stop window of the page and at its start point. Until now only the
  page's own published flag was asked. A protected page stays fine.
- The same confirmation links the login page only if a visitor can open it: published, in its start/stop window, and
  neither it nor a page above it protected, the same as on the product page and in the checkout. Until now it was
  linked unchecked.

## [0.9.15] – 2026-12-10

### Added

- `consho:check`, the back end start page and the setup assistant name a basket, checkout or order page chosen at
  the start point that nobody can open — the page or a page above it unpublished or outside its start/stop window —
  and the checkout of that shop stays closed until it is reachable again. Until now such a shop still counted as
  selling. A shipping costs page in that state is named as a note and blocks nothing.
- A registration activated at once now always sends the customer a confirmation: the account exists, the username, a
  link to the login page, the shop's address to write to if they did not register, and a link to close the account.
  With a "Passwort vergessen" page at the start point, it also leads whoever owns the address but did not register to
  a new password first, so they can sign in and close the account.
- New start point field "Seite „Konto schließen“" for the page with Contao's "Konto schließen" (module or content
  element). A note on the start page names start points without it while a registration module activates accounts at
  once. Run `contao:migrate` for the new `tl_page` column.
- Closing an account with Contao's "Konto schließen" runs Consho's erasure request first, the same as "Löschen" in
  the customer list: orders past their retention period anonymised, the others marked, baskets, confirmations and the
  Consho fields of the account removed. While a subscription of the account runs, the account is not closed; the
  customer is sent to "Meine Abos" with a notice.
- "Erstatten" at a payment and "In Consho erfassen" at a refund made at the provider ask for the occasion, none
  preselected: an overpayment or double payment books the refund without a document; a price reduction or goodwill
  issues an invoice correction over the amount, spread over the goods lines by what each is still worth, and mails it
  to the customer; the whole order going back points to the cancellation or a withdrawal and books nothing. A price
  reduction needs an invoice and is booked together with its refund, or not at all; it lowers what the order still
  owes, and the money flows name it with its invoice correction. The correction names the price reduction as its
  reason, and its mail the amount. Later withdrawals and complaints credit only what the lines are still worth after
  it. A cancelled order is not asked. Run `contao:migrate` for the
  new table `tl_consho_price_reduction`.

### Changed

- Registration modules with "Konten sofort freischalten" no longer send Contao's notice to the administrator. It
  listed the form data as submitted (disabled, without the customer group added right after) and passed the data on
  unasked. The new module option "Betreiber benachrichtigen" (off by default) sends a short notice to the shop's
  operator address instead: name, company, e-mail, groups, status and a link to the account in the back end. Run
  `contao:migrate` for the new `tl_module` column.
- Invoices of orders that ship nothing (downloads, services) no longer name a delivery period from the shop's parcel
  days. They name the day of supply ("Leistungsdatum"): the day of issue once paid, or the day after the withdrawal
  period where the content waits for it. An invoice issued before a payment made in advance carries only the advance
  payment note. The e-invoice takes the day as the actual delivery date.
- The invoice of a purchase that starts a subscription names the first billing period at each subscription line
  ("Leistungszeitraum"), with the same end as the follow-up invoices.
- A buyer shown net prices (shop for businesses, net price group) now reads the lines net after the purchase too:
  the order confirmation, the operator mail, the order page element and the invoice show "Einzelpreis netto" and
  "Gesamt netto" per line, and the subscription terms under a line name the net amount. The sums stay as they were
  (net total, tax per rate, gross total); the operator mail adds net total and tax above the gross total. The order
  records this in the new column `pricesNet` (run `contao:migrate`); a subscription's follow-up orders take it from
  the order before. Orders placed before keep their gross lines. Invoice snapshots are at format version 14.
- The mails after the purchase (payment received, shipped, withdrawal and the others with the order block) call the
  address "Rechnungsadresse" for an order that ships nothing. Until now they said "Lieferadresse" for a download or
  a service as well.

## [0.9.14] – 2026-12-10

### Added

- `consho:check`, the back end start page and the setup assistant warn about a shop configuration without any order
  status: its orders are listed without one and no automatic status change can happen. A shop created in the back
  end or with `consho:shop:create` starts with five; one created before that has none.
- The actual way a customer paid within a payment method — card, EPS, bank payment — is kept with the payment
  (new column `tl_consho_payment.instrument`, added by `contao:migrate`) where the payment module reports it. The
  back end payment list and the money flows show it beside the method's title, the invoice says "Bereits bezahlt
  (Kreditkarte)" instead of the title, and the operator's "payment received" mail as well as the subscription
  invoice mails name it after the title. For payment modules: `NotificationResult::paid()` and
  `ChargeResult::paid()` take the provider's code as a new optional last argument; the words for a code go into
  the module's language file under `$GLOBALS['TL_LANG']['CONSHO']['paymentInstrument'][<code>]`. Without them
  everything stays as before.

### Changed

- Invoice and delivery note: the facts beside the address (number, dates, order, payment …) now stand line for
  line with the address lines, and their values are flush with the right margin.
- Greyed-out buttons in the order and subscription lists now say on hover why they are grey: no withdrawal for this
  order, subscription already cancelled or ended, no purchase order. Until now they showed nothing, and the ⋯ menu
  leaves a disabled button out.

## [0.9.13] – 2026-12-08

### Added

- `consho:check`, the back end start page and the setup assistant warn about a shop configuration without a
  default language: mails without a language of their own, the operator's copies above all, then go out in
  English. Set it under "Sprache" in the shop configuration. (Nachlese KK-7)

### Changed

- "Meine Bestellungen" offers to show earlier guest orders only in a shop that takes guest orders or already has
  one; elsewhere the hint and the button are gone, and a request sent anyway sends no mail. The button now reads
  "Frühere Gastbestellungen anzeigen" ("Show earlier guest orders"), the hint asks whether the customer ordered
  without an account before. Installations that override `CONSHO.myOrders.guestButton` or `guestHint` keep their
  own text. (Nachlese KK-7)

### Removed

- The salutation is gone for good: the checkout stopped asking for it, and now order, address, invoice, delivery
  note, customer export, erasure and anonymisation no longer carry it either. `contao:migrate` drops the columns
  `tl_consho_order.salutation` and `tl_member.consho_shippingSalutation` with what they held; invoices and delivery
  notes show name and company without one, also when an earlier document is opened again. Contao's own
  `tl_member.gender` stays. A buyer who has the last checkout step open during the update sees it once more before
  ordering. (Nachlese KK-7)

## [0.9.12] – 2026-12-08

### Added

- A customer who changes their e-mail address in "Persönliche Daten" signs in with the new one: where the username
  was the old address, it follows, and the signed-in session keeps going. A username the customer chose stays. Where
  the new address cannot be a username (too long, or another account's username), the old login stays and the
  system log says why. Changes in the back end are left to the operator. (Nachlese KK-6)

### Changed

- Under a website root with a shop, the member forms in the front end (registration, "Persönliche Daten") require
  what the checkout needs: last name, street, postal code, city, country and e-mail address. Only fields the module
  shows are affected; sites without a shop and the back end keep Contao's rules. (Nachlese KK-6)
- A basket with only digital items has no delivery address: the checkout no longer shows the box "different delivery
  address" and its fields, and a delivery address ticked earlier or stored on the account is not used — country, tax
  and order follow the billing address. Themes that override `consho_checkout.html.twig` can read
  `state.electronicDelivery`. (Nachlese KK-6)
- Every button in the front end templates now carries the same classes: `consho-button` for all of them, and
  `consho-button consho-button--primary` for the action a form or step exists for (continue and buy in the checkout,
  "to checkout" in the cart — a link styled as a button —, add to cart, confirm in cancellation and withdrawal). The
  former classes `consho-checkout__buy`, `consho-purchase__submit`, `consho-tile__purchase-submit`,
  `consho-cart__checkout-link`, `consho-cancellation__confirm` and `consho-withdrawal__confirm` are gone: custom CSS
  that used them has to switch to the new classes. (Nachlese KK-6)

### Fixed

- Signing in right after registering now completes: Contao's success handler needs a redirect target, which the
  registration form does not send, and stopped before the session was renewed and a guest basket taken over. The
  customer looked signed in, and every registration logged an error. (Nachlese KK-6)

## [0.9.11] – 2026-12-07

### Changed

- The checkout no longer asks for a salutation in the billing address; a posted one is ignored. Orders carry none
  from now on. (Nachlese KK-5)
- Checkout template: the box "different delivery address" sits in `<p class="consho-checkout__separate">`, the
  delivery address in `<fieldset class="consho-checkout__shipping-address">` right after it, and the hint in its
  legend has the class `consho-checkout__legend-hint` instead of `consho-checkout__hint`. A theme can now hide the
  delivery address until the box is ticked, without script:
  `.consho-checkout__separate:not(:has(:checked)) + .consho-checkout__shipping-address`. Themes that styled the
  legend hint through `consho-checkout__hint` need the new class. (Nachlese KK-5)
- Checkout: address, shipping and payment on the same step share one form with one "Weiter" button
  (`<p class="consho-checkout__next">`) instead of a form and a button each; the blocks are
  `<div class="consho-checkout__block …">` inside `<form class="consho-checkout__form">`. `consho_checkout_block`
  now carries a comma-separated list (`shipping,payment`); a single name works as before. A shipping or payment
  method is only replaced by one that was sent along. The VAT ID is not checked again with VIES as long as it is
  unchanged and its result still holds. Themes that override `consho_checkout.html.twig` need the new
  structure. (Nachlese KK-5)

### Added

- A registration module with "activate accounts at once" and "allow login" now also signs the new customer in,
  through Contao's front end login authenticator: the session is renewed, last login is recorded, a guest basket is
  taken over, and Contao then forwards to the module's redirect page. Where the login is refused or fails, the
  registration still goes through and the system log says why. (Nachlese KK-5)
- An empty basket links back into the shop ("Weiter einkaufen", `<p class="consho-cart__continue">`): to the page
  chosen in the basket element's new section "Weiter einkaufen", else to the start page of the site. An unpublished
  page falls back to the start page. New template variable `continue_url`. (Nachlese KK-5)

## [0.9.10] – 2026-12-07

### Fixed

- The links back to an earlier checkout step led to the start page: they were bare `?consho_step=…` links, which a
  browser resolves against Contao's `<base href>`, the root of the site. They now carry the page's address (new
  template variable `step_url`). Themes that override `consho_checkout.html.twig` should use it as well.
  (Nachlese KK-4)

## [0.9.9] – 2026-12-07

### Fixed

- Registration without the field "Benutzername" (Username) created accounts nobody could log into: Contao signs
  members in by username. Consho now puts the e-mail address in as username, as for accounts created from an order.
  A username the customer chose stays; an address longer than 64 characters or already another account's username
  is left out, with a warning in the system log. (Nachlese KK-3)

### Changed

- Below a start point with a shop, the login module labels its field "E-Mail-Adresse" / "E-mail address" instead of
  "Benutzername" / "Username" (new key `CONSHO.login.username`). The back end login and sites without a shop are
  unchanged; Contao's "Login" content element keeps its label. Accounts created by hand should use the e-mail
  address as username. (Nachlese KK-3)

## [0.9.8] – 2026-12-04

### Fixed

- A shop that sells to businesses only no longer gets the warning about a missing "Verträge hier kündigen" page: the
  statutory cancellation button applies where consumers can conclude the contract. The element keeps working where
  an operator offers it anyway. (B2B)

## [0.9.7] – 2026-12-04

### Fixed

- On a product page, the language switcher of `terminal42/contao-changelanguage` links to the same product in the
  other language, with that language's alias and a preselected variant kept, instead of the other language's start
  page. The hreflang links in the page head, which were missing on product pages, follow. Where the product is not
  offered in a language, the link goes to the page above that language's product page, marked as no direct
  fallback; this needs the product pages to be linked like any other pages (main language page). Where there is no
  such page and the start point of that language leads to a product page (directly or through forward pages), the
  language is left out of the switcher on that page instead of failing the whole page. (M-7)

## [0.9.6] – 2026-12-02

### Changed

- A plan paid once for its whole term no longer reads "one-off". A plan that renews shows the price per term
  ("€100.00 / year", "€200.00 / 2 years", "€50.00 / 6 months"); one that ends shows the price for its term
  ("€100.00 for 1 year"). This applies to tiles, the product page, basket, checkout and order lines. The language key
  `CONSHO.subscription.once` is replaced by `forTerm` and `perYears`; a template or language override using `once`
  must be adjusted. (P88)

## [0.9.5] – 2026-12-02

### Before updating

- Run `contao:migrate` afterwards: a migration refreshes the list prices of products sold by subscription only, once.
  Until it has run, a product sold only to some customer groups stays out of listings as before.

### Changed

- A product without variants sold only by plans limited to customer groups (no plan open to everyone, no one-time
  sale) now appears in product listings, the sitemap and the catalogue readers. Its tile shows the first plan with a
  price for everyone, the same figure as its product page; the page still asks the visitor to log in. Product feeds
  leave it out as before, like every subscription-only product. (Abo-Zugang, P91)
- Undoing or restoring a product type now refreshes the listing figures of its products, like saving it.

### Removed

- The finding `subscriptionNotListed`: such a product is no longer missing from listings. (P91)

## [0.9.4] – 2026-11-29

### Before updating

- Run `contao:migrate` afterwards: the start point gets the new column `consho_loginPage`.
- A shop set to "Businesses only (B2B)" shows net prices to every visitor after the update, guests included. If
  consumers can still buy there (finding `businessShopOpen`), set the shop up for businesses only first, or set the
  customer type to "Consumers".

### Added

- Start point: new field "Login page" in the Consho legend. Select the page with Contao's "Login" module; product page
  and checkout link it with a signed way back. A page a visitor who is not logged in cannot open (unpublished, outside
  its start/stop window, protected itself or below a protected page, or under another start point) is not linked. To
  return the customer to where they came from, switch on "Redirect to last page visited" in the login module.
  (Abo-Zugang)
- Configuration note `loginLinkMissing`: buying in a shop needs a customer account (guest checkout off, or a product
  open to certain customer groups only), and a published start point names no login page such a visitor can open —
  the same test as the link. (Abo-Zugang)

### Changed

- Product page: when every subscription plan of a product is limited to other customer groups and there is no one-time
  sale, the buy button is no longer shown. A visitor who is not logged in reads "This product is available with a
  customer account only" with a link to the login page; a logged-in member outside those groups reads "This product
  is not available with your customer account". The template receives `planAccess` (`state`, `url`) for this.
  (Abo-Zugang)
- Checkout: the notice that a customer account is required links the login page, with the way back to the checkout.
  The template receives `login_url`. (Abo-Zugang)
- Product page of such a closed offer: the plans keep their price, read as for any other product — the first one in
  the price area, all of them in a list below the notice when there are several (`consho-detail__plan-prices`).
  `plans` then carries the plans the product is sold with. Prices limited to other customer groups stay hidden, and
  no price reaches the schema.org markup. (Abo-Zugang)
- **Shop for businesses only: prices read net to everybody**, guests and members outside the net price groups
  included — in lists, on the product page, in the basket and in the checkout. The Austrian price marking act covers
  offers to consumers only (§ 1 Abs. 1 PrAG); a consumer shop keeps gross prices for guests (§ 9 Abs. 1 PrAG). The net
  display alone no longer counts as evidence of a business customer: the checkout still asks for the consent on
  digital content unless the buyer is in a net price group or has a verified VAT ID. `PriceAudience` has a new
  property `netPriceGroup`.
- Finding `businessShopOpen`: also says that net prices are allowed only while the shop offers nothing to consumers.

### Fixed

- Checkout: the notice that a subscription needs a customer account no longer tells the customer to sign in "at the
  checkout" on the checkout page itself; it has its own sentence (`CONSHO.subscription.accountRequiredCheckout`).

## [0.9.3] – 2026-11-28

### Changed

- Order edit mask: a note on every open names what can be edited there (status, the period for the remainder and,
  until a document carries them, customer and billing address and the delivery address) and why a part is locked.
  Read-only fields in all Consho masks now have a grey background and read as not editable. (Connect-2)
- Order edit mask: the period for the remainder is locked once the invoice is issued or nothing is left to ship, the
  delivery address also where no physical goods are left to send (digital goods, services and vouchers go into no
  parcel, also before their release). In a status that locks changes or completes the order,
  everything but the status is locked, as the status flag promises; the status stays editable to follow a later
  refund or to undo a mistake. Saving through "edit multiple" or "override all" is refused the same way.
- Order edit mask: the member is shown by name and e-mail ("Guest" for a guest order), the countries by name. The
  customer type, withdrawal period and delivery allowance stored with the order are shown read-only under "Consent and
  age". Once an order has a status, the status field no longer offers an empty entry.

### Fixed

- Order edit mask: the German help text of the language field is spelled with umlauts.
- Subscriptions: the cancellation list and the history of a subscription show who cancelled (customer form, "My
  subscriptions", operator, price offer). In the history, a cancellation whose end was brought forward by a later one
  is marked "superseded by …" next to its original date. (Abo-9)
- "My subscriptions": when the operator has already set an end, the cancellation page names the earlier end the
  customer's own ordinary cancellation would reach — the one it accepts. Not for a renewed subscription or the same
  day. (Abo-9)

## [0.9.2] – 2026-11-24

### Fixed

- Back end: notes in the dashboard dialog and on the start page are spaced apart, and each "Zur Kenntnis genommen"
  stands with its own note instead of reading as part of the next one. The setup page gives findings more line
  height and separates the page cache entries of each start point. (Dashboard, I-5)

## [0.9.1] – 2026-11-24

### Fixed

- A shop whose published products are all digital, services or vouchers no longer needs a shipping method: such
  baskets get the electronic delivery, which needs nothing set up. The finding `shippingMethodMissing` no longer
  blocks the checkout of such a shop, and the note `shippingCostsPageMissing` is no longer shown for it. A shop
  without products, or with at least one physical product, keeps both. (F14)

## [0.9.0] – 2026-11-21

### Before updating

- Run the database update: new shop field `customerType`, new order fields `customerType`, `withdrawalDays`,
  `withdrawalGraceDays`. A migration fills the new order fields for existing orders from their shop as it stands at
  the update; those orders keep that withdrawal period from then on.
- Existing shops keep the customer type "Consumers". A consumer shop that delivers into the EU or the EEA can no
  longer be saved with a withdrawal period changed to 0; an existing 0 stays until the customer type or the delivery
  countries change, and the finding `withdrawalPeriodShort` keeps pointing it out. A shop that sells to businesses
  only should be switched to "Businesses only (B2B)" first.

### Added

- **Shop configuration: customer type "Consumers | Businesses only (B2B)"** (`customerType`, switch in the
  withdrawal section). Businesses only: withdrawal period and delivery allowance are set to 0 and hidden, the
  checkout links no guarantee notice page, and order confirmations carry no guarantee notice file. Switching back to
  consumers, or adding an EU/EEA delivery country while the period is 0, sets 14 days and an allowance of 7 (an
  existing allowance is kept). Applies in the back end and through the console alike.
- **Finding `businessShopOpen`** (warning): a business-only shop with guest checkout on, or with published articles
  that customers outside the net price groups can buy.
- **Finding `businessWithdrawalPageSet`** (note): a business-only shop whose start points still name a "Withdraw from
  contract" page.

### Changed

- **Every order freezes the shop's customer type, withdrawal period and delivery allowance.** The withdrawal window,
  the withdrawal link in the order confirmation and the release of digital lines read them from the order, so a later
  change at the shop no longer moves the window of an order already placed.
- Business-only shops no longer get the findings `warrantyNoticeMissing`, `warrantyNoticeFileMissing` and
  `withdrawalPeriodShort`.

## [0.8.0] – 2026-11-20

### Before updating

- Run the database update: new table `tl_consho_subscription_price`, new shop field `subscriptionOperatorDays`.
- Price offers compare each running subscription with the plan's **current** net price. A subscription bought
  before an earlier price change therefore gets an offer, too, once its lead time is reached. Check the prices of
  plans with running subscriptions before the next subscription run.
- What a customer's silence means is set by the core (a business customer agrees, a consumer's subscription ends);
  agree it in your own terms. Consho sets no legal texts.

### Added

- **Subscriptions: "Cancel" by the operator.** A new row button opens a page that ends the subscription ordinarily
  at the end of a paid stretch: the end of the minimum term, of a further round, or a period boundary in the
  open-ended phase; nothing is refunded pro rata. The earliest date that keeps the shop's lead time is preselected; a
  closer date needs a confirmation. The reason is required and quoted in the customer's e-mail, which also points to
  "Renew licence" while the plan is still on offer to that customer; the operator gets a copy. The cancellation is
  recorded with the source "Operator (back end)". The button is greyed out where the end is already known.
- **Shop configuration: "Operator lead time (days)"** (`subscriptionOperatorDays`, default 56) for the operator's
  cancellation.
- **Finding `cancellationNotConfirmed`** (warning): cancellations from any source whose confirmation did not go out,
  while they are not yet effective.
- **Subscriptions: price offers.** When the net price of a plan changes, every running subscription on it with a
  renewal ahead gets an offer before the renewal, once the lead time is reached (the larger of the shop's operator
  lead time and the customer's notice plus 14 days). The effective day is the end of the minimum term, or a period
  boundary in the open-ended phase; subscriptions that end get none. A change counts only after rounding to the
  currency's minor digits.
  - **Decrease:** applied on the effective day without asking; the customer gets an e-mail.
  - **Increase:** an offer with old and new amount per period (as on the bill and in the conditions text: gross at the
    current rate, a business customer taxed at home included; net only where no tax is charged), effective day and
    answer deadline (the effective day minus the customer's notice, to the end of that day), answered under "My
    subscriptions" with "Agree" or
    "Decline". An offer counts only once its e-mail went out; a failed e-mail takes it back and the next run tries
    again. A reminder goes seven days before the deadline, once per deadline.
  - **No answer by the deadline:** a business customer's silence counts as agreement, a consumer's subscription ends
    on the effective day. Declining ends it on the effective day as well — an ordinary cancellation with the source
    "Price offer" and the usual confirmation, which (like the operator's copy) says that the new price was not
    agreed to.
  - **Agreed:** the first period from the effective day is billed at the new price; the order line, the invoice, a
    charge via the mandate and the conditions text of the subscription carry it from then on. The order line has the
    new price source `agreed` (reverse charge and "not taxable" still take precedence).
  - A pause moves the effective day and the deadline with it; an offer whose subscription ends before it is void.
  - The operator gets a copy of the offer, the answer and the lapse.
  - New table `tl_consho_subscription_price`, shown read-only as "Price offers" under the subscription; new mail
    templates `consho_subscription_price` and `consho_subscription_price_operator`; `consho:subscription:run` reports
    offers, reminders, lapses and void offers.
- The reminder before the end of a minimum term names an agreed new price as the amount, and an open price offer with
  its deadline.
- **Findings `priceOffersOpen`** (note, with each deadline) and **`priceAgreementNotConfirmed`** (warning: an agreed
  price whose confirmation did not go out, until the new price applies), and **`subscriptionsPageMissing`** (warning:
  a published start point of a shop with subscriptions that can get a price offer names no published "My
  subscriptions" page, so no price offer can go out; offer and reminder are not sent to an unpublished page either).
- The subscription list has a column "Price offer until"; the subscription history lists price offers; the customer
  export carries every price offer with amounts, days and answer.

### Changed

- **The notice period of an ordinary cancellation runs to the end of the day** the reminder names as "cancellable
  until": a cancellation received any time that day keeps the notice, no longer only until the time of day the
  subscription started. It never runs past the end itself (a notice of zero days). The same rule applies to the answer
  deadline of a price offer.
- **A subscription with a known end still takes the customer's ordinary cancellation if it ends earlier:** it is
  recorded and the end moves forward. Before, every further cancellation was answered with "already cancelled". This
  matters after a cancellation by the operator, whose lead time is usually longer than the customer's notice.
- The customer export no longer names the back end user of a cancellation by the operator.

## [0.7.5] – 2026-11-20

### Added

- The reminder before the end of a minimum term names the price where the subscription runs on: the amount per
  period from the end of the term (with VAT "at the current rate", as a follow-up is taxed at the rate of its day),
  and how it is paid — collected via the mandate's payment method from that day, or an invoice per period. With
  amount and date it can serve as the advance notice of a SEPA direct debit; whether that is enough remains up to
  the payment module and the shop's terms.
- `SubscriptionBillingMethod::mandateMethod()`: the method that would charge a subscription's mandate today,
  without the log line of `charging()`.

## [0.7.4] – 2026-11-17

### Fixed

- "Balance and all money movements" of an order: the operations of a payment (refund, edit, delete, details) showed
  two tooltips at once. The explanation is now the icon's alt text, as in Contao's lists, and the link carries no
  title of its own.
- A subscription price can be created outside the back end mask, e.g. through Consho Connect's `consho:price:create`.
  The choice of subscription rules found the product only through a stored price row, so a new row was offered no
  rule and refused.

## [0.7.3] – 2026-11-16

### Added

- `ChargeResult::failed()` takes `mandateGone`: a payment module that confirmed with the provider that the customer
  cancelled the mandate there reports it, and the core drops the mandate. Later periods of the subscription go
  "on account" without a charge that could only fail again. Any other failed charge keeps the mandate, as before.

## [0.7.2] – 2026-11-16

### Added

- Subscription lines passed to payment modules carry the date of the first follow-up billing
  (`SubscriptionLineView::$nextBillingAt`).
- `ChargeResult::paid()` takes an optional reference for the attempt, for providers whose notifications name another
  object than the payment.

## [0.7.1] – 2026-11-11

### Changed

- **The order list has no "Neu" any more.** Orders come from the checkout; a record created there had no number,
  no lines and no amounts, and could not be deleted.
- A delivery's item list no longer heads each item with its ID.

### Security

- **Customer input with an insert tag is refused.** Every field of the checkout, the discount code in the basket,
  the withdrawal forms, the cancellation forms and "Neuen Link anfordern" rejects `{{` and `}}` with a message;
  nothing is stripped, and the customer can correct the input. The delivery phone is checked only where the
  shipping method asks for it. Each refusal is written to the system log with the form and the field names, not
  the input. Single braces stay allowed.
- Names and titles in the messages of the back end are now escaped: folder names (public folder refused for a
  digital file, invoice archive folder protected or refused), shop and tax class titles, order status titles and
  product names when a status is refused, number range prefixes, document and order numbers.

## [0.7.0] – 2026-11-07

### Added

- **"Benachrichtigung erneut senden" at a delivery.** Every reported parcel offers the customer's mail about it once
  more — the same mail as at the report: the parcel that first carried the invoice carries it again, unless the
  invoice has been cancelled since; a replacement delivery with its own mail. Not on an electronic release, whose
  notice is the release mail. Needs the permission to edit the order. Whether the mail left is now recorded per delivery; a reported delivery whose mail
  did not leave raises a warning, as an order confirmation does, until it is sent again. Not on an order whose
  customer data has been anonymised. Deliveries reported before this version count as notified. Run
  `contao:migrate`.
- **"Widerruf erfassen" at an order's withdrawals.** A withdrawal received by e-mail, letter, phone or otherwise is
  recorded by hand: date of receipt, the way it came in, name, scope (whole order, single items with quantities, or
  a part described in words) and the declaration's text. A subscription line can only be withdrawn whole, and the
  form says so for that line. A summary is shown before anything is stored; afterwards
  the withdrawal opens for processing and cannot be changed. It is recorded even where the shop would refuse a
  withdrawal of its own — after the window or for an excluded order — with a hint on the summary. The customer's
  acknowledgement of receipt is optional (default on); the operator copy is not sent. If a withdrawal was added to
  the order since the summary was shown — a second click on it, or a withdrawal through the shop — nothing is
  recorded and the list of withdrawals opens. Needs the permission to edit the order; not on an order whose customer
  data has been anonymised. The withdrawal's "Weg" offers the new ways E-Mail, Brief, Telefon/persönlich and
  Sonstiges.

### Changed

- **An order's withdrawals and their items in columns:** status, number, received, way, scope, refund due and
  refunded; the items with declared, accepted, returned and restocked quantities.
- **"Widerruf bearbeiten" is now "Widerruf entscheiden", laid out like "Reklamation entscheiden".** The section
  "Widerruf" lists the items with their declared quantity and when they were shipped, relative to the receipt of
  the declaration. Accepting and rejecting are tiles saved with "Speichern" or "Speichern und schließen"; once
  accepted, the section "Entscheidung" reports the accepted quantities. Return and refund are separate sections,
  and a return can still be recorded after the refund. The return and the hint that the goods are not back yet
  only concern lines that were shipped; the hint states just that, without a statement on holding back the refund.
  The hints on the deadlines and on the refunded shipping share describe the page's figures only, without legal
  references.
- **"Lieferinformationen" on "Widerruf entscheiden" and "Reklamation entscheiden" use the word of the line's kind:**
  goods are "versendet", digital content and services "freigeschaltet", vouchers "ausgegeben".
- **"ins Lager" on a return shows "–"** for a line the purchase did not take out of stock, on both decision pages.
- **An order's deliveries in columns:** kind, shipping date, carrier, tracking number and notification. The kind is
  an icon — the lorry for a delivery of the order, the cracked glass for a replacement, which links to its
  complaint. The notification column shows when the customer was told, "nicht versendet" in red where the mail
  failed, or "noch nicht gemeldet" for a draft. The contents button has the blue child-records icon. The field
  "Versendet am" is now called "Versanddatum". "Info" of a delivery names and formats when it was reported,
  notified and locked, and names the complaint; "Info" of a delivery item names what was taken out of stock. A
  delivery's item list has "Details" on each item.
- **Charge lines in an order's item list show an icon instead of a word:** the lorry for shipping, a card for the
  payment fee, a percent sign for discounts — named in the icon's title like the product kinds.

### Fixed

- "Neue Lieferung" stood on every order's delivery list, also where nothing is left to ship, and did nothing when
  clicked. It now appears only where a delivery can be created.
- Confirming a refund through the payment method on "Widerruf entscheiden" or "Reklamation entscheiden" did nothing
  visible if the amount had changed since the confirmation was shown; the new confirmation now appears.

## [0.6.0] – 2026-11-06

### Added

- **Complaints with a number, a state and items.** The complaint recorded at an order becomes a case of its own: a
  number derived from the order number ("SHOP-00073-R1"), a state (open, in progress, resolved, rejected) and items
  under "Positionen" — the goods lines it concerns, how many pieces and the defect, at most the quantity ordered and
  each line once. Existing complaints are numbered by receipt and keep their text and dates. Run `contao:migrate`.
  (Block Reklamation)
- **Menu item "Reklamationen".** The complaints of all orders in one list, with state, number, order, customer,
  receipt, remedy, items and resolution date, filterable by state and remedy. A complaint is still recorded under its
  order. Back end users need the new module in their user group. (Block Reklamation)
- **Page "Reklamation entscheiden".** The orange glass button in both complaint lists opens it. Without items it
  offers only rejecting and closing, with a link to add them; the item list leads back with "Weiter zur
  Entscheidung". Per item the page shows the complained quantity and "Lieferinformationen": the shipping date of
  each reported delivery with the gap to the complaint's receipt (information only, no deadline), or "noch nicht
  versendet", and a link to the order's deliveries. The decision is one form of tiles — "Rücktritt",
  "Preisminderung", "Ersatz", "Verbesserung", "Ablehnen" and, before a decision, "Abschließen"; only the chosen tile
  shows its inputs, and "Speichern" or "Speichern und schließen" carries it out. "Entscheidung zurücknehmen" reopens
  the choice as long as nothing was carried out — no refund, no reported replacement delivery, no return; a
  replacement delivery in draft is deleted with it. Carrying a decision out has its own sections: "Rücksendung"
  (physical goods only, "ins Lager" as a switch, off by default since the goods are defective), "Erstattung" and
  "Verbesserung". (Block Reklamation)
- **Rescission and price reduction.** A rescission takes goods back by quantity — at most what was complained about
  and has not gone back otherwise; a price reduction refunds a gross amount per line, at most what the line is still
  worth. The decision counts at once wherever an accepted withdrawal counts. The refund books an invoice correction —
  the cancellation only when it takes back everything still on the invoice and no other withdrawal or complaint
  waits for its refund — and pays out through the payment provider with a confirmation, as for a withdrawal; what a
  gift voucher paid goes back onto it first. The customer's return costs are no part of the refund; they are settled
  outside the shop. The customer gets the refund mail with its own subject. Subscriptions cannot be rescinded, bought
  vouchers take neither remedy; a service or digital line rescinded in full can no longer be used, and that is not
  undone. A decided complaint can no longer be deleted, nor its items changed. (Block Reklamation)
- **Replacement ("Ersatz").** For physical goods: per item the quantity to send again (new field
  `replacementQuantity`, at most the complained quantity). Saving creates a delivery for the complaint, prefilled
  with what is still to replace, and opens it; partial replacements are possible. Reporting it takes the goods out of
  stock by the rule of the purchase (short stock that cannot be backordered refuses the report), issues no invoice
  and changes neither the order's status nor its balance; the delivery note says "Ersatzlieferung zu Reklamation …",
  and the customer gets the new mail "Ersatzlieferung" with the tracking number, without an attachment. Once that much
  is reported, the complaint is resolved. A replacement delivery does not count as a delivery of the order anywhere —
  not for the balance, the withdrawal period, the open work, the status checks, the OSS return or the invoice's
  delivery date. Goods returned into stock may make up for what replacements took out, and cancelling the order gives
  that back as well. The delivery list marks a replacement with a link to the complaint; the data export names the
  complaint. Run `contao:migrate`. (Block Reklamation)
- **Repair ("Verbesserung").** No quantities, no money, no document. A return can be recorded; the goods go back to
  the customer, so it has no stock switch. "Verbesserung erledigt" resolves the complaint, final and without a mail.
  Bought vouchers are excluded. (Block Reklamation)
- **Rejecting a complaint.** "Ablehnen" takes a required reason and is final: the complaint is rejected and resolved
  at once. Possible as long as the decision could still be changed — also after one, whose quantities, reductions and
  replacement quantities it lifts; returned goods taken into stock go out again. Refused where a rescission has
  already made a line unusable. The customer gets the new mail "Reklamation abgelehnt" with the reason verbatim. The
  list "Reklamationen" shows "Ablehnung" under "Abwicklung". (Block Reklamation)
- **Closing a complaint without a remedy.** "Abschließen" resolves it, final and without a mail, for instance when the
  matter settled otherwise. A rescission or price reduction is closed by its refund, a replacement by the report of
  its last quantity, a repair by "Verbesserung erledigt". (Block Reklamation)
- **Withdrawals and complaints work together.** A rescission counts against the quantity a withdrawal may still take
  back, and the reverse; returns into stock never exceed what was taken out. A price reduction is taken back in
  proportion when the line is later withdrawn or rescinded, and the value compensation for a withdrawn service starts
  from the reduced price; once a reduction is decided, a later withdrawal of everything corrects the invoice instead
  of cancelling it. A refund made at the payment provider waits for a decided complaint as it waits for a
  withdrawal: "Geldflüsse" leads to the complaint instead of recording it. (Block Reklamation)
- **A complaint's refund shows as such.** The invoice correction names the complaint, "Geldflüsse" links the refund
  to it, and the OSS return counts it as a correction. (Block Reklamation)
- **Stock movements name the complaint.** The new field "Reklamation" (`complaintId`) points to the complaint whose
  return or replacement delivery booked the movement, as "Widerruf" does for a withdrawal's return.
  (Block Reklamation)

### Changed

- **The complaint mask.** "Worum es geht" is now called "Beanstandung". The field "Erledigt am" is gone: state and
  resolution date change only on "Reklamation entscheiden"; dates already recorded stay and show in the lists.
  (Block Reklamation)
- **Complaints have their own icon, a cracked glass:** red in the order list's button "Reklamationen" when the order
  has one, grey without (green on hover, since the first one is recorded there), and coloured by state in the list
  "Reklamationen". (Block Reklamation)
- **"Widerruf bearbeiten":** the section "Rücksendung" lists physical goods only, "ins Lager" is a switch, and the
  sections fold like Contao's own. (Block Reklamation)
- **"Neue Lieferung" at an order is offered only while physical goods are still open.** Replacements are created from
  the complaint. (Block Reklamation)
- **`DocumentIssuerInterface::correct()` takes an optional fifth argument** `$about` (`'withdrawal'` or
  `'complaint'`). Own implementations of the interface need to add it. (Block Reklamation)
- **The dashboard tile "Reklamationen" leads into the new list** and counts open and in-progress complaints; it is
  shown with access to "Reklamationen" instead of "Bestellungen". (Block Reklamation)
- **Data export, anonymisation and erasure cover the new complaint fields.** The export lists number, state, remedy
  and items; anonymisation and erasure also empty the rejection reason and the defects. (Block Reklamation)

### Fixed

- **Start page findings about refunds and chargebacks point to "Geldflüsse".** They still named the former pages
  "Zahlungen" and "Nachträge" ("Payments", "Follow-ups" in English), which the order list no longer shows.
- **A withdrawal's refund no longer cancels the invoice in place of another withdrawal.** When two accepted
  withdrawals together took back everything, the refund of the first cancelled the whole invoice, the second one's
  lines included. It now issues a correction for its own lines, and so does the second.

## [0.5.0] – 2026-11-05

### Changed

- **"Geldflüsse" and "Erstatten" in the back end, tidied up.** "Ausgeglichen" stands in the heading of the balance
  instead of as a row without an amount; each movement lists its details on lines of their own, a chargeback's
  reason only once, and offers its operations as the icons of the payment list. "Erstatten" proposes the amount
  with the decimal separator of the back end language, shows the ways as Contao's checkboxes and its hints in
  full. Both headings name the order number instead of a record ID.
- **"Geldflüsse" takes over the payment list.** "Zahlung erfassen" records money received (a bank transfer for
  prepayment or an invoice); each payment offers its details, and one not locked yet can be deleted there. The
  separate payment list leads to "Geldflüsse", so "Zurück" and "Speichern und schließen" at a payment return
  there.
- **A delivery in one mask.** While a delivery is not reported, its mask shows "Lieferung vollständig" (ticked:
  everything still open goes in) and, unticked, the open items with a quantity each for a partial delivery. "Als
  versandt melden und Kunden verständigen" reports it on saving, with the shipping mail; unticked, it stays a draft
  and is reported later from the list. The list of the delivery's items stays for corrections. With nothing left
  to ship, the mask says why per item (shipped, withdrawn, in another draft) or that the order is cancelled.
  When saving fails on another field, the mask keeps what was entered.
  Contents and notification are fields of their own: for back end users who are not administrators, allow the
  delivery fields `contents` and `notify` in the user group's allowed fields, or the mask shows neither.
- **No "Neue Lieferung" where no parcel can concern the order:** withdrawn or cancelled before anything shipped,
  or without physical goods. Once a parcel has left, a new delivery stays possible.
- **The delivery signal in the order list names what is open:** a service or digital content not yet released, or
  a voucher not yet issued, instead of "Lieferung: offen" for all of them. For a release still to come it adds
  the date, or that the payment is awaited. An order with nothing left to ship that never shipped anything reads
  "Lieferung: nichts mehr offen" instead of "vollständig".
- **The order list shows what an order is:** a column "Art" before the status signals, with an icon for goods,
  digital content, service, voucher or a mix of them, named in its title.
- **Deliveries come first among the order's operations,** then the lines, then the rest as before. Their colours
  follow Contao's: orange where something is done (deliveries, now a lorry, money flows, withdrawals), blue for
  the lines, which are only viewed. The delivery signal shows the same lorry.
- **"Leistung erbracht" moved from the order's lines to its deliveries:** a released service shows the action at
  the delivery that reported its release, or the date it was performed. Until the release, the delivery list says
  when it will come. The lines only show the state.
- **The order's line list in columns:** kind as an icon (charge lines in words), name, quantity, gross unit price, tax rate, line total
  and state, with amounts in the order's currency and quantities without trailing zeros.

### Fixed

- **A single-purpose voucher pays only for what is supplied in its country.** Goods and downloads delivered to
  another country no longer count towards it, even where they are taxed in the shop's country below the
  distance-selling threshold; the voucher then shows "passt zu keinem Artikel in diesem Einkauf". Services are not
  affected: they are taxed where they are performed. Of a basket discount, only the part on what the voucher may
  pay reduces what it pays, line by line where the discount names its lines. The basket shows the same once the
  delivery address is known. (Einzweck-Gutscheine)
- **A payment with a refund against it can no longer be deleted or changed,** even before the order is settled:
  it opens read-only, and "Geldflüsse" offers neither editing nor deleting it. "Korrigieren" stays available.
- **Operation buttons sit in the middle of a wrapped row** in back end lists with columns, like the other cells.

## [0.4.0] – 2026-11-04

### Added

- **Webhook address per payment method.** Payment modules whose provider sends every notification to one fixed
  address (instead of one per payment) receive them at `/_consho/payment/webhook/{method}` and name the payment
  attempt they are about; from there the notification is booked exactly like one sent to the per-payment address.
  A module can build that address with `PaymentMethodAddresses`, which takes it from the domains of the start
  points whose shop offers the method, not from the back-end host. Run `contao:migrate` (new index and column on
  `tl_consho_payment_attempt`). (Block Zahlung PayPal)
- **Asking the provider before a payment attempt lapses.** Before the hourly cleanup cancels an open attempt, a
  payment module that supports it is asked what became of it. A payment found there is booked like a notified one,
  and the warning „Zahlungen ohne Rückmeldung“ names the payment method for seven days: its webhook does not
  arrive. (Block Zahlung PayPal)
- **„Korrigieren" at a locked payment.** A payment recorded too high is corrected by a counter-booking with a
  mandatory reason, at most what is left of the payment. It moves no money: no payout, no mail, no document, and
  it is not a refund in the payment state. The order page and the documents show the corrected payment instead of
  the wrong booking. (Block Geldflüsse)
- **Refunds made at the provider as part of a refund.** „Erstatten" and the withdrawal refund list the refunds
  made directly in the provider's account that are still open. Ticked, they are booked first with the provider's
  ID, and the provider pays only the rest. While one is open, paying out through the provider is not preselected.
  (Block Geldflüsse)
- **„Zu viel bezahlt".** A paid order that is cancelled, or an order paid more than it claims (from 0.01), is a
  warning and a dashboard tile that leads to these orders. Refunds already made at the provider count as paid back;
  an accepted withdrawal not yet refunded stays on the tile „Erstattungen". Nothing is paid out automatically: the
  money goes back through „Erstatten" at a payment. (Block Geldflüsse)
- **A refund made at the provider leads to its withdrawal.** Under „Nachträge", a refund made directly in the
  provider's account links to each withdrawal of the order still to be refunded; there it is already ticked, and the
  withdrawal books it with its invoice correction. While such a withdrawal is open, „In Consho erfassen" is not
  offered, so the withdrawal keeps something to refund. At a cancelled order, recording books the refund of the
  cancellation. (Block Geldflüsse)
- **„Geldflüsse" per order.** The page formerly called „Nachträge" shows the balance of the order (claim, received,
  refunded, charged back, refunded at the provider, open or too much) and every money movement in time: payments,
  refunds, corrections, chargebacks and their reversals, and refunds made at the provider, each with its state, the
  payment it belongs to and, where there is one, its withdrawal and invoice correction. Each payment row offers the
  operations of the payment list that apply to it („Erstatten", „Erneut auszahlen", „Von Hand erledigt",
  „Korrigieren", „Bearbeiten"); the payment list itself is linked at the top. In the order list one button
  „Geldflüsse" replaces „Zahlungen" and „Nachträge"; it is red while something waits: a refund made at the provider
  not booked yet, a standing chargeback, a refund that failed or hangs (the same thresholds as the warning
  „Erstattungen ohne Abschluss"), or an order paid too much. The address `key=followUps` keeps working. (Block Geldflüsse)
- **„Zahlung zuordnen".** A refund that names no payment (a voucher's refund aside) is a warning, turns the button
  „Geldflüsse" red, and offers on that page the payments of the order with enough left; choosing one ties the
  refund to it. No money moves and no amount changes, but „Erstatten" no longer offers money that is already back.
  (Block Geldflüsse)
- **Payments held by the provider.** A payment module can report a payment as pending (the provider is still
  reviewing or clearing it): the attempt then stays open instead of lapsing, and is asked about every hour until the
  provider decides. One still open after 7 days is a warning naming its orders. (Block Geldflüsse)

### Changed

- **„Erstatten" at every payment.** The operation is offered at every payment with something left, not only at a
  provider's: through the provider where the payment method can pay back, the rest by hand. The confirmation names
  each way with its amount, and nothing is booked if that split changed in the meantime. (Block Geldflüsse)
- **Only money received in the payment mask.** A payment entered by hand must be above 0. Money goes back through
  „Erstatten", a withdrawal or a cancellation; a locked payment recorded too high through „Korrigieren".
  (Block Geldflüsse)
- **The voucher share of a withdrawal refund is fixed.** What gift vouchers paid of the order goes back onto them
  first, at most what the refund pays out; the rest to the payment method. The refund form shows that share instead
  of offering a field to change it. (Block Wertgutscheine, WG11)
- **For module developers:** `handleReturn()` may complete at the provider what the customer approved (a capture),
  idempotently, and still never books money. `methodProblems()` receives the method's ID under the reserved key
  `PaymentReadinessInterface::METHOD_ID`. `NotificationResult::pending()` reports a payment still under way at the
  provider: nothing is booked, and an attempt asked before it lapses stays open. `NotificationResult::ignored()`
  takes a reason, logged (info) like the reason of an ignored `WebhookReference`. Extensions with an exhaustive
  `match` over `NotificationOutcome` need the new case `Pending`. (Block Zahlung PayPal)

### Fixed

- The help text of the field „Referenz" when refunding through the provider said the reference is sent to the
  provider. It is not; the text now says so.
- **Money paid back could be offered or booked twice.** A withdrawal refunded without the provider booked a row
  tied to no payment and without payout state: „Erstatten" still offered that money through the provider, and a
  refund made in the provider's account could not be assigned to the row, only recorded a second time. Such rows
  are now booked „von Hand", tied to the payments they pay back — first those no provider can pay back, then the
  providers' ones, each newest first. Existing rows are migrated; they are tied to the payment where the order has
  only one. Run `contao:migrate`. (Block Geldflüsse)
- **A refund made in the provider's account is no longer offered again.** Until it is recorded or assigned under
  „Nachträge", the amount is no longer refundable through the provider — neither at a withdrawal nor with
  „Erstatten". (Block Geldflüsse)

## [0.3.0] – 2026-11-03

### Added

- **Chargebacks are booked.** When a payment module reports a chargeback with the payment's notification, Consho
  books it as a negative payment of the kind „Rückbuchung“, tied to the payment it took back, once per chargeback.
  A chargeback the bank reverses gets a positive row „Rückbuchung aufgehoben“. Nothing reaches the customer by
  itself: the order owes the money again, and the start page names the chargeback with the bank's reason where
  the provider gives one. The note can be acknowledged and goes away once the order is paid again or the chargeback
  is reversed. Invoice, settlement date and order status stay as they were. If the bank reverses a chargeback and
  the customer has paid again as well, in either order, a warning names the overpaid order until the money is paid back. Run
  `contao:migrate` (new table `tl_consho_provider_event`). (Block Zahlung Mollie)
- **Refunds made at the provider.** A refund made in the provider's dashboard and reported with the notification
  is named on the start page until it is dealt with. The new order operation „Nachträge“ lists chargebacks and
  such refunds. A refund can be recorded in Consho as a refund row („In Consho erfassen“) or assigned to an open
  refund row of the same amount („Einer Zeile zuordnen“). Recording books the money only; for a credit note use
  the withdrawal or the cancellation. „Von Hand erledigt“ at a refund offers the provider's refunds of that amount
  where the payment module can list them, and stores the chosen one's ID. (Block Zahlung Mollie)
- **Claiming a charged-back payment.** „Zahlung einfordern“ on the „Nachträge“ page sets the order's payment term
  to a chosen day (two weeks ahead by default) and sends the customer a payment request with the open amount, a
  link to pay online and, where the payment method has them, bank details and transfer reference. The overdue
  note and the resting of subscriptions and digital content then go by that term. (Block Zahlung Mollie)
- **Paying again after a chargeback.** The order page says that the bank charged the payment back and offers
  „Jetzt bezahlen“ for the open amount. Once the order is paid again, the customer receives „Zahlung erhalten“
  once more. (Block Zahlung Mollie)
- **For payment modules:** `NotificationResult::withEvents()` attaches chargebacks and refunds (`ProviderEvent`) to
  a notification; the core books them even when the payment was recorded before, and skips refunds it knows by
  their ID. The optional `RefundListingPaymentHandlerInterface::refunds()` lists a payment's refunds for „Von Hand
  erledigt“; an exception there leaves the plain mark. (Block Zahlung Mollie)

### Changed

- **A chargeback is not a refund.** After a full chargeback the payment state of the order is „offen“, after a
  partial one „teilweise bezahlt“ — not „erstattet“. Documents and the order page name such rows „Zurückgebucht“
  and „Rückbuchung aufgehoben“. (Block Zahlung Mollie)

### Fixed

- **„Rechnung zum Abo“ on account now asks for payment.** The mail for a follow-up order billed on account names
  the due date („Bitte überweisen Sie den Betrag bis …“) and shows the payment method's instructions, the bank
  details and the transfer reference, as the order confirmation does. When the order went on account because the
  charge through the stored payment method did not go through, the mail says so, and so does the operator's copy.
  Before, the on-account version only attached the invoice and read like a charged one. (Abo-4b, P97)
- **A follow-up order that goes on account is no longer logged as an error.** The system log lists it as
  information; it is what the fallback is for. Real failures around it stay errors. (Abo-4b)
- **A partial refund of a paid order no longer leaves money owing.** The new payment state „teilweise erstattet“
  (green in the order list, „bezahlt, teilweise erstattet“ on the order page) replaces „teilweise bezahlt“ there.
  The refunded amount no longer counts as open: the order can be set to a paid or completed status, the dashboard
  no longer lists it as unpaid, and overdue, prepayment and resting checks for subscriptions and digital content
  leave it alone. A partial payment that is partly refunded stays „teilweise bezahlt“, and so does an order with
  a chargeback that stands. Extensions with an exhaustive `match` over `PaymentState` need the new case
  `PartlyRefunded`.

## [0.2.1] – 2026-11-02

### Added

- **Refunds through the payment provider.** A payment module can now pay money back through its provider by
  implementing `RefundingPaymentHandlerInterface` (`refund()`, `refundState()`). A refund is booked first — one
  negative payment per payment paid back, newest first, the rest by hand — and the provider is asked after the
  booking is committed. A handler answers `failed` only when the provider refused; an exception means the outcome
  is unknown, and the refund stays `sending` until someone checks the provider and settles it by hand — it is never
  sent twice by itself. Payments carry the new fields `refundOf`, `payoutState` (`manual`, `requested`, `sending`,
  `done`, `failed`), `payoutReference` and `payoutCheckedAt`; refunds booked before keep an empty state. The test
  provider can refund too (option „Erstattung“). Run `contao:migrate`. (Block Zahlung Mollie)
- **Refund operations at a payment.** „Erstatten“ pays a received payment back through its provider, after a
  confirmation that names the amount and the payment method; „Erneut auszahlen“ requests a refused refund again;
  „Von Hand erledigt“ settles a refund that failed or is still waiting. The payment list shows the state of each
  refund. Who may create payments of an order may refund; who may edit them may use the other two. If the payment
  was refunded meanwhile by someone else, „Erstatten“ books nothing and says so. (Block Zahlung Mollie)
- **Withdrawals paid back through the payment method.** „Erstattung buchen“ offers the option „Über die Zahlungsart
  zurückzahlen“, preselected wherever a provider can pay back. Before anything is booked, a confirmation names the
  amount that goes back through the provider and what stays to be paid back by hand; „Jetzt zurückzahlen“ books it.
  If that amount changed in the meantime, nothing is booked. Vouchers keep their share; what no provider can take
  stays to be paid back by hand. (Block Zahlung Mollie)
- **Hourly refund check.** A cron job asks the providers about pending refunds and sends refunds that were booked
  but never sent. Two start page findings name refunds the provider refused and refunds that hang — sent without
  an answer, pending for a week, or unsent after a day because the Contao cron does not run. (Block Zahlung Mollie)
- **Payment modules can report problems with a method.** A payment handler that also implements
  `PaymentReadinessInterface` is asked about every published method of its type and answers with reason codes; the
  start page shows each as the warning „Die Zahlungsart … arbeitet nicht wie erwartet“, with the module's sentence
  from `$GLOBALS['TL_LANG']['CONSHO']['paymentReason'][<type>][<code>]`. (Block Zahlung Mollie)

### Changed

- **Withdrawal page wording.** Before everything has shipped, the end of the window reads „offene Lieferung“; the
  note under the dates starts with „Hinweis“ and says the refund is usually due within 14 days, citing the statutes as
  examples. (Block D)

### Fixed

- **A follow-up charge without an answer no longer goes „on account“ at once.** When a payment module throws while
  charging a subscription's follow-up order — no answer, a server error, a timeout — the provider may still have
  taken the money. The order now keeps its method and waits for the provider's notification like a pending charge,
  without the „Abbuchung gestartet“ mail; after 7 days without one it goes „on account“ as before. The notification
  is accepted even though the attempt never learned the provider's reference. Modules should answer `failed` only
  for a refusal and throw when the outcome is unknown (`RecurringPaymentHandlerInterface`). (Block Zahlung Mollie)
- **Long keys on the order page wrap.** Licence keys, repository tokens and other delivered texts are single words of
  several hundred characters and widened the page far beyond the screen. The order page now adds one rule to the
  document head, `:where(.content-consho-order code) { overflow-wrap: anywhere; }`, with a CSP nonce and zero
  specificity: any rule of the theme still wins.

## [0.2.0] – 2026-10-31

### Security

- **Reverse charge only across a border inside the EU, with a VAT ID from the billing country.** Until now a valid VAT
  ID and a delivery country other than the shop's were enough — a VAT ID copied from another company's imprint bought
  without tax under any address, and a delivery outside the EU counted as a border. Now the shop, the billing address
  and the delivery address have to be in the EU, billing and delivery outside the shop's country, and the VAT ID has to
  be issued by the billing country (EL for Greece). This is narrower than the law requires; where it says no, the
  order carries tax. Checkout, order and invoice apply the same rule. (Block C)
- **"Withdraw from contract" form: the confirmation can no longer be used to mail strangers.** A declaration that
  matches no order is confirmed to the address typed, with the declaration's text — which the confirmation has to
  contain. The form now has a field no person sees; filled in, the declaration is stored as before, but its
  confirmation is held back like one over the limit (back-end message, confirm by hand). The limit per address is now
  three confirmations a day instead of an hour. Part and message of a declaration made on the order page are cut to
  2,000 characters, as on the form. A customised `consho_withdrawal` template needs the new hidden field
  `consho_withdrawal_check`. (Block D)
- **Issuing a voucher and raising a balance are for administrators only.** Both create value nobody paid for, in any
  amount and for any shop of the installation; until now the right to the voucher module was enough. Editors with the
  module still see vouchers, block them and lower a balance with a negative correction. The button "Gutschein
  ausstellen" is hidden for them. (Block Wertgutscheine)
- **A guest's basket cookie is renewed when a basket is created and when the address is submitted.** A cookie the
  browser brings along is no longer taken over for a new basket, so a value planted from outside never becomes the key
  to someone's basket. The open baskets of other shops move to the new cookie, nothing is lost. (Block C)
- **VAT ID checks from the front end are limited to ten per IP in 15 minutes**: in the checkout, and when a member
  sets a VAT ID at registration or in "Persönliche Daten". Each one is a VIES query in the shop's name. Over the limit
  the check counts as unavailable: the order carries tax and "check again" stays open, as when VIES does not answer.
  Saving a member in the back end and subscription billing are not limited. (Block C)
- **New guest baskets are limited to sixty per IP in 15 minutes.** Over the limit the buy button answers with the new
  notice `too_many_baskets` and no basket is created; adding to a basket the visitor already has is not counted.
  Behind a proxy or CDN, set `TRUSTED_PROXIES` so that this limit and the one on VAT ID checks count visitors, not the
  proxy. (Block C)
- **"Benachrichtigen, wenn wieder da": at most three open wishes while the account's address is not confirmed.**
  Contao accepts any address at registration and in "Persönliche Daten", so an account could have the shop mail a
  stranger once per article. A fourth wish answers with the new result `limit`; a confirmed address lifts the limit.
  (Block G)
- **A provider notification pays only the attempt it is about, in the attempt's currency.** Until now the core
  relied on each payment module to check that a genuine notification belonged to the attempt; one that did not
  would let a notice of one payment pay another. Now the core checks it for every module. **For payment module
  authors:** `PaymentStart::redirect($url, $reference)` names the provider's reference of what it set up, and the
  core keeps it on the attempt; `ChargeResult::pending($reference)` requires it as well;
  `NotificationResult::paid($amount, $currency, $for, $reference, $mandate)` and `NotificationResult::failed($for)`
  name that reference (`$for`) and the currency. A notification about another reference, or in another currency,
  is answered with 400 and nothing is written. The reference has to be the attempt's own, not one shared by several
  attempts such as the order number. A notification that arrives for a charge before `charge()` has returned its
  reference is answered with 503, so that the provider sends it again. The attempt keeps the start reference after
  the payment; the payment's own reference stays on the payment. (Block C)
- **The return from a payment provider opens the order for one day only.** The return address stays in the provider's
  records and the browser history; until now every call handed out a new link to the order page. After a day the
  buyer lands on the order page without it and can request a new link to the order's address. (Block C)
- Dashboard, setup, tax report, the configuration notes and the setup button deny access when no security service
  is available, instead of granting it. In a normal installation nothing changes.
- The note on several shop configurations now also says that back end rights apply to every shop: whoever may open a
  Consho module sees and edits its records in all shops. (Block I)

### Added

- **Name at VIES on the order** (`tl_consho_order.vatIdName`): the name VIES returned for the VAT ID, where the member
  state gives one out, shown in the tax section next to the consultation number. It is not compared with the address;
  it is there for the operator to check. Included in the data export, removed on anonymisation. Run
  `contao:migrate`. (Block C)
- **Several buttons per delivered item on the order page**: a delivery module passes further actions as
  `DeliveredItem::$moreActions` (name => caption), after the first one in `action`. Each runs through `act()` under the
  same checks. The order page template gets the list `item.actions`; a customised `consho_order` template that still
  reads `item.action` shows only the first button. (LZ-1)

## [0.1.18] – 2026-10-30

### Added

- **Verified VAT ID → net price groups.** A new switch per shop in the customer group section, off by default. When it
  is on, a member whose VAT ID VIES confirms is added to the net price groups of every shop with the switch on — on
  registration, when saving "Personal data", when the member is saved in the back end, and when an account created
  from a guest order is opened. Groups are only ever added, never taken away; the member shows when this happened.
  Saving the member in the back end confirms these groups as assigned by hand. The checkout never assigns a group: a
  VAT ID typed there belongs to the order. (Block C)
- **The VIES result is kept on the member**: status, time, consultation number, and now also the shop VAT ID the query
  was made with (`consho_vatIdRequester`) and the VAT ID it was made for (`consho_vatIdChecked`). Registration,
  personal data and the back end check the VAT ID; a result for the same VAT ID and the same requesting VAT ID holds
  twelve months, a changed VAT ID is checked again. The checkout reuses it for the member's own VAT ID, except for an
  order with reverse charge, which needs a result from the same day; a fresh check there and in the subscription run
  is written back to the member. An account created from a guest order takes over the order's verdict, without a
  time, so the next check that needs one asks VIES again. (Block C)
- **Dashboard notice** when members who received net price groups through a verified VAT ID no longer have a valid
  VAT ID. (Block C)
- **The checkout links its earlier steps**, so a customer can go back to the address or shipping step without the
  browser's back button. Later steps stay plain text. (Block C)
- **A VIES check that could not be completed is logged** with its reason (timeout, a `userError` such as
  `MS_MAX_CONCURRENT_REQ`, or a member state that is down) and the country of the VAT ID. (Block C)

### Changed

- **Reverse charge needs a VIES result from the day of the purchase**, for guests as well. A basket that kept a valid
  result from an earlier day is checked again on the next step of the checkout or on the buy click; where the answer
  changes the amounts, the buy click returns to the review. (Block C)
- **A new shop comes with five order statuses** — new, paid, shipped, completed, cancelled — with their flags set and
  titles in the back end language. They can be renamed, reordered or extended like any other status. (Block A)
- **Records in use explain why they cannot be deleted**: the greyed-out delete button carries a tooltip on every
  table that blocks deleting a record in use, not only on shipping and payment methods. (Block A)
- **Back end:** the tax mode of shipping methods and the fee tax mode of payment methods are drawn as switches; the
  order statuses, number ranges, tax rates, shipping prices and property values get their own icons in the list, the
  prices of a product a price tag, stock movements and voucher bookings a history icon, correcting a voucher's
  balance a scale, the positions of a withdrawal the child-records icon in blue; the number range for orders is labelled "Order number". In the customer list each
  icon shows one tooltip, and the greyed-out account icon of a guest reads "Guest order". "Purchase" and "Purchase
  lists" stand in the header of the stock module instead of behind ⋯; stock movements and voucher bookings offer only
  their details, without a "move" that could never be used. On the withdrawal page the right column of "Declaration
  and deadlines" no longer sits one line lower than the left. (Block A)
- **Subscriptions: one "History" page** per subscription lists its cancellations and pauses together, newest first,
  each with a link to its record; a decision whose mail did not go out can be sent again from there. It replaces the
  two separate row buttons for cancellations and pauses. "Pause" shows a pause icon and comes first, the purchase
  order a shopping cart and stands before the details. The list opens with a "Status" column — an eye, green while
  the subscription is active, grey otherwise, with the state as tooltip — instead of the "State" column, shows the
  start next to the other dates, and shows dates without the time. (Abo)
- **Order list: fewer buttons per row.** Items, payments, deliveries, withdrawals, complaints and edit stay in the
  row; documents, entitlements, legal texts, details, resending the confirmation, the payment term and versions move
  to the ⋯ menu. "Documents" carries its label, and the entitlements of an order and the keys of a product show their
  lock icon again instead of an empty button. The items of an order carry the child-records icon in orange; their
  list no longer offers adding or moving a line, which a back-end user could do before although it changed neither
  the totals nor the invoice. The payment signal of a paid order reads "Zahlung: erfolgt" ("Payment: received").
  (Block A)

## [0.1.17] – 2026-10-27

### Fixed

- **"Invoices issued by" accepts only Consho, an installed module or off.** A write outside the back end, for example
  through a console command, could store any name there; the shop then waited for a module that does not exist.
  A module that was chosen and later removed stays selectable, as before.

## [0.1.16] – 2026-10-27

### Added

- **Who issues the invoices.** A new setting in the shop configuration, "Invoices issued by", with three positions:
  Consho (the default, as before), an invoicing module, or off. In every position Consho records the invoice data of
  each order, with its payment term, so payment reminders, the OSS report, withdrawals and the address lock work the
  same way. With "off" no invoice number is drawn and no invoice is attached; the invoices are made outside Consho.
- **Extension point for invoicing modules** (`InvoiceProviderInterface`, tag `consho.invoice_provider`). A module says
  per shop whether it issues the invoices itself (it receives each document after the purchase is committed and
  reports its own number) or passes Consho's invoices on, and whether it sends them to the customer itself. A
  cancellation or correction follows whoever issued its invoice. Documents that did not reach the module are offered
  again by `consho:document:verify --retry`; where Consho sends the module's documents, each one issued on that retry
  goes to the customer in a mail of its own, with the PDF attached. The retry leaves documents written in the last
  five minutes to the purchase that is still handling them.
- **Findings** `invoicingOff` (a note), `invoiceProviderMissing` and `externalInvoiceFailed` (warnings).

### Changed

- **`tl_consho_document.documentNumber` may be NULL.** A document Consho did not number has no number of its own;
  modules that read the column should expect NULL rather than an empty string. New columns `issuer`, `externalId`
  and `externalState`.
- **Mails attach an invoice only where Consho sends it.** Where a module sends the invoice or invoicing is off, the
  order confirmation says the invoice comes separately, and the other mails neither attach nor name it. Without an
  invoice number the payment reference is the order number.
- **Order page and document list.** The order page lists documents with a number only and offers a module's document
  as PDF. The back end's document list marks invoice data that was not issued and documents waiting for the module.
  Where Consho does not send the invoice, the payment change box and its notice say the invoice comes separately,
  and the payment reference falls back to the order number.
- **Readiness follows who numbers the invoices.** Invoice and cancellation number ranges, the invoice sender, the
  e-invoice details, the reverse charge note, the delivery period and the refund ranges are required only where
  Consho numbers the shop's invoices. The order number range stays required.

## [0.1.15] – 2026-10-27

### Added

- **Date of birth in the checkout.** Where the chosen shipping method checks the age against a date of birth and the
  basket has an age limit of 16 or 18, the shipping step shows a date field. A logged-in member finds it filled from
  the account. The order keeps the date only where it was asked for.
- **Protected order page.** A new finding `orderPageProtected` warns when the order page of a shop with guest checkout
  is protected, on its own or from a parent page: a guest opening it from the confirmation mail gets "access denied".
  Without guest checkout the order page follows the rule of the customer pages (`customerPageLocksOut`,
  `loginPageMissing`).

### Removed

- **`tl_consho_shop.currency`.** The single currency of the shop configuration, out of the form since the currency
  moved to the start page, is no longer defined. `contao:migrate --with-deletes` drops the column; check with
  `--dry-run` first. Updating from a version without the currency on the start page: run `contao:migrate` once
  without `--with-deletes` first, so the currency is copied before the column goes.

### Changed

- **VAT ID checked per subscription period.** A subscription bought with reverse charge checks the customer's VAT ID
  at VIES for every follow-up order and stores the result on the order. An invalid VAT ID bills that order with VAT
  and raises the new finding `subscriptionVatIdInvalid`; when VIES cannot be reached, the reverse charge of the
  purchase stays and the system log says so.
- **Tax class change keeps gross prices.** When a product's tax class changes, its price rows entered as gross keep
  their gross amount and get a new net amount at the new rate; rows entered as net keep their net amount. A message
  names the converted prices, and the rows that could not be converted because a tax rate or the home country is
  missing.
- **"Cancel contracts here" protected from a parent page.** `cancellationPageMissing` also reports a cancellation page
  that is not protected itself but sits below a protected page.

### Fixed

- **Amounts in the messages of "Process withdrawal".** A refused delivery share, value compensation or voucher share
  names the most allowed as an amount in the backend's language ("17,80 €", not "17.80"), the quantity left as a
  quantity. A delivery share that is not a number no longer fails with an error but names the most allowed.
- **Remaining tax on the order page and in the order confirmation.** With a single-purpose voucher both state the tax
  it already carried and the remaining tax, as the invoice does — from the invoice once there is one, before that from
  the payments.
- **Full withdrawal before the invoice.** When everything is withdrawn from an order that has no invoice yet, the
  refund issues the invoice and cancels it at once; both go out with the refund mail. The OSS report takes the sale
  back by the cancellation, where it used to keep counting it.
- **Single-purpose vouchers in the basket.** The basket counts what such a voucher may pay after the cart rule's
  discount, as the checkout does, and no longer shows it covering more than the checkout then takes.

## [0.1.14] – 2026-10-27

### Added

- **Customer account from a guest order.** The order page of a guest order offers "Create customer account". The shop
  sends a mail to the address of the order with a link to set the password; the account opens with that password, joins
  the shop's customer group and shows the guest orders under the confirmed address. Billing and delivery address, phone,
  VAT ID and language come from the order; the username is the e-mail address. An address that already has an account
  gets a mail naming it, with a link to "Lost password". Accounts without a password are deleted after 24 hours.
  Needs the new start point field `consho_passwordPage`: a published, unprotected page with Contao's "Lost password"
  module below that start point. Without it the order page offers no account, and the note `accountPasswordPageMissing`
  names the start points. Addresses longer
  than 64 characters get no offer, as the username field holds 64. (K1)
- **Single-purpose vouchers.** A voucher product has the new switch "Single-purpose voucher". Its sale is taxed in the
  shop's country at the rate of its tax class, and the voucher keeps that class, rate and country. It pays only for
  articles of the same tax class, taxed in the shop's country at the same rate, after cart discounts — not shipping,
  payment fees or other vouchers. Single-purpose vouchers are applied first, multi-purpose ones take the rest. A
  voucher with nothing to pay for says so in the basket and at checkout, and so does one whose rate has changed since
  its sale. Without a rate (a "not taxable" class, rate 0) or under reverse charge the voucher is issued as a
  multi-purpose one; the configuration check warns about a single-purpose voucher in a "not taxable" class. The
  invoice shows the lines in full and, below the VAT, the tax each single-purpose voucher already carried and the VAT
  that remains; the e-invoice states it as a document allowance at that rate. Refunds onto such a voucher take their
  share of the tax back; cancellations and invoice corrections state it with the opposite sign. A withdrawal refunds
  onto a single-purpose voucher no more than the withdrawn articles it can pay for; the rest goes to the payment method. New columns on
  `tl_consho_product`, `tl_consho_order_item`, `tl_consho_voucher` and `tl_consho_payment`; run the migration.
  Snapshot formats 12 and 13; invoices issued earlier print exactly as before. (EZ)

### Changed

- **Invoices paid in advance say so.** An invoice issued before shipping whose customer pays before the goods go out
  (prepayment, online payment, vouchers) now carries the note that it covers an advance payment and that delivery
  follows receipt of payment, next to the expected delivery period. Purchases on account and cash on delivery get no
  note. Snapshot format 11; invoices issued earlier print exactly as before. (L-1)

### Fixed

- **Links in mails find the right start point when the order's language has none.** A shop without a start point in
  the language of an order now links to its language fallback start point, as Contao serves it, instead of the one
  with the lowest ID. Published start points come before unpublished ones, so a start point taken offline no longer
  leads to dead links. Applies to every mail and back-end action that links into the shop for an order or
  subscription.

## [0.1.13] – 2026-10-25

### Neu

- **Hinweis „Preissenkung als Aktion".** Hat ein Artikel neben dem Basispreis eine billigere Preiszeile mit „Gültig
  ab", aber ohne „Gültig bis", zeigt der Shop sie dauerhaft als Aktion mit Streichpreis. Ist eine dauerhafte Senkung
  gemeint, wird die alte Zeile mit „Gültig bis" beendet. Der neue Hinweis `priceCutAsPromotion` zählt solche Artikel,
  auch wenn die billigere Zeile erst später beginnt.
- **Warnung „kein Weg zum Kundenkonto" auch ohne Gastbestellung.** Ist „Bestellung ohne Konto" aus, braucht jeder Kauf
  ein Kundenkonto. Fehlt ein Registrierungsmodul, das neue Konten freischaltet und die Anmeldung erlaubt, warnt
  `registrationPathMissingNoGuests` — bisher prüfte Consho das nur für Shops mit Abos. Es bleibt eine Warnung und sperrt
  den Checkout nicht: Wer die Kundenkonten selbst anlegt, braucht keine Registrierung.

## [0.1.12] – 2026-10-24

### Geändert

- **Einzelne Checkboxen als Schiebeschalter.** In allen Consho-Masken erscheint jede einzelne Checkbox als
  Ein/Aus-Schalter, etwa „Veröffentlicht", „Steuer im Bestimmungsland" oder „Bestand führen". Es bleiben Checkboxen:
  Speichern und Tastatur verhalten sich wie bisher. Ein schreibgeschütztes Feld, etwa in einer gesperrten Bestellung,
  ist blass und lässt sich nicht anklicken. Gruppen von Checkboxen und Consho-Felder in Contaos eigenen Masken (Seite,
  Modul) bleiben unverändert.
- **Hilfetext der Nachnahmegebühr nennt die EU-Regel.** Für SEPA-Überweisung, SEPA-Lastschrift und Verbraucherkarten
  darf in der EU kein Entgelt verlangt werden, für andere Zahlungsmittel höchstens die eigenen Kosten (Art. 62
  Richtlinie (EU) 2015/2366, Art. 19 Richtlinie 2011/83/EU). § 270a BGB und § 56 Abs. 3 ZaDiG 2018 stehen als Beispiele
  für die Umsetzung in Deutschland und Österreich darunter.

### Neu

- **Insert-Tags `{{consho_cancellation_link}}` und `{{consho_cancellation_url}}`** — der Link zur Seite „Verträge hier
  kündigen" des Startpunkts, etwa für die Fußzeile; Text „Verträge hier kündigen" in der Sprache der Seite oder ein
  eigener als Parameter. Leer außerhalb eines Shops, ohne die Seite oder wenn sie nicht erreichbar ist.
- **Lieferadresse und UID-Nummer in „Persönliche Daten".** Die Felder der Lieferadresse und die UID-Nummer lassen sich
  im Modul „Persönliche Daten" und in der Registrierung auswählen, wie Contaos eigene Adressfelder. Sie erscheinen unter
  eigenen Überschriften („Lieferadresse", „Umsatzsteuer"), und ihre Bezeichnungen tragen den Zusatz „(Lieferadresse)",
  damit sie in der Feldauswahl neben Contaos gleichnamigen Feldern unterscheidbar sind. Der Checkout füllt sie wie bisher vor und prüft die
  UID-Nummer bei jedem Kauf. Damit Kunden sie pflegen können, die Felder im Modul auswählen.
- **Keine Anrede mehr in der Lieferadresse des Mitglieds.** Der Checkout fragt sie nicht ab und keine Bestellung
  übernimmt sie; das Feld ist aus der Mitgliedermaske verschwunden. Bereits erfasste Werte bleiben gespeichert und
  erscheinen weiter in Auskunft und Löschung.

### Behoben

- **Gesperrte Auswahllisten und Checkboxen ließen sich umstellen.** In einer Kündigung konnten Quelle, Art, Status
  (nach der Entscheidung) und „Frühester Termin angewandt" im Browser geändert werden; gespeichert wurde die Änderung
  nicht, sie sah aber übernommen aus. Diese Felder sind jetzt ausgegraut und nicht bedienbar. Dasselbe gilt für den
  UID-Prüfstatus im Mitglied.

## [0.1.11] – 2026-10-24

### Geändert

- **Dezimalzahlen in den Masken in der Schreibweise der Backend-Sprache.** Mengen, Maße, Gewichte und Steuersätze
  erscheinen ohne die Nullen der Datenbankspalte und mit dem Dezimaltrennzeichen der Sprache: „1" statt „1.0000",
  „2,5" statt „2.5000". Beträge zeigen mindestens zwei Stellen: „25,00". Der Betrag in Preis- und Versandpreismaske
  behält seine Stellen und bekommt das Trennzeichen der Sprache. Eingeben lässt sich weiterhin mit Komma
  oder Punkt. Speichern ohne Änderung legt keine neue Version an.
- **Brutto oder Netto als Schalter.** In der Preismaske und bei den Versandpreisen stehen die beiden Optionen als ein
  Schalter mit zwei Hälften statt als zwei Radio-Buttons.

### Behoben

- Der Betrag einer Zahlung nimmt ein Dezimalkomma an und wird als Zahl geprüft. Bisher wurde ein Komma dort nicht
  in einen Punkt umgewandelt.

## [0.1.10] – 2026-10-22

### Geändert

- Am Widerruf heißt das Feld „Widerrufsfunktion offen bis" jetzt **„Fensterende"**, ohne Versand mit „noch keines,
  solange Ware aussteht". Seit 0.1.9 schließt die Widerrufsfunktion dort nicht mehr, ein späterer Widerruf wird als
  „nach Fensterende eingegangen" markiert. Der Hinweis darunter und die Hilfe zu Widerrufsfrist und Zustellpuffer in
  der Shop-Konfiguration sagten noch „die Funktion schließt" und sind angepasst. (Block D, 6.2)

## [0.1.9] – 2026-10-22

### Geändert

- **Das Widerrufsformular nimmt jede Erklärung an.** Passen Bestellnummer und E-Mail-Adresse zu keiner Bestellung,
  wird der Widerruf trotzdem gespeichert, als „nicht zugeordnet" mit eigener Nummer (`W-00042`), und an die
  eingegebene Adresse bestätigt — ohne Bestelldaten. Bisher hieß es „nicht gefunden", und nichts wurde gespeichert;
  § 356a BGB und § 13a FAGG verlangen aber nur Name, Angaben zum Vertrag und die Adresse für die Bestätigung. Die
  Seite antwortet in jedem Fall gleich: ohne Nummer (sie steht in der Mail), ohne „Bestätigung nicht versandt", und
  auch eine Bestellung ohne Widerrufsrecht wird nicht mehr mit „nicht mehr möglich" beantwortet, sondern nicht
  zugeordnet gespeichert. Gegen Mails an fremde Adressen: höchstens 3 je Adresse und 20 je Shop pro Stunde,
  gespeichert wird immer; die Grenze steht als Warnung im Log. (Block D, W2 revidiert)
- **Nach dem Ende des Widerrufsfensters bleibt der Widerruf möglich.** Das Fenster rechnet ab Versand, die Frist ab
  Erhalt — eine Ablehnung konnte eine rechtzeitige Erklärung abweisen. Die Bestellseite behält die Schaltfläche und
  sagt „Nach unseren Daten ist die Frist abgelaufen. Der Widerruf wird entsprechend geprüft."; der Widerruf wird
  gespeichert, bestätigt und „nach Fensterende eingegangen" markiert. Abgelehnt wird weiter, was nicht an der Zeit
  hängt: Frist 0, storniert ohne Versand, Abo-Folgebestellung, freigegebene digitale Inhalte. (Block D, 6.2)
- `consho:document:verify` erklärt sich als unumkehrbar (`irreversible` im `#[AiContract]`): Mit `--retry` legt er
  Rechnungen ins Archiv, und eine archivierte Datei wird nie überschrieben. Ab contao-ai backend v0.22.1 läuft er
  deshalb nicht im Backend-Chat, sondern über `contao-ai-cli ext run`.

### Hinzugefügt

- **„Bestellung zuordnen"** für nicht zugeordnete Widerrufe im Backend: Bestellnummer, vorbelegt mit der
  eingegebenen; nur im Shop des Widerrufs, nur einmal, nur mit dem Recht, die Bestellung zu bearbeiten. Daneben
  **„Ohne Bestellung abweisen"** mit interner Begründung, ohne Mail — für Einträge, die zu keiner Bestellung gehören.
  Die Liste zeigt „nicht zugeordnet" und „nach Fensterende", die Startseite einen eigenen Befund, das Dashboard
  zählt sie bei „Zu entscheiden". (Block D, 6.1)
- **Nicht zugeordnete Widerrufe werden nach drei Jahren anonymisiert** (ab Ende des Eingangsjahres, täglicher Cron,
  in jedem Shop); die Auskunft findet sie über die E-Mail-Adresse. (Block D, 6.1)
- **Insert-Tags `{{consho_withdrawal_link}}` und `{{consho_withdrawal_url}}`** — der Link zur Seite
  „Widerrufsformular" des Startpunkts, etwa für den Footer; Text „Vertrag widerrufen" in der Sprache der Seite oder
  ein eigener als Parameter. (Block D, 6.1)

### Behoben

- Offene Widerrufe eines **gelöschten Shops** verschwanden aus dem Befund auf der Startseite, obwohl die Erstattung
  weiter geschuldet ist. Sie erscheinen jetzt als allgemeiner Befund mit der alten Shop-ID — in der Einrichtung
  damit bei jedem Shop. (Block D, 6.1)
- **Freie Schlüsselcodes gehen beim Löschen eines Artikels in den Papierkorb.** Bisher wurden sie endgültig
  gelöscht — „Wiederherstellen" brachte den Artikel mit leerem Vorrat zurück, die gekauften Codes waren weg. Jetzt
  stehen sie im selben Eintrag wie der Artikel und seine Varianten.

## [0.1.8] – 2026-10-22

### Behoben

- **Die Adressvorlage der Produktseite verlangt jetzt `{alias}`.** Bisher genügte auch `{sku}` allein — die
  Artikelnummer ist aber weder eindeutig noch Pflicht: Zwei Hauptprodukte mit derselben Nummer bekamen dieselbe
  Adresse, und nur eines war darunter erreichbar; ein Produkt ohne Nummer hatte keine. `{sku}` bleibt neben
  `{alias}` erlaubt, etwa `{sku}/{alias}`. Eine gespeicherte Vorlage ohne `{alias}` fällt auf die Vorgabe zurück
  und erscheint als Befund. Hilfetexte nennen die Regel. (Block B, 4.2)

## [0.1.7] – 2026-10-22

### Geändert

- Das Feld für den Pfad einer Landingpage heißt „Alias" wie bei Produkt, Hersteller und Seite (vorher „Adresse").

## [0.1.6] – 2026-10-22

### Geändert

- **Die Arten am Produkttyp heißen jetzt Ware, Digitales, Dienstleistung und Wertgutschein** (vorher „körperliche
  Ware" und „digital"), englisch Goods, Digital content, Service, Gift voucher — in Produkttyp, Bestellposition, Abo,
  Hilfetexten und im Befund „Produkt passt nicht zu seiner Art", der jetzt „hat laut Produkttyp die Art …" sagt;
  der Befund „Körperliche Produkte ohne Hersteller" heißt „Waren ohne Hersteller".
  Gespeichert wird weiter `physical`/`digital`/`service`/`voucher`.

## [0.1.5] – 2026-10-21

### Hinzugefügt

- **Lieferscheine**: „Als versandt melden" stellt für das Paket einen Lieferschein aus — einen je Lieferung, also
  auch je Teillieferung, mit eigener Nummer. Er nennt Lieferadresse, Versanddatum, Versanddienst und Sendungsnummer,
  die Positionen dieses Pakets mit Menge und Artikelnummer und unter „Folgt separat" die noch offenen Artikel; keine
  Preise. Nur wo der Shop einen Nummernkreis „Lieferscheinnummer" hat — ohne ihn bleibt alles wie bisher. Nur
  physische Ware: die elektronische Freigabe und Abo-Folgebestellungen bekommen keinen. Im Backend als „Lieferschein"
  an der Lieferung und in der Belegliste; nicht als Anhang der Mail „Versendet", er liegt dem Paket bei, und nicht an
  die Buchhaltungsmodule — er trägt keinen Betrag. (dev#2)

### Behoben

- **Hilfetexte sprachen noch von „Gutschrift" und schlugen „GS-" vor**: Die Meldung zum geteilten Präfix eines
  Nummernkreises und das Feld „Bezieht sich auf" am Beleg nennen jetzt die Rechnungskorrektur und das Präfix „RK-",
  das auch die Einrichtung anlegt; im Englischen „invoice correction" statt „credit note". (Entscheidung F2)
- **Der Hinweis „wird so nicht angeboten" in der Preismaske** verwies auf einen Abschnitt „Digitale Auslieferung und
  Verkauf"; er heißt „Auslieferung und Gültigkeit".
- **Ein Storno über den Status ließ die Rechnung stehen**: Ein Status mit „Storniert" stellt jetzt zur offenen
  Rechnung einen Stornobeleg aus, in derselben Transaktion wie die übrigen Rücknahmen, abgelegt nach dem Commit —
  über „Mehrere bearbeiten" am Ende der Anfrage, damit auch die Buchhaltungsmodule ihn bekommen. Abgelehnt wird der
  Status, wenn schon eine Rechnungskorrektur besteht (sie würde doppelt gutgeschrieben) oder der Shop keinen
  Nummernkreis für Stornos hat; eine schon stornierte Bestellung nicht. Keine Mail an den Kunden. (dev#1)

## [0.1.4] – 2026-10-17

### Behoben

- **Fehlende Beschriftungen in der Maske** ([#2](https://github.com/webwerkwien/contao-consho-bundle/issues/2)):
  `conshoSort` und `conshoPerPage` an der Produktliste zeigten ihre Feldnamen, ebenso `conshoSteps` am Checkout und die
  Felder von Lieferpositionen, Verfügbarkeitsmeldungen und Widerrufspositionen. Jetzt beschriftet, auf Deutsch und
  Englisch; ein Test verlangt das für jedes Eingabefeld, das Consho anlegt.
- **Ein neuer Nummernkreis scheiterte an `Duplicate entry '1-order'`**
  ([#3](https://github.com/webwerkwien/contao-consho-bundle/issues/3)), sobald der Shop schon eine Bestellnummer hatte:
  Contao legt bei „Neu" sofort einen Entwurf an, und dessen Art stand auf „Bestellnummer". Die Art ist jetzt leer, bis
  sie gewählt wird; zwei Bestellnummern im selben Shop bleiben ausgeschlossen. `contao:migrate` stellt die Spalte um.

## [0.1.3] – 2026-10-17

### Geändert

- **Der Mailschlüssel kommt ohne Handarbeit aus `APP_SECRET`:** Fehlt `CONSHO_SECRET_KEY`, leitet Consho den Schlüssel
  für SMTP-Passwörter per HKDF aus dem `APP_SECRET` ab, das Contao bei der Installation selbst anlegt. Ein eigener
  `CONSHO_SECRET_KEY` hat Vorrang; ist er gesetzt und falsch, gibt es einen Fehler statt eines stillen Rückfalls. Ein
  Wechsel der Quelle macht die gespeicherten Passwörter unlesbar — Einzelheiten in `docs/rollout.md`. (Nachlese Stufe 2, N2)
- **Die Einrichtungsseite prüft auch unveröffentlichte Startpunkte:** Ein Shop in Vorbereitung meldete bei „Shopseiten"
  und „Rechtstexte" erledigt, obwohl nichts angelegt war. Jetzt stehen die Befunde dort, mit dem Zusatz, dass sie
  nichts sperren; „Fehlende Shopseiten anlegen" und die Links gelten für jeden Startpunkt des Shops. „Bereit",
  Startseite und Checkout bleiben bei den veröffentlichten. (Nachlese Stufe 2, N1)

### Behoben

- **Der Link „Shop-Konfiguration anlegen" auf der Einrichtungsseite** führte ohne Anfrage-Token auf Contaos Seite
  „Ungültiges Token". (Nachlese Stufe 2)
- **Absendername und Testmail mit Contaos Eingabekodierung:** Ein Absendername wie „Müller & Co" kam in jeder Kundenmail
  als `Müller &amp; Co` an, die Testmail zeigte Klammern im Titel als `&#40;…&#41;`. Beides geht jetzt dekodiert hinaus.
  (Nachlese Stufe 2)
- **Fehlalarm „Bestellung scheitert an der Steuerberechnung" für EU-Länder:** Mit „Steuer im Bestimmungsland" aus rechnet
  Consho EU-Privatkunden mit dem Satz des Shoplands; die Prüfung verlangte trotzdem einen Satz je Lieferland. (Nachlese Stufe 2)
- **Jede Anfrage baute die Zahlungs- und Kündigungsdienste mit**, über zwei Listener am Ende der Anfrage — bis hinunter
  zum Mailschlüssel. Jetzt erst, wenn eine Zahlung oder Kündigung wirklich zu bearbeiten ist. (Nachlese Stufe 2)
- **Mehrzeilige Texte eines Auslieferungsmoduls auf der Bestellseite** liefen in eine Zeile (etwa der zweizeilige
  Composer-Zugang des Lizenz-Pakets). (Nachlese Stufe 2)

## [0.1.2] – 2026-10-16

### Behoben

- **Ohne `CONSHO_SECRET_KEY` brach Contaos Nachlauf nach der Installation ab** (`contao-setup`, also auch der
  Contao Manager): Der Mailschlüssel wurde schon beim Anlegen des Dienstes geprüft, und Consho legt ihn bei jeder
  Anfrage und jedem Konsolenbefehl an. Jetzt erst, wenn wirklich ein Passwort ver- oder entschlüsselt wird, mit einer
  Meldung, die die Variable nennt und sagt, wie man einen Schlüssel erzeugt. Für SMTP-Zugangsdaten bleibt der
  Schlüssel nötig: `CONSHO_SECRET_KEY` in der `.env.local`, 32 zufällige Bytes base64-kodiert.

## [0.1.1] – 2026-10-16

### Behoben

- **Ließ sich neben einer aktuellen Contao-Installation nicht installieren:** Consho verlangte `brick/math ^0.20`,
  frische Installationen haben aber 1.0 (über Contaos Anmelde-Pakete). Jetzt `^0.20 || ^1.0`; 1.0.0 ist laut
  Hersteller unverändert gegenüber 0.20.0, die Suite läuft gegen beide.

## [0.1.0] – 2026-10-16

Erste veröffentlichte Version. Jeder Eintrag beschreibt den Stand zu diesem Release; Korrekturen an
noch nicht Ausgeliefertem sind in den jeweiligen Eintrag eingeflossen. Der Bauabschnitt steht in
Klammern am Ende (die Spezifikationen dazu gehören zum Entwicklungsrepo und sind nicht veröffentlicht;
die Betriebsanleitung `docs/rollout.md` schon).

### Hinzugefügt

- Grundgerüst des Bundles: Composer-Paket, Bundle-Klasse, Contao-Manager-Plugin, DI-Konfiguration
- Testaufbau mit PHPUnit 10 und PHPStan 2 auf Level 6
- Shop-Konfiguration (`tl_consho_shop`) mit Backend-Modul
- Auswahlfeld `consho_shop` auf Contao-Startpunkten — n Startpunkte zu 1 Shop
- `ShopResolver`: löst eine Seite zur zugehörigen Shop-Konfiguration auf
- Rollout-Anleitung unter `docs/rollout.md`

#### Block A — Fundament und Datenmodell

- Eigenschaftsgruppen und -optionen (`tl_consho_property_group`, `tl_consho_property_option`), Zusatzfelder (`tl_consho_custom_field`) und Produkttypen (`tl_consho_product_type`); Eigenschaften sind das einzige Filterkriterium, Zusatzfeldwerte liegen am Produkt (A-2)
- Produkte und Varianten in einer Tabelle (`tl_consho_product`) mit eigenen Zuordnungstabellen zu Shop, Eigenschaften und Variantenachsen (`tl_consho_product_shop`, `tl_consho_product_property`, `tl_consho_product_option`); keine Varianten von Varianten (A-2)
- Automatische Alias-Erzeugung für Produkte und korrekte Beschriftung neu angelegter Datensätze im Backend (A-2)
- Steuerklassen und Steuersätze je Land und Zeitraum (`tl_consho_tax_class`, `tl_consho_tax_rate`), benannt nach Warengruppen; der gültige Satz wird nach Land und Datum aufgelöst, „gültig bis" schließt den letzten Tag ein, und ohne konfigurierten Satz schlägt die Auflösung fehl, statt 0 % anzunehmen (A-3)
- Lieferländer eines Shops aus der Whitelist und den verwendeten Steuerklassen abgeleitet, mit Bericht statt stiller Entfernung bei fehlendem Steuersatz; Befehl `consho:tax:diagnose` (A-3)
- Preistabelle (`tl_consho_price`) je Produkt, Kundengruppe, Währung und Mengenschwelle mit gespeichertem Nettopreis; Gültigkeit mit Uhrzeit, Ende exklusiv wie `tl_content.stop` (A-4)
- Preisauflösung nach Spezifität (Kundengruppe und Staffel, Kundengruppe, Staffel, Listenpreis) mit Herkunftsangabe je Preis, Grundpreis nach Preisangabenverordnung; eine Variante ohne eigenen Preis erbt das gesamte Preisset des Hauptprodukts (A-4, A-4b)
- Listenpreis-Projektion (`tl_consho_product_list_price`) für Filterung und Sortierung: hält sich nach jeder preisrelevanten Backend-Änderung selbst aktuell, ein minütlicher Cron schaltet Gültigkeitsgrenzen um; `consho:price:rebuild` schreibt und entfernt, `consho:price:verify` meldet Abweichungen in beide Richtungen, ebenso ein Befund auf der Backend-Startseite (A-4, A-4b)
- Lieferadresse und USt-IdNr. am Mitgliedskonto, unveränderliches Adress-Wertobjekt, eingefrorene Bestelladresse; verlustfreie Normalisierung von Adressen und Telefonnummern (E.164), ohne Namen anzutasten (A-5)
- USt-IdNr.-Prüfung gegen VIES mit drei Ergebniszuständen (gültig, ungültig, nicht prüfbar) und qualifizierter Anfrage mit Bestätigungsnummer als Nachweis, sofern der Shop eine eigene USt-IdNr. hinterlegt hat (A-5)
- Frei benennbare Bestellstatus mit Systemflags je Shop (`tl_consho_order_status`) und Nummernkreise mit Sperrvergabe statt `SELECT MAX` (`tl_consho_number_range`) (A-6)
- Bestellungen und Positionen (`tl_consho_order`, `tl_consho_order_item`) mit eingefrorenen Werten (Preis, Steuersatz, Adresse, USt-Prüfung), angelegt beim Kaufklick; eine einzige Stelle erzeugt sie und erkennt Reverse Charge (A-6)
- Zahlungen und Lieferungen als eigene Datensätze (`tl_consho_payment`, `tl_consho_delivery`, `tl_consho_delivery_item`), Zahl- und Lieferstatus daraus abgeleitet; eine Bestellung mit Beleg oder Zahlung ist gegen Änderung gesperrt (A-6)
- Belege (`tl_consho_document`) als unveränderliche Snapshots, nummeriert erst nach bestandener Prüfung; Bestellsprache am Datensatz und gehashte, zweckgebundene Bestell-Token (`tl_consho_order_token`) (A-7)
- Mails zu Bestellbestätigung, Zahlungseingang und Storno, im Template Studio bearbeitbar, an Kunde und Betreiber jeweils in deren Sprache; Mail-Transporte (`tl_consho_mail_transport`) von mehreren Shops nutzbar, Zugangsdaten verschlüsselt mit einem Schlüssel aus der Umgebung, Zustellbarkeitsprüfung über SPF/DMARC-Ausrichtung (A-8)
- Konfigurationsbefunde auf der Backend-Startseite (u. a. fehlende Steuersätze, geteilte USt-IdNr., Shop ohne Mail-Transport), zur Kenntnis nehmbar mit Rückkehr bei geändertem Zustand (`tl_consho_acknowledgement`) (A-9)
- Dreigeteiltes Backend-Menü (Tagesgeschäft, Stammdaten, Einrichtung), Bestellliste mit Status-, Zahlungs- und Liefersignal und durchgängig stabiler Sortierung (A-9)
- Filter- und Sortierzustand einer Liste in einem einzigen, sortierstabilen Adressparameter (`cq`), per `robots.txt` von der Indexierung ausgenommen (A-10)
- Kennzeichnung körperlicher Ware am Produkttyp, Hersteller mit verantwortlicher Person in der EU (`tl_consho_manufacturer`), Hersteller- und Sicherheitsfelder am Produkt mit Vererbung an Varianten; Befunde für fehlende Angaben (A-11)
- GTIN-Prüfung per Prüfziffer, Felder für GTIN, Herstellerteilenummer und Altersfreigabe, Hinweis bei doppelter GTIN; Produktmaske in sieben Reitern nach Arbeitsschritt mit sortierbaren Bildern (A-12)

#### Block B — Katalog-Frontend

- Seitentyp `consho_product` mit Pfadvorlage (Platzhalter `{alias}`, `{sku}`, `{manufacturer}`, `{type}`), beim Speichern geprüft, eine am Backend vorbei gespeicherte ungültige Vorlage als Warnung auf der Backend-Startseite; jede Produktadresse entsteht und wird an einer Stelle aufgelöst, ein unbekanntes Segment ergibt 404, Varianten haben keine eigene Adresse (B-1)
- Aliase für Hersteller, Produkttypen, Eigenschaftsgruppen und -optionen, mit Schaltfläche „Aliase generieren"; `filterable` an der Eigenschaftsgruppe steuert, was ein Besucher filtern darf (B-1, B-3)
- Eine gemeinsame Sichtbarkeitsregel für Liste, Produktseite, Sitemap und JSON-LD: veröffentlicht im Zeitfenster, Shop-Zuordnung mit Vererbung an Varianten, Hauptprodukt ohne aktive Variante unsichtbar, in Übersetzungssprachen nur mit Übersetzung und übersetzten Sicherheitshinweisen (B-1)
- Weiterleitungen alter Produktadressen per 301 (`tl_consho_url_redirect`) nach geänderter Pfadvorlage, nach geändertem Alias eines Produkts, Herstellers oder Produkttyps — in der Maske, übersetzt, beim Wiederherstellen einer Version und über „Aliase generieren" — und nach einem Wechsel von Hersteller, Produkttyp oder SKU am Hauptprodukt, in der Maske (auch „Mehrere bearbeiten") und beim Wiederherstellen; ändert ein Speichervorgang mehrere Teile der Adresse zugleich, wird die vollständig alte aufgezeichnet; weitergeleitet wird nur, wenn das Produkt in der Sprache des Startpunkts sichtbar ist; Aufräumen mit `consho:url:prune` (B-2)
- Inhaltselement `consho_product_list`: Vorgabe des Redakteurs und Besucherauswahl als Schnittmenge, Sortierung nach Titel, Preis (netto oder brutto je nach Kunde), neueste und manuell mit stabilem Tie-Break, Blätterung je Element (B-3)
- Filter über Eigenschaften und Variantenachsen mit Zahlen je Option unter Selbstausschluss der eigenen Gruppe; Inhaltselement `consho_product_filter` mit Zahlen, Auswahlzustand und Link je Option; mit `conshoShowCounts` lassen sich die Zahlen ausblenden, gerechnet wird trotzdem, sodass Werte ohne Treffer nie auf eine leere Seite verlinken (B-3, B-4)
- Andockstelle für die Filterzahlen: `FilterCountsInterface`, im Kern umgesetzt von `ProductQuery` und in `config/services.yaml` als Alias hinterlegt — ein Modul für große Kataloge kann die Zählung austauschen, ohne den Kern zu ändern (B-10)
- Projektion der Sichtbarkeit (`tl_consho_product_visibility`): Listen, Filterzahlen, Kacheln und Sitemap lesen je Shop und Sprache eine vorberechnete Tabelle mit Ab-Preis; nach Backend-Änderungen, beim Start und Ende von Zeitfenstern (minütlicher Cron) und nach Änderungen an Shops und Startpunkten aktualisiert, beim Deploy per Migration aufgebaut; `consho:visibility:rebuild`, `consho:visibility:verify` und ein Befund auf der Backend-Startseite (B-10)
- Übersetzungen in einer gemeinsamen Tabelle (`tl_consho_translation`) für Produkt, Hersteller, Produkttyp, Eigenschaftsgruppe und -option; Texte fallen auf die Standardsprache zurück, Sicherheitshinweise nicht; Übersetzungsbereiche je Sprache in den Masken, auch bei „Mehrere bearbeiten", Übersetzungen in Contaos Versionierung; sprachspezifische Aliase, sprachneutrale Filteraliase; Standardsprache am Shop; Befund zu Übersetzungslücken
- Adressauflösung, Sortierung, Filter und Filterbeschriftungen in der Sprache der aufgerufenen Seite
- Listen, die der Adresse folgen, antworten auf eine unbekannte Filterkombination oder eine Seitenzahl außerhalb des Bereichs mit 404 und setzen Canonical, Seitentitel und Sortierlinks je Zustand; Schalter `conshoFollowsAddress` zum Abkoppeln (B-4)
- Filter-Landingpages (`tl_consho_facet_page`) unterhalb der Listenseite mit eigener Adresse, Löschen mit der Seite, Kollisionsprüfung gegen andere Seiten und Ablehnung von Kombinationen außerhalb oder gleich der Vorgabe (A-10, B-4)
- Produktdetailseite (`consho_product_detail`) mit festen Vererbungsregeln (Texte, Typ und Eigenschaften vom Hauptprodukt; SKU, GTIN und MPN nie vererbt), Preis, Staffelpreisen und Grundpreis, Variantenauswahl über `?variant=` mit nächstliegender sichtbarer Variante und typspezifischem Partial je Produkttyp (`detailPartial`); Seitenkopf mit Titel des Hauptprodukts, Canonical ohne `?variant=` und einer eigenen, übersetzbaren Meta-Beschreibung am Produkt (`metaDescription`), die ohne Eintrag auf den wortgenau auf 160 Zeichen gekürzten Kurztext und danach auf die Beschreibung der Seite zurückfällt (B-5)
- Produktkachel mit Link zur Produktseite und gerundetem Preis, Template im Template Studio wählbar (B-5)
- Produkt- und Landingpage-Adressen in Contaos Sitemap, entwertet je Startpunkt bei Produkt-, Preis- und Landingpage-Änderungen, auch nach Wiederherstellung aus dem Papierkorb (B-6)
- JSON-LD-Produktauszeichnung auf der Produktseite: `Offer` bei eindeutiger, `AggregateOffer` bei offener Variantenwahl, nur mit Preis (B-6)
- Anheftungen (`consho_product_pin`) in Produktlisten mit Regeln zu Platzierung, „nur Anheftungen" (`conshoPinsOnly`) und zusätzlichen Plätzen (`conshoPinsExtra`); Befund bei Anheftungen ohne Produkt (B-7)
- Cache-Tags für Katalogseiten (`consho.listings`, `consho.catalog`, Tag des Produkts) mit Entwertung bei jeder relevanten Änderung, auch bei reinen Übersetzungs- und Zuordnungsänderungen; Lebensdauer von Listen, Produktseiten und Sitemap bis zum nächsten zeitgesteuerten Wechsel (B-7b, B-8)
- Befunde für unvollständige Katalogeinträge (Produkt ohne Shop, ohne Preis in der Shop-Währung, gleichrangige Preiszeilen); `consho:catalog:verify` (Produkte, die keine Liste zeigt, verwaiste Landingpages) und `consho:catalog:diagnose` (B-8)
- `consho:dev:seed` und `consho:dev:benchmark` zur Messung großer Kataloge, nur in der Entwicklungsumgebung; misst Listenabfragen mit EXPLAIN, markiert Scans, die mit dem Katalog wachsen, und mit `--maintenance` die Pflege der Projektion (B-9, B-10)

#### Block C — Warenkorb und Checkout

- Heimatland an der Shop-Konfiguration; jedes angezeigte Brutto entsteht aus Netto, der Steuerklasse des verkauften Artikels und dem Satz des Heimatlands — `tl_consho_price.gross` wird nicht mehr gelesen. Fehlt der Satz, ist das Produkt dort nicht bepreist, statt ein geschätztes Brutto zu zeigen (C-1a)
- Listenpreis-Projektion je Markt (Währung und Heimatland); neu berechnet bei geändertem Heimatland (Abgleich über einen gespeicherten Fingerabdruck der Märkte, nicht bei jedem Speichern einer Seite), bei gespeichertem, kopiertem oder gelöschtem Steuersatz und an den Gültigkeitsgrenzen der Steuersätze; eine Migration baut sie nach dem Schemawechsel einmal neu (C-1a)
- Steuersätze und Preise lassen sich nicht mehr über „Mehrere bearbeiten → Verschieben" an eine andere Steuerklasse bzw. ein anderes Produkt hängen (`notSortable`) — der Umzug hätte die Listenpreise beider Seiten veralten lassen (C-1a)
- Warnung „Heimatland fehlt"; ein fehlender Satz im Heimatland wird wie ein fehlender Satz in einem Lieferland gemeldet; `consho:price:verify` nennt das Land (C-1a)
- Reverse Charge erkennt das Inland am Heimatland statt am Präfix der eigenen UID; ohne Heimatland zählt kein Verkauf als grenzüberschreitend (C-1a)
- Preismaske mit Währung als Auswahl aus den Währungen der Shops, Bezugsland und „brutto | netto"; gespeichert wird nur netto — ein Bruttobetrag wird beim Speichern mit dem Satz der Steuerklasse des Produkts im Heimatland umgerechnet, zum Beginn des Preises, frühestens heute, und beim Öffnen zum selben Zeitpunkt aus netto neu gezeigt. Die Maske lehnt Währungen ohne Shop, negative und zu große Beträge, unvollständige Angaben und das Überschreiben des Betrags ohne Eingabeart ab (C-1b)
- Die Spalte `gross` an `tl_consho_price` entfällt; bestehende Preiszeilen öffnen sich als Nettoeingabe mit ihrem Netto (C-1b)
- Eine Preiszeile zählt erst, wenn sie gespeichert wurde: Die beim Öffnen der Maske angelegte leere Zeile wirkt weder auf Preise noch auf Listen, Cache-Laufzeiten oder den Gleichstands-Hinweis (C-1b)
- Versand- und Zahlungsarten als eigene Backend-Module unter „Consho-Einrichtung", übersetzbar und versioniert; die Shop-Konfiguration wählt sie in zwei Spalten aus und legt per Ziehen die Reihenfolge im Checkout fest, die oberste ist Standard (C-2)
- Schnittstellen `ShippingMethodTypeInterface` und `PaymentHandlerInterface` samt Online-Ablauf (Weiterleitung, Rückkehr, Benachrichtigung) als getaggte Dienste mit festem Schlüssel; Moduleinstellungen als virtuelle Felder in `jsonData`, übergeben als fertiges Array (C-2)
- Versandpauschale mit Beträgen je Währung in derselben gekoppelten Eingabe wie die Produktpreise; die Versandart trägt immer eine Steuerklasse — bei „fest" die Steuer, bei „anteilig nach Warenwert" die Umrechnung einer Brutto-Eingabe. Je Währung gilt ein Betrag. Warnung auf der Startseite, wenn eine gewählte Versandart keinen Betrag in der Shop-Währung hat (C-2)
- Vorkasse mit Zahlungshinweis und Bankverbindung; die IBAN wird beim Speichern geprüft und ohne Leer- und unsichtbare Zeichen gespeichert. Kein freies Gebührenfeld an Zahlungsarten (§ 56 Abs 3 ZaDiG 2018) (C-2)
- Versand- und Zahlungsarten, die in einer Bestellung vorkommen, lassen sich nicht löschen, nur unveröffentlichen; der Löschen-Knopf ist ausgegraut (C-2)
- Kopieren eines Produkts oder einer Versandart macht aus einer nie gespeicherten Preis- bzw. Betragszeile keinen gültigen Preis mehr — die Kopie bleibt Entwurf; eine kopierte Betragszeile in einer schon belegten Währung ebenso (C-2)
- Warenkorb in der Datenbank (`tl_consho_cart`, `tl_consho_cart_item`), zugeordnet über ein eigenes Cookie (`SameSite=Lax`, `HttpOnly`, `Secure`); gespeichert wird nur der SHA-256 des Tokens. Die Positionen tragen **keine Preise** — jeder Betrag wird bei jedem Aufruf gerechnet. Angelegt wird ein Warenkorb erst beim ersten Hinzufügen, eine Ablehnung hinterlässt weder Zeile noch Cookie (C-3)
- Kaufschaltfläche auf der Produktseite mit Menge, Mindestmenge und Schrittweite; sie postet an eine eigene Route und trägt **kein** Anfrage-Token — die Katalogseite ist geteilt gecacht, ein Token darin wäre das eines fremden Besuchers. An seiner Stelle prüft die Route den `Origin`-Kopf gegen Schema, Host und Port und verlässt sich auf `SameSite=Lax` am Cookie (C-3)
- Beim Hinzufügen wird geprüft, ob der Artikel im Shop **und in der Sprache dieser Seite** sichtbar ist (dieselben Regeln wie Liste, Produktseite, Sitemap und JSON-LD), ob eine Variante gewählt ist und ob die Menge zu Mindestmenge und Schrittweite passt; eine Menge daneben wird aufgerundet statt abgelehnt. Ein Artikel landet nie im Warenkorb eines anderen Shops — seit C-3b, weil ein Warenkorb innerhalb seines Shops gesucht wird und der Besucher damit gar keinen fremden mehr zu sehen bekommt (C-3, C-3b)
- Warenkorb-Element mit Mengenänderung und Entfernen, je Zeile ein eigenes Formular; Menge 0 entfernt die Position. Eine Position, die ihren Preis verloren hat oder für deren Steuerklasse im Land kein Satz gilt, wird weiterhin mit Namen gezeigt und lässt sich entfernen, zählt aber in keiner Summe. Zeilen tragen die Artikelnummer, damit zwei Varianten desselben Produkts auseinanderzuhalten sind (C-3)
- Mini-Warenkorb als ESI-Fragment für beliebige Seiten und Layout-Bereiche; er liefert seine Antwort selbst aus, damit sein privates Cache-Control nicht die ganze Seite aus dem geteilten Cache nimmt. Das Abzeichen zählt Positionen, nicht Stückzahlen (C-3)
- Je Shop einstellbar, wohin es nach dem Hinzufügen geht: zum Warenkorb (Standard) oder zurück zur Seite — Letzteres nur bei einem Verweis derselben Herkunft, sonst zum Warenkorb. Die Warenkorbseite steht am Startpunkt. **Eine Ablehnung geht immer zurück zur Seite**, gleich welche Einstellung: Die Einstellung ist eine Zusage für den Fall, dass etwas geklappt hat, und der Grund wird am Kaufknopf gezeigt. Umgekehrt setzt ein *erfolgreiches* Hinzufügen im Modus „zurück zur Seite" **keine Meldung** — dort spricht das Abzeichen des Mini-Warenkorbs, das hochgeht (C-3, C-3c)
- **Eine abgelehnte Hinzufügung sagt es dort, wo geklickt wurde** (C-3c). Der Grund reist in `?consho_notice=` und wird am Kaufknopf gezeigt, nicht mehr auf einer Warenkorbzeile — der Warenkorb kommt erst bei Erfolg ins Spiel. Das schließt zugleich die Lücke, dass ein Besucher **ohne** Warenkorb in diesem Shop gar keine Rückmeldung bekam: Es gab keine Zeile, auf die der Grund hätte geschrieben werden können. Der Wert wird streng als Aufzählung nachgeschlagen und nie als Text ausgegeben; die Seite bleibt im geteilten Cache, zum Preis eines Cache-Eintrags für den Aufruf **nach** einem gescheiterten Klick. Ist `QUERY_PARAMS_ALLOW_LIST` gesetzt und führt den Parameter nicht, meldet das die Backend-Startseite — sonst bliebe die Ablehnung stumm
- Beim Anmelden werden die Gast-Warenkörbe übernommen: gleicher Artikel addiert die Mengen, danach wird das Gast-Cookie gelöscht. Ein angemeldetes Mitglied hat einen Warenkorb **je Shop**, geräteübergreifend (C-3, C-3b)
- **Ein Warenkorb gehört zu einem Shop, und ein Cookie trägt einen je Shop** (C-3b). Das Konto gilt für alle Shops, der Warenkorb nicht — ein Shop ist eine rechnungsstellende Einheit. Der Token identifiziert damit den Besucher, nicht den Warenkorb; der eindeutige Schlüssel läuft über `(tokenHash, shop)`. Beim Anmelden wandern **alle** Warenkörbe des Tokens mit, jeder in seinen eigenen Shop: Der Anmelde-Request gehört zu der Seite, die das Formular trug, und kann keinen Shop benennen — übernähme er nur einen, bliebe jeder andere unsichtbar liegen, bis der Cron ihn löscht
- **Kundengruppen mit Nettopreisen an der Shop-Konfiguration** (C-4). Mitglieder dieser Gruppen lesen Preise ohne Umsatzsteuer, mit dem Zusatz „zzgl. USt." — in Liste, Kachel, auf der Produktseite, im Warenkorb und im Mini-Warenkorb. Gäste sehen immer brutto: Bevor eine Anzeige netto sein darf, muss jemand die Steuer schulden, die er dann selbst hinzurechnet. Die Auswahl entscheidet nur über die **Anzeige**; welcher Preis gilt, steht als Kundengruppen-Preis am Produkt. Ein Shop-Feld und kein Schalter an der Mitgliedergruppe: Dasselbe Mitglied kann beim einen Shop Händler und beim anderen Privatkunde sein (C-4)
- **Der Preis eines Mitglieds berücksichtigt alle seine Gruppen** (C-4). `tl_member.groups` ist eine Mehrfachauswahl, also wird je Gruppe nach der bekannten Ordnung aufgelöst und danach der günstigste Betrag genommen — eine zweite Mitgliedschaft macht nie teurer, und die Reihenfolge der Haken ist kein Preisargument. Zwei gleichrangige Zeilen **derselben** Gruppe bleiben unentschieden wie bisher; genau diese Form meldet die Startseite
- **Die Staffeltabelle zeigt die Schwellen der eigenen Gruppe** (C-4), und eine Stufe, die denselben Betrag wie die vorige trägt, entfällt: Ein Gruppenpreis ab 5 gilt auch ab 10, und „ab 10: 8,00" unter „ab 5: 8,00" sagt nichts. Der Grundpreis liest sich wie der Preis darüber — § 4 PAngV verlangt ihn „in derselben Weise", und ein Brutto-Literpreis unter einem Netto-Flaschenpreis vergleicht nichts. Das schema.org-Markup bleibt brutto, weil `price` dort der zu zahlende Betrag einschließlich Steuer ist
- **Die Produktliste sagt, wo der eigene Preis steht** (C-4), statt ihn zu zeigen: Die Kacheln lesen die Materialisierung, und die kennt keine Kundengruppen (Block A). Der Satz erscheint einmal an der Liste, nur für Angemeldete, deren Gruppe im Katalog tatsächlich Preise trägt — für dieses Shop, diese Währung und jetzt gültig. Einem Gast nie: Eine Gruppe kommt vom Betreiber, nicht vom Anmelden
- **Altershinweis im Warenkorb** (C-4): das höchste Mindestalter über alle Zeilen, auch über die ohne Preis. Er sperrt nichts — 6, 12 und 14 sind per Definition Hinweis, 16 und 18 hält der Checkout auf. Im Warenkorb steht er, damit ein Kunde es vor dem Adressformular erfährt und nicht danach
- Zwei neue Hinweise auf der Startseite (C-4): eine Nettopreis-Gruppe, die gelöscht, deaktiviert oder zeitlich abgelaufen ist — sie erreicht niemanden mehr, und der Kunde sieht brutto, ohne dass der Betreiber es merken könnte. Und eine Seite mit „Immer aus dem Cache laden", solange irgendwo kundenabhängige Preise bestehen: Contao macht die Seite eines Mitglieds zwar privat, liefert sie aber ohne `Vary: Cookie` aus dem geteilten Cache — das Mitglied bekäme die Seite eines Gastes
- **Der Checkout** (C-5): vier feste Bausteine — Adresse, Versand, Zahlung, „Prüfen und kaufen" — über ein bis vier Schritte, eingestellt am Inhaltselement `consho_checkout`. „Prüfen und kaufen" steht ab zwei Schritten immer allein: § 8 FAGG will die wesentlichen Angaben unmittelbar über dem Knopf, und ein eigener Schritt bringt das ohne weiteres Zutun zustande. Der Schritt steht in der Adresse und nicht in der Sitzung — ein Sitzungs-Cookie machte jede weitere Seite dieses Besuchers privat, und ohne JavaScript gäbe es keinen anderen Weg
- **Der Rechenschritt** (C-5, Spezifikation 7.2) baut den Zustand in sechs Stufen und **ohne Nebenwirkungen**: Positionen, Land und UID, Versandarten, Zahlungsarten, Summen, Bereitschaft. Er läuft auf jeder Seite und beim Kaufklick, muss also wiederholbar sein — nur so lässt sich später die Prüfsumme des Formulars gegen eine frische Rechnung halten. Die einzige Ausnahme, die VIES-Anfrage, liegt beim Abschicken der Adresse; im Rechenschritt kostete jeder Seitenaufruf eine Anfrage nach Brüssel
- **Versandsteuer folgt der Ware** (C-5, C4): Ein Warenkorb mit Büchern zu 10 % und Wein zu 20 % bekommt **zwei** Versandzeilen, gewichtet nach Warenwert — ein Mischsatz ist kein Satz, den jemand auf eine Rechnung schreiben darf. Dasselbe gilt für einen Betrag der Zahlungsart. Die Aufteilung geht exakt auf: Der Rest landet beim größten Anteil, bei Gleichstand bei der kleineren Steuerklasse, damit zwei gleiche Warenkörbe nicht je nach Einlegereihenfolge verschiedene Rechnungen ergeben
- **Mindestalter im Checkout** (C-5, C19): 6, 12 und 14 sind per Definition Hinweis; ab 16 braucht es eine Kundengruppe mit geprüftem Alter **oder** eine Versandart, die bei der Übergabe prüft — **eines von beiden genügt**. Ist keines eingerichtet, sind solche Artikel nicht bestellbar, und ein Befund sagt es im Backend. Verlangt die Versandart ein Geburtsdatum, wird es geprüft und ersetzt keinen der beiden Wege
- **Bereitschaft** (C-5, Spezifikation 11.2): Warnungen sperren den Checkout **des betroffenen Shops**, Hinweise nie. Geprüft wird, bevor der Besucher eine Adresse tippt, nicht erst beim Kaufklick. Der Kunde liest „Eine Bestellung ist derzeit nicht möglich" — was fehlt, steht im Backend und geht ihn nichts an
- Fünf neue Befunde (C-5): Startpunkt ohne Checkout-Seite, Checkout-Seite ohne Element, Shop ohne verfügbare Versand- oder Zahlungsart, und veröffentlichte Artikel ab 16/18, die niemand bestellen kann. Die ersten vier sperren den Checkout dieses Shops, der fünfte den Artikel
- Versand- und Zahlungsarten lesen Titel und Hinweise **in der Sprache der Seite** (C-5); sie waren als übersetzbar registriert und wurden nie übersetzt
- Gastbestellung je Shop abschaltbar (`guestCheckout`, ab Werk an, C14); ist sie aus, bleibt nur das Anmelden über Contaos eigenes Anmelde-Element auf derselben Seite. Das Land ist eine Auswahl, keine Freitexteingabe: „Österreich" statt „AT" fände keinen Steuersatz, und der Kunde läse eine Meldung über seinen Warenkorb
- Der Warenkorb verlinkt den Checkout (C-5); neue Felder `consho_checkoutPage` am Startpunkt, `ageVerifiedGroups` und `guestCheckout` am Shop, `conshoSteps` am Element
- Täglicher Cron räumt Warenkörbe weg, zu denen niemand zurückkommt: offen nach 30 Tagen, umgewandelt nach 7. Das ist Datenschutz, nicht Ordnung — in `checkoutData` stehen später Adressen, UID-Ergebnis und Geburtsdatum (C-3)
- Hinweis auf der Startseite, wenn ein Shop nach dem Hinzufügen zurück zur Seite schickt, es aber nirgends einen Mini-Warenkorb gibt — der Besucher sähe dann gar nicht, dass etwas im Warenkorb gelandet ist (C-3)

##### Die Rechnung als PDF und HTML (C-8)

- **Rechnung als PDF und als barrierefreie HTML-Fassung**, beide aus demselben Schnappschuss und derselben Vorlage (`consho_invoice.html.twig`, Template Studio). Die Vorlage gestaltet nur; jede Zahl, jede Adresse und jeder Betrag kommt fertig aus dem Beleg. Im Backend stehen am Beleg die Knöpfe „PDF" und „Barrierefreie Fassung"; der Zugriff auf den einzelnen Beleg wird dabei geprüft, nicht nur der auf das Modul (C-8)
- **PDF über `dompdf/dompdf` ^3.1.6** hinter einer schmalen Schnittstelle (`PdfRendererInterface`), tauschbar per Service-Alias. PDF/A-Modus an, Schriften-Cache unter `var/dompdf`, und **es wird nichts nachgeladen**: weder fremde Adressen noch Dateien des Projekts. Das Logo reist als `data:`-Adresse. Die PDF-Kernschriften (Helvetica, Times, Courier) sind auf DejaVu umgelegt, weil der PDF/A-Modus sonst an jeder Vorlage scheitert, die `sans-serif` schreibt. Ältere 3.1.x-Versionen blockiert Composer wegen Sicherheitsmeldungen (C-8)
- **Schnappschuss Fassung 2**: Rechnungsabsender samt UID des Shops, Logo als UUID **und** Prüfsumme, Zahlungshinweis und Bankverbindung, Titel der Versand- und Zahlungsart, Sprache und Datum der Bestellung, die Fußzeile und der Reverse-Charge-Hinweis des Betreibers. 8.1 verlangte das seit jeher, C-7 schrieb es noch nicht. Fassung 1 wird weiter gelesen und **nie** aus dem heutigen Shop ergänzt (C-8)
- **Die Steuer je Satz geht auf `taxTotal` auf.** Netto und Brutto je Satz stammen aus denselben gerundeten Zeilen wie die Summen der Bestellung, die Steuer ist ihre Differenz; ein Rest-Cent muss keinem Satz zugeschlagen werden. Bis dahin summierte die Übersicht die Zeilensteuern und konnte der eigenen Summe um einen Cent je Satz widersprechen (C-8)
- **Logo, Fußzeile und Reverse-Charge-Hinweis am Shop**, die beiden Texte je Sprache übersetzbar. Consho setzt keinen dieser Texte vor. Auswählbar sind nur Bildtypen, die für das PDF taugen **und** die Installation erlaubt. Ein Logo wird auf einer neu erzeugten Rechnung nur gedruckt, solange die Datei noch dieselbe ist; ausgetauscht oder gelöscht fehlt es, und das Backend sagt es (C-8)
- **Rechnungen zusätzlich ablegen**, je Shop wählbar, in einem Ordner unter `files/`. Der Ordner wird **beim Auswählen gesperrt**, so wie der Dateimanager es tut; liegt die Freigabe an einem übergeordneten Ordner, wird die Auswahl abgelehnt statt fremde Inhalte zu sperren. Abgelegt wird nach dem Kauf, nie in einen öffentlichen Ordner und nie über eine vorhandene Datei. Ausgeliefert wird die abgelegte Datei, solange ihre Prüfsumme stimmt; sonst ein neu erzeugtes PDF, auf dem das vermerkt ist. `consho:document:verify` prüft alle, `--retry` legt gescheiterte nach (C-8)
- **Ein CMYK-Logo wird abgelehnt.** dompdf kann ein CMYK-Bild nicht in ein PDF/A einbetten und bricht ab — mit einem Logo aus der Druckvorstufe wäre keine einzige Rechnung des Shops entstanden. Die Shop-Maske nimmt es nicht an und sagt, warum; ein schon gesetztes wird bei der Ausgabe weggelassen und gemeldet (C-8)
- **Voraussichtlicher Lieferzeitraum auf der Vorkasse-Rechnung.** Eine Rechnung, die beim Kauf entsteht, kennt den Liefertag nicht (§ 11 Abs 1 Z 3 lit d UStG). Am Shop steht dafür eine Lieferzeit in Werktagen; beim Ausstellen wird daraus der Zeitraum mit Datum und eingefroren (C-8)
- **Die UID des Empfängers steht auf der Rechnung, außer VIES hat sie abgelehnt.** Eine abgelehnte UID stünde sonst da, als gehörte sie dem Kunden; bei nicht erreichbarem VIES wird sie gedruckt (C-8)
- Vier Befunde: gescheiterte Ablage, Ablageordner fehlt oder ist öffentlich, Reverse Charge möglich ohne Hinweis, Vorkasse ohne Lieferzeit. Warnungen, die den Checkout nicht sperren (C-8)
- **Giro-Code auf der Rechnung**, zuschaltbar an der Zahlungsart: ein QR-Code nach EPC069-12, den Banking-Apps als Überweisung übernehmen — Kontoinhaber, IBAN, BIC, Betrag und Rechnungsnummer als Verwendungszweck. Daneben stehen dieselben Angaben im Klartext, damit der Kunde vergleichen kann. Nur bei Rechnungen in Euro ab 0,01 €; passen die Daten nicht, fehlt der Code und die Rechnung bleibt sonst gleich. Das Häkchen sitzt im Abschnitt „Bankverbindung", nicht an der Vorkasse, damit eine spätere Zahlungsart mit Bankverbindung es mitnimmt. Eingefroren wird der fertige Code-Inhalt, gebaut erst nach der Nummernvergabe, und nichts daran kann die Nummer verbrauchen. Lässt sich das Bild nicht zeichnen, steht das im Systemlog (C-8)
- **Schnappschuss Fassung 3**: wie Fassung 2, dazu `payment.giroCode` an Rechnungen, deren Zahlungsart den Code will (C-8)
- **Der Kontoinhaber hat höchstens 70 Zeichen** — mehr trägt eine SEPA-Überweisung nicht (EPC132-08, Element 2.117), und der Giro-Code darf den Namen nicht kürzen. Der Hilfetext sagt außerdem, dass er genau so lauten muss wie bei der Bank: Seit 9. Oktober 2025 gleichen Banken Name und IBAN vor jeder Euro-Überweisung ab, ein abweichender Name warnt den Kunden (C-8)
- Abhängigkeiten `chillerlan/php-qrcode` ^6.0.1 (MIT/Apache-2.0) und `ext-gd` (C-8)
- **Aufbau der Rechnung:** Der Block mit Rechnungsnummer und Daten sitzt rechtsbündig wie Absender und Summen. Im PDF stehen Zahlung und Fußzeile am Fuß der Seite und bleiben beisammen — passen sie nicht mehr auf die Seite, wandern sie gemeinsam auf die nächste, statt wie bisher mitten im Block umzubrechen. Die barrierefreie HTML-Fassung behält sie im Fluss (C-8)

##### Die Bestellseite (C-10)

- **Inhaltselement „Bestellseite"** (`consho_order`) für die Bestellseite des Startpunkts: die eingefrorene Bestellung, Zahlungs- und Lieferstand, der Zahlungshinweis samt Bankverbindung, solange nichts bezahlt ist, und alle Rechnungen und Stornorechnungen als PDF und als barrierefreie HTML-Fassung. Zugang über den Link aus der Bestätigung (`?consho_order=`); ein fehlendes, unbekanntes oder fremdes Token ist ein 404, ohne zu verraten, ob es die Bestellung gibt. Die Seite ist privat, `noindex`, ohne Referrer (C-10)
- **`emailConfirmedAt` setzt erst der erste Klick** auf einen Knopf der Seite, nie das bloße Öffnen — Mail-Scanner rufen Links von selbst auf. Deshalb sind auch die Beleg-Abrufe Formulare und keine Links (C-10)
- **Zahlungsart ändern**, solange nichts bezahlt ist und der Status die Bestellung nicht festhält (sperrt Änderungen, gilt als bezahlt oder storniert), mit ausdrücklicher Bestätigung. Eine ausgestellte Rechnung wird **aus ihrem eigenen Schnappschuss storniert** — Beträge mit umgekehrtem Vorzeichen, Steuer je Satz, Verweis auf die Rechnung —, die Zahlungszeilen und Summen werden neu geschrieben, und eine Art, die beim Bestellen abrechnet, stellt eine neue Rechnung aus. Offene Zahlungsversuche werden abgebrochen. **Ein Wechsel je Bestellung** (`paymentChangedAt`) — jeder erzeugt einen Storno und eine Rechnung (C-10)
- **Nur der Link aus der Mail bestätigt die Adresse.** Der Kauf leitet mit einem eigenen Token auf die Bestellseite, das die Seite öffnet, aber `emailConfirmedAt` nicht setzt; Bestätigung, „Erneut senden" und die Mail nach dem Wechsel tragen ein Token, das es tut (`tl_consho_order_token.confirmsEmail`). Tokens von vor dem Update bestätigen nicht mehr — Umleitung und Mail teilten sich eines, keines weiß, woher es kam. Beim **ersten Öffnen über den Mail-Link** steht vor der Bestellung ein Knopf „Bestellung anzeigen"; sein Klick bestätigt die Adresse. Scanner in Postfächern öffnen Links, senden aber keine Formulare — das Öffnen allein wird trotzdem festgehalten (`usedAt` am Token), als Beleg der Zustellung (C-10)
- **Die Lieferadresse im Checkout fragt nur noch, was die Bestellung davon behält** — ohne Anrede, E-Mail und Telefon. Die drei Felder wurden bisher abgefragt und nirgends gespeichert; die Kontaktdaten der Bestellung sind die der Rechnungsadresse (C-10)
- Die Bestellseite gibt zusätzlich `<meta name="referrer" content="no-referrer">` aus: Ein Webserver, der seinen eigenen `Referrer-Policy`-Header setzt, überschreibt den der Anwendung (C-10)
- **Mail nach dem Wechsel** an den Kunden (neue Zahlungsart, Stornorechnung und neue Rechnung als Anhang, Verwendungszweck ist die neue Nummer) und eine Kopie an den Betreiber, damit eine Überweisung auf die stornierte Nummer zugeordnet werden kann. Scheitert der Versand, bleibt der Wechsel (C-10)
- **Die Bestellzeile kennt ihre Steuerklasse** (`tl_consho_order_item.taxClass`), damit ein Betrag der neuen Zahlungsart wie beim Kauf über die Klassen der Ware verteilt wird, zum Satz, zu dem die Ware eingefroren ist. Bestellungen von vor C-10 haben keine; dort lässt sich nur zwischen Arten ohne Betrag wechseln. Eine Gebühr wird wie beim Kauf nicht angeboten (C-10)
- **Stornorechnung** im Rechnungslayout: nennt die stornierte Rechnung mit Datum, fordert keine Zahlung. Eine stornierte Rechnung zählt nirgends mehr als „die Rechnung" der Bestellung (C-10)
- **Befund `orderElementMissing`**: eine Bestellseite ohne das Element sperrt den Checkout, wie die leere Warenkorbseite (C-10)
- **Der Befund zu `QUERY_PARAMS_ALLOW_LIST` prüft alle Parameter, die der Shop aus der Adresse liest** — neben `consho_notice` auch Checkout-Schritt, Kaufergebnis und das Token der Bestellseite — und ist jetzt eine Warnung: Fehlen sie in der Liste, kommt der Checkout nicht über den ersten Schritt, und jeder Link zur Bestellseite endet mit 404. Empfohlen wird der Eintrag `consho_.*` (C-10)

##### Online-Zahlung (C-11)

- **Die Zahlung startet**: nach dem Kauf (nach der Bestätigungsmail, nie beim Doppelklick), nach einem Wechsel der Zahlungsart und über „Erneut versuchen" auf der Bestellseite. Jede Zahlungsart bekommt einen **Zahlungsversuch**, auch Vorkasse (dort „ausstehend"); das Token des Versuchs steht nur in den Adressen für Rückkehr und Benachrichtigung, gespeichert ist sein Hash. Ein Anbieter mit Weiterleitung bekommt den Käufer, ein Fehlschlag landet mit Hinweis auf der Bestellseite (C-11)
- **Benachrichtigung vom Anbieter** unter `POST /_consho/payment/notify/{token}`: der Handler prüft die Echtheit (400 und nichts geschrieben, wenn nicht), der Versuch wird gesperrt, eine Bezahlt-Meldung als Zahlung gebucht — **genau einmal**, auch doppelt und gleichzeitig gesendet, und auch nach einem Abbruch, denn angekommenes Geld geht nicht verloren. Die Zahlung trägt ihren Versuch (`tl_consho_payment.attempt`, eindeutig). Ein abweichender Betrag wird gebucht und protokolliert (C-11)
- **Rückkehr vom Anbieter** unter `GET /_consho/payment/return/{token}`: bucht nie Geld, vermerkt nur, was der Handler belegt hat (`tl_consho_payment_attempt.returnState`), und führt mit einem frischen Anzeige-Token zur Bestellseite (C-11)
- **Die Bestellseite sagt nur, was sie belegen kann**: „Zahlung eingegangen (vom Zahlungsanbieter bestätigt)" erst mit gebuchter Meldung, „Der Zahlungsanbieter meldet die Zahlung als abgeschlossen" nur nach belegter Rückkehr, sonst „noch keine Zahlung eingegangen". „Erneut versuchen" nach Fehler oder Abbruch, und nach **30 Minuten** auch für einen offenen Versuch, dessen Seite verlassen wurde — nie, solange eine Zahlung unterwegs sein kann. Ein stündlicher Cron bricht verfallene offene Versuche ab und meldet es dem Anbieter (C-11)
- **Test-Zahlungsanbieter** (`test`), nur mit `CONSHO_TEST_PAYMENT=1`: eigene Seite mit „Bezahlen", „Abbrechen", „Fehler" und „Benachrichtigung doppelt senden", die über die echte Benachrichtigungsadresse meldet (HMAC-SHA256 mit dem Geheimnis der Zahlungsart; das Geheimnis ist `hideInput`, also nicht in Detailansicht, Versionsvergleich und den Lesebefehlen von contao-ai). Befund `testPaymentActive` als Warnung, ohne den Checkout zu sperren. Rechnung bei Zahlung — in Block C also keine (C-11)

##### Korrekturen zu Block C (C-12)

- **Reverse Charge nimmt die Steuer auch von der Ware.** Bisher rechnete der Checkout die Artikel mit dem Satz des Lieferlands und nur Versand und Zahlungsbetrag ohne; die Bestellung rechnete richtig, und der Abgleich lehnte **jede** Reverse-Charge-Bestellung ab (C-12)
- **Reverse Charge nur mit eigener UID des Shops** — die Rechnung über eine steuerfreie innergemeinschaftliche Lieferung muss beide UIDs tragen (Art. 11 Abs. 2 UStG 1994 Anhang Binnenmarkt). Ohne UID am Shop wird mit Steuer gerechnet (C-12)
- Ein abgelehnter Kauf wird mit Grund ins Log geschrieben (C-12)
- Ein **kopierter Shop** beginnt seine Nummernkreise bei 0, statt die Zählerstände des Originals zu übernehmen (C-12)
- **Hinweis „gleiches Präfix in zwei Belegnummernkreisen"**: zwei Shops oder zwei Belegarten eines Shops mit demselben Präfix vergeben Nummern doppelt; Bestellnummern ausgenommen (C-12)
- Der Befund zu unlesbaren Rechtstexten nennt „AGB" statt des internen Schlüssels (C-12)
- **Betreibertexte erscheinen auf der Rechnung wie eingegeben** — Contao speichert Texteingaben kodiert, die Rechnung druckte „&#40;…&#41;" statt Klammern und hätte „Müller &amp; Söhne" gezeigt, auch im Giro-Code. Absender, Fußzeile, Reverse-Charge-Hinweis und Bankverbindung gehen als Klartext in den Schnappschuss (C-12)
- **Der Warenkorb-Cookie geht nach dem Kauf**, sobald kein offener Warenkorb eines anderen Shops mehr an ihm hängt. Contao sendet an gecachten Seiten `Vary: Cookie` — mit dem Cookie bekam der Käufer bisher 30 Tage lang keine Seite aus dem Seiten-Cache (C-12)

##### Die Bestellbestätigung (C-9)

- **Bestellbestätigung an den Kunden**, in der Sprache der Bestellung, gleich nach dem Kauf: Positionen, Steuer je Satz, Summen, Versand- und Zahlungsart samt Zahlungshinweis und Bankverbindung, voraussichtlicher Lieferzeitraum und Reverse-Charge-Hinweis wie auf der Rechnung, Link zur Bestellseite. **AGB und Widerrufsbelehrung stehen als Text in der Mail**, so wie sie beim Kauf eingefroren wurden — ein Link ist kein dauerhafter Datenträger (Art. 8 Abs. 7 RL 2011/83/EU, § 7 Abs. 3 FAGG). Die Rechnung hängt als PDF an. Die Zahlen kommen durch dieselbe Ansicht wie die Rechnung, der Zahlungsblock aus dem Rechnungs-Schnappschuss und nie aus der heutigen Zahlungsart: Eine Mail, die in einem Jahr erneut geht, nennt kein Konto, das es dann nicht mehr gibt (C-9)
- **Die Gewährleistungs-Mitteilung reist als Anhang mit.** Neues Feld „Gewährleistungs-Mitteilung als Datei" am Startpunkt (PDF, PNG, JPEG) neben der Seite aus C-6. Die Bestätigung muss sie enthalten (Art. 8 Abs. 7 lit. a und Art. 6 Abs. 1 lit. l RL 2011/83/EU i. d. F. 2024/825, § 4 Abs. 1 Z 12 und § 7 Abs. 3 FAGG), und ein verlinktes Bild steckt nicht in der Mail. Fehlt die Datei, sperrt der neue Befund den Checkout wie die fehlende Seite (C-9)
- **Kopie an den Betreiber** in der Sprache des Shops, kurz, mit Rechnungs-PDF, ohne Rechtstexte. Scheitert nur sie, steht das im Systemlog; als bestätigt gilt die Bestellung, sobald die Kundenmail draußen ist (C-9)
- **Scheitert der Versand, bleibt die Bestellung.** `confirmationSentAt` bleibt leer, das Backend warnt („Bestellbestätigung nicht versendet", mit den Bestellnummern), und an der Bestellung steht **„Bestätigung erneut senden"** — als Formular mit Request-Token wie Contaos eigenes erneutes Senden, mit neuem Link zur Bestellseite, ohne Betreiberkopie. Die Warnung ist ein Zustand und verschwindet mit dem ersten erfolgreichen Versand (C-9)
- **Zeitlimit von zehn Sekunden je Verbindungsschritt** (SMTP und Graph). Symfony Mailer kennt dafür keine DSN-Option; ohne Grenze wartete der Käufer nach dem Kaufklick `default_socket_timeout` lang, meist eine Minute. Scheitert der Transport schon an der Kundenmail, wird die Betreiberkopie nicht mehr versucht (C-9)
- **Der Zahlungshinweis wird beim Kauf an der Bestellung eingefroren** (`tl_consho_order.paymentInstructions`), in der Sprache der Bestellung, wie schon der Titel der Zahlungsart. Die Bestätigung einer Bestellung ohne Rechnung beim Kauf hat ihn sonst nirgends her. Dabei behoben: Die Zahlungsarten kamen im Checkout mit dem Hinweis in der Hauptsprache, obwohl Sprache und Rückfallsprache übergeben wurden (C-9)
- **Aussehen der Mails**: eine Spalte von 600 px, nur Tabellen und Inline-Styles (Outlook und Webmailer ignorieren `<style>`), Beträge rechtsbündig, Summen als eigener Block, Zahlungsdaten im Kasten, Link zur Bestellung als Knopf, Rechtstexte abgesetzt. Der Textteil trennt Tabellenzellen und behält Links samt Adresse — Symfonys Standardkonverter warf die Adresse weg (C-9)
- **„Testmail senden"** an jeder Mail-Konfiguration: Empfänger eintragen, senden; die Antwort des Servers steht in der Meldung. Die Maske zeigt Server, Port und Verschlüsselung in einer Reihe, Benutzer und Passwort in der nächsten (C-9)
- Der graue Löschknopf einer Versand- oder Zahlungsart, die in einer Bestellung vorkommt, sagt warum: „Das Element ist mit mind. einer Bestellung verknüpft und darf nicht mehr gelöscht werden." (C-9)
- Hinweis, wenn die Betreiberkopie an die Absenderadresse selbst geht — Microsoft 365 legt eine solche Mail nur unter „Gesendet" ab (C-9)
- Der Hilfetext am Widerrufs-Element sagt, dass Belehrung **und** Muster-Widerrufsformular hineingehören (C-9)
- **Microsoft Graph als Pflichtabhängigkeit** (`symfony/microsoft-graph-mailer`), dazu `symfony/mailer` ausdrücklich; PHP ab 8.4.1. Das Paket bringt nichts Neues mit, und Microsoft 365 verliert Ende 2026 die einfache SMTP-Anmeldung — die Regel dafür steht in `block-a-fundament.md`, „Pflicht oder optional" (C-9)

##### Der Kaufklick (C-7)

- **Die Bestellsumme ist die, auf die der Kunde geklickt hat.** Der Checkout summiert die gerundeten Zeilenbrutti — das, was im Warenkorb steht und was ein Kunde nachaddiert. Die Bestellung tat es bis dahin anders (gerundetes Netto plus gerundete Steuer) und kam bei **16,7 %** aller Bruttopreise zwischen 1,00 und 99,99 zu 20 % auf einen anderen Betrag, schon ab 1,05 €. Die Rechnung entsteht in derselben Transaktion, der Kunde bekam also ein Dokument über eine Summe, die er nie gesehen hat (§ 8 FAGG). **Dazu ein Vergleich beim Kauf:** Kommt die Bestellung nicht auf den Betrag über dem Knopf, entsteht keine — und zwar bevor eine Bestellnummer gezogen wird (C-7)
  > ⚠️ Eine Spalte kann nicht aufgehen, drei Spalten und zwei Rundungen. Offen ist jetzt die **Steuer je Satz**: `summariseTax` kann `taxTotal` um einen Cent je Satz übersteigen. Eine Rechnung darf das nicht zeigen — die Restzuordnung gehört zur Rechnungsgestaltung und damit zu **C-8**. Der Fehler ist damit auf einen Cent je Steuersatz begrenzt; die andere Variante wuchs mit jeder Position
- **Die Kasse füllt die Adresse aus, die das Konto ohnehin trägt.** Ein angemeldetes Mitglied bekam zwölf leere Felder — auch Vorname, Nachname und E-Mail, die in `tl_member` stehen —, und wer gerade bestellt hatte, tippte beim zweiten Kauf alles noch einmal. Es fehlte kein Feld, nur eine Leitung: Block A hat die Rechnungsadresse längst auf Contaos eigene Mitgliedsfelder gelegt und die Lieferadresse auf `consho_shipping*`, aber gelesen hat sie niemand. **Vorbelegt wird nur, was niemand angefasst hat** — ein einziges verbliebenes Zeichen macht die Adresse zur Eingabe des Besuchers. **Die Anrede bleibt leer** (Contao speichert ein Geschlecht, keine Anrede) und **Gäste bekommen nichts** (ein Warenkorb-Cookie belegt nicht, wer davorsitzt; auf einem geteilten Rechner fände der Nächste die Adresse des Vorgängers). Nichts davon wird gespeichert: Die Vorbelegung sitzt an der Stelle, die Anzeige **und** Kaufklick bedient, also geht die Prüfsumme auf, ohne dass ein Seitenaufruf etwas schreibt (C-7, 7.2)
- **Die Rechtstexte zählen für die Prüfsumme.** Der Kaufklick friert AGB und Widerrufsbelehrung ein, indem er die Elemente neu liest. Speichert der Betreiber zwischen Seitenaufruf und Klick eine neue Fassung — oder wird eine terminierte an der Minutengrenze sichtbar —, hätte der Kunde v1 gelesen und v2 unterschrieben, mit seinem Zeitstempel daneben. Genau der Fall, für den es den Schnappschuss gibt. Ein fehlender Text wird ebenso abgelehnt: Eine Bestellung mit Häkchen und ohne Wortlaut belegt nichts und sieht aus, als beläge sie etwas (C-7)
- **Den Bestellnummernkreis verlangt die Bereitschaft jetzt von jedem Shop**, unabhängig davon, wann ein Beleg entsteht. `OrderFactory` zieht bei jedem Kauf eine Bestellnummer, und C-7 ist der erste Aufrufer, der das je getan hat — ohne den Kreis hätte der Besucher nach Adresse und Zahlungsart einen Fehler gesehen statt vorher einen Hinweis (C-7)
- **Die Bestellung entsteht in einer Transaktion.** Bestellung, Positionen, eingefrorene Rechtstexte, Ansichts-Token, Rechnung und der umgewandelte Warenkorb werden zusammen geschrieben oder gar nicht. Bisher legte die Fabrik Kopf und Positionen einzeln an; ein Abbruch dazwischen hinterließ eine **Bestellung ohne Positionen** — mit verbrauchter Nummer (C-7, 7.3)
- **Der Nummernkreis rollt mit.** Er öffnet seine eigene Transaktion mit `FOR UPDATE`, und DBAL verschachtelt ausschließlich über Savepoints: Rollt die äußere Transaktion zurück, rollt der Zähler mit. **Keine Lücke in der Rechnungsnummer.** Aus demselben Grund entsteht das PDF **nicht** in der Transaktion — die Sperre auf dem Nummernkreis hält bis zu ihrem Ende, und dompdf braucht Sekunden, in denen keine andere Bestellung dieses Shops eine Nummer bekäme (C-7, C-8)
- **Doppelklick ergibt eine Bestellung.** Die zweite Anfrage wartet auf die Sperre des Warenkorbs, findet ihn umgewandelt und landet auf derselben Bestellung (C-7, 7.3)
  > Und wer **nach** dem Festschreiben ankommt — zweiter Tab, zurück im Browser —, findet gar keinen Warenkorb mehr: Der umgewandelte trägt kein Token, und gesucht wird nur nach offenen. Die Kasse antwortet darauf jetzt mit „Ihre Bestellung ist bereits eingegangen" statt mit „Ihr Warenkorb ist leer" — ohne Bestellnummer und ohne Link, weil diese Seite nicht belegen kann, wer fragt
- **Die Bestellzeile kennt jetzt ihre Art** (`product`, `shipping`, `paymentFee`, `paymentDiscount`). Bei anteiliger Versandsteuer wird aus einer Versandart **eine Zeile je Steuersatz** — eine Rechnung muss Netto und Steuer je Satz ausweisen (C-7, 5.2)
- **Der Preis der Bestellzeile kommt über dieselbe Vererbung wie die Anzeige.** Eine Variante ohne eigene Preiszeile erbt den Preis ihres Hauptprodukts — in Liste und Detailseite seit jeher, beim Bestellen bis hierher nicht: Der Kaufklick lief für so eine Variante in einen Fehler, und der Shop hätte die Bestellung abgelehnt, ohne zu sagen warum (C-7, 7.3)
- **Die Bestellzeile nennt die Kundengruppe, aus der ihr Preis stammt** — an der Zeile, nicht am Kopf: Ein Mitglied kann mehreren Gruppen angehören, die Auflösung läuft je Gruppe, und damit können zwei Zeilen einer Bestellung aus zwei Gruppen kommen (C-7, C-4)
- **Die Produktbezeichnung auf der Rechnung ist die des Hauptprodukts, in der Sprache der Bestellung.** Der eigene Titel einer Variante ist eine Backend-Beschriftung („rot / L“); sie auf der Rechnung zu zeigen hieße, den Artikel unter einem Namen zu führen, unter dem der Shop ihn nie angeboten hat (C-7)
- **Was der Kunde gelesen hat, wird eingefroren** (`tl_consho_order_legal`): AGB und Widerrufsbelehrung im Wortlaut, mit aufgelösten Insert-Tags und Prüfsumme. Im Backend lesbar, nirgends änderbar — ein Verweis auf das Inhaltselement würde bedeuten, dass der Text von nächstem Jahr den Vertrag von diesem beschreibt (C-7, C-17)
- **Der Zahlungsversuch ist eine eigene Tabelle** (`tl_consho_payment_attempt`), getrennt vom Zahlungseingang: Ein Versuch ist kein Geld. Wer dreimal ansetzt und einmal bezahlt, hinterlässt drei Versuche und eine Zahlung (C-7, 5.1)
  > **Angelegt wird ein Versuch dort, wo eine Zahlung beginnt** — in `start()`, also erst mit C-10/C-11. Der Kaufklick legte bis dahin einen an, dessen Klartext-Token den Request verließ und den **niemand las**: `findByHash()` hätte die Zeile nie wiedergefunden. Festgehalten hat sie nichts, was nicht im Bestellkopf steht (Zahlungsart, Titel, Betrag, Währung) — geblieben wäre ein Versuch in `open`, den der Zahlungsstand mitrechnet und den „offene Versuche abbrechen" (7.5) abbrechen will
- **Der Beleg-Schnappschuss nennt die Art jeder Zeile** und trägt eine Formatfassung. Ohne `lineType` stünde „Paket" zwischen den Artikeln, mit leerer Artikelnummer daneben. Eingebaut vor der Rechnungsgestaltung, die es braucht (C-8): Ein Schnappschuss wird **einmal** geschrieben — eine Rechnung von heute bekommt das Feld später nicht mehr. Wer keine `formatVersion` findet, liest Fassung 1 ohne `lineType`, und dort war jede Zeile ein Artikel (C-7, C-8)
- **Bestellungen sind nicht löschbar.** Der offensichtliche Grund ist die Aufbewahrungsfrist; der andere wöge schwerer: Eine gelöschte Bestellung gibt ihre Versand- und Zahlungsart zum Löschen frei, und ein Wiederherstellen aus dem Papierkorb erweckt danach einen Verweis auf etwas, das es nicht mehr gibt (C-7)
- **Eine Steuerklasse, die ein Produkt oder eine Versandart nutzt, ist nicht löschbar** (`TaxClassDeleteVoter`). Anders als bei den Versand- und Zahlungsarten geht es nicht um die Vergangenheit — eine Bestellung friert den **Satz** ein, nicht die Klasse —, sondern um die Gegenwart des Katalogs: Nach dem Löschen verweist das Produkt auf nichts, der Satz ist nicht auflösbar, und das Ergebnis ist ein Produkt ohne Preis und eine Warenkorbzeile ohne Betrag — **ohne Eintrag im Log und ohne Befund**, denn die Startseite läuft über die vorhandenen Klassen und eine gelöschte fällt aus der Schleife. Die Sätze der Klasse halten sie nicht fest, sie sind Kindzeilen. Die Wege, die ein Löschschutz nicht schließt — Papierkorb, Import, rohes SQL —, nennt `consho:tax:diagnose` in einem eigenen Abschnitt (A/C-12, der offene Punkt aus C-6)
- **Eine Zahlungsgebühr wird abgelehnt statt geraten versteuert.** Ob sie Nebenleistung zur Ware ist (dann anteilig) oder eigenständige Inkassoleistung (dann Normalsatz), ist offen; kein Kernmodul erzeugt heute eine, und Block E entscheidet es mit der Nachnahme in der Hand. Ein **Nachlass** dagegen wird gerechnet: Eine Entgeltminderung mindert das Entgelt der Ware, je Satz (C-7, Block E)

##### Rechtstexte, „Prüfen und kaufen", Bereitschaft (C-6)

- **Die Button-Lösung** (§ 8 Abs. 2 FAGG, § 312j Abs. 3 BGB): Im Schritt „Prüfen und kaufen" stehen die wesentlichen Merkmale, der Gesamtpreis samt Steuern, die Versandkosten und die Zahlungsart **unmittelbar über dem Knopf**, ohne etwas dazwischen. Die Beschriftung ist eine Auswahl aus drei zugelassenen Formulierungen und kein Freitext — fehlt der Hinweis auf die Zahlungspflicht, kommt gar kein Vertrag zustande, und ein freies Feld wäre der kürzeste Weg dorthin (C-6)
- **AGB und Widerrufsbelehrung** werden am Startpunkt als **je ein Inhaltselement vom Typ „Text"** gewählt, nicht als Seite: Beim Kauf wird genau dieses Element mit Prüfsumme eingefroren, und eine Seite mit drei Textelementen ließe offen, welchem zugestimmt wurde. Die Seite ergibt sich aus dem Element. Dazu Datenschutz- und Bestellseite am Startpunkt (C-6)
- **AGB-Häkchen je Shop zuschaltbar** (ab Werk aus — weder FAGG noch BGB verlangen eines; ohne Häkchen werden die AGB verlinkt, was rechtlich genügt). Kein Datenschutz-Häkchen: Die Bestellung stützt sich auf den Vertrag, nicht auf eine Einwilligung (C-6, C18)
- **Rechnungsabsender in sechs Einzelfeldern** am Shop. Nicht als Textblock, obwohl der schneller ausgefüllt wäre: Eine strukturierte E-Rechnung braucht die Teile getrennt, und aus einem Block sind sie nachträglich nicht zu gewinnen (C-6)
- **Prüfsumme über den Kaufwillen:** Das Formular trägt sie als verstecktes Feld, der Kaufklick vergleicht sie gegen eine **frisch gerechnete** Kasse. Weicht sie ab, wird nichts bestellt und nichts still korrigiert — wer €13,90 gelesen hat und €15,40 abgebucht bekäme, ist nicht gefragt worden. Zeitstempel, das AGB-Häkchen und Anzeigetexte zählen absichtlich **nicht** mit (C-6, 7.3)
- **Die harmonisierte Gewährleistungs-Mitteilung** (§ 4 Abs. 1 Z 12 FAGG, Pflicht seit 27.09.2026, Gestaltung verbindlich in der Durchführungsverordnung (EU) 2025/1960): Feld **Gewährleistungs-Mitteilung** am Startpunkt, Link im Checkout, eigener Befund. **Die Grafik bringt Consho nicht mit** — sie ist amtlich, darf nicht verändert werden und erscheint je EU-Sprache; ein mitgeliefertes Exemplar wäre für den nächsten Shop falsch oder bei der nächsten Veröffentlichung der Kommission still veraltet. Eine Seite je Startpunkt, weil die Sprache dort hängt. Dieselbe Linie beim amtlichen Widerrufs-Muster: Consho verlangt ein Element und prüft seine Erreichbarkeit, den Inhalt verantwortet der Betreiber (C-6)
- **Neun neue Befunde** (C-6): Startpunkt ohne Warenkorb- oder Bestellseite, Warenkorbseite ohne Warenkorb-Element, fehlender oder unerreichbarer Rechtstext, fehlende Datenschutzseite, fehlende Gewährleistungs-Mitteilung, unvollständiger Rechnungsabsender, fehlender Nummernkreis, wo eine gewählte Zahlungsart die Rechnung schon bei der Bestellung ausstellt. Alle neun sperren den Checkout des betroffenen Shops. Die Rechtstexte bekommen **zwei** Befunde: „nicht gewählt" und „gewählt, aber der Kunde kann es nicht lesen" sind verschiedene Arbeiten, und ein Text hinter einer Anmeldung gilt als nicht erteilt (C-6, 11.3)
- **Die Merkmale einer Variante am Namen:** „Wanderstock, rot, L" — nur die Werte, in der Reihenfolge der Achsen der Detailseite, in der Sprache des Warenkorbs. Warenkorb und Kasse zeigen sie, die Bestellzeile friert sie als Text ein; Rechnung, Mails und Backend lesen sie von dort (E2)
- **Die Kassenadresse verfällt nach 7 Tagen** ab der letzten Eingabe, auch wenn der Warenkorb bleibt (`checkoutDataAt`); Warenkörbe von vorher gehen nach ihrer letzten Änderung (E1)
- **Kein Kassenlink bei gesperrter Kasse:** Der Warenkorb fragt die Bereitschaft und zeigt „Bestellung derzeit nicht möglich" statt eines Links auf eine leere Seite (E4)

#### Block D — Nach dem Kauf

- **Zwei Salden statt Gefühl:** Forderung minus Zahlungen, und je Warenposition bestellt minus gemeldet versandt. Liste und Bestellseite lesen beide aus einer Stelle (`OrderBalanceReader`); nur Waren und nur **gemeldete** Lieferungen zählen. Eine stornierte, nie bezahlte Bestellung zeigt „nichts zu zahlen" (D-1)
- **Statusflags haben Vorbedingungen**: „Gilt als bezahlt", „Gilt als versendet" und das neue **„Schließt die Bestellung ab"** lassen sich nur setzen, wenn die Salden es hergeben — die Meldung nennt den offenen Rest („es sind noch 11,59 € offen"). Stornieren geht nur, solange nichts versandt ist. Die Stornierung steht danach an der Bestellung und bleibt (D-1)
- **Automatischer Bestellstatus** je Shop: nach vollständiger Zahlung, nach vollständiger Lieferung, wenn alles erledigt ist. Jeder Wechsel steht in der Versionshistorie der Bestellung unter „Consho" (D-1)
- **Zahlung erfasst → Folgen:** online vom Anbieter oder im Backend. Bei erstmals erledigtem Saldo die Rechnung, wenn die Zahlungsart „bei Zahlung" ausstellt, der Statuswechsel und die Mail „Zahlung erhalten" mit der Rechnung im Anhang; bei Online-Zahlung eine Kopie an den Betreiber. Eine Teilzahlung ändert nichts (D-1)
- **„Als versandt melden"** an einer Lieferung: Eine neue Lieferung kommt mit den offenen Warenmengen; die Meldung lehnt ein leeres Paket oder mehr als offen ab, stellt bei „Rechnung bei Versand" die Rechnung mit der ersten Meldung aus und schickt die Mail „Versendet" mit Inhalt und Sendungsnummer (D-1)
- **Was Folgen hatte, ist gesperrt:** Eine Zahlung oder Lieferung nach Beleg oder Mail öffnet schreibgeschützt und ohne Versionsmenü, lässt sich nicht löschen, nicht kopieren und nicht über „Mehrere bearbeiten" ändern; Korrektur per Gegenbuchung. Bestellungen lassen sich nicht mehr kopieren (D-1)
- **Widerrufsfunktion** nach § 356a BGB / § 13a FAGG: auf der Bestellseite „Vertrag widerrufen" → Erklärung (Name vorbefüllt, ganze Bestellung oder einzelne Positionen, Nachricht) → „Widerruf bestätigen"; der Knopf steht auch vor „Bestellung anzeigen" beim ersten Öffnen, und die Bestellbestätigung verlinkt auf die Erklärung; ist alles widerrufen (die ganze Bestellung oder jede Position), entfällt der Knopf (D-2)
- **Inhaltselement „Vertrag widerrufen"** für Käufer ohne die Mail: Bestellnummer, E-Mail der Bestellung und Name; „nicht gefunden" ohne Unterschied, Mail nur an die Adresse der Bestellung, 5 Versuche je IP in 15 Minuten. Die Seite dafür wird am Startpunkt gewählt (D-2)
- **Eingangsbestätigung** sofort per Mail, mit dem Inhalt der Erklärung und Datum **und** Uhrzeit des Eingangs, Kopie an den Betreiber. Der Widerruf wird vorher gespeichert und gilt auch, wenn die Mail scheitert; im Backend je Bestellung unter „Widerrufe" (D-2)
- **Widerrufsfrist und Zustellpuffer** je Shop (Vorgabe 14 und 7 Tage, 0 = keine Funktion): Die Funktion bleibt offen, solange Ware aussteht, und schließt am Ende des Tages „letzter Versand + Frist + Puffer". Warnung, wenn die Frist unter 14 Tagen liegt und der Shop in die EU oder den EWR liefert (D-2)
- **Befund „Funktion ‚Vertrag widerrufen' fehlt"**: sperrt den Checkout eines Shops mit Sitz in EU/EWR und Widerrufsfrist, sonst ein Hinweis (D-2)
- **„Widerruf bearbeiten"** im Backend: Erklärung und Fristen (Funktion offen bis, Erstattung fällig bis), dann der nächste Schritt — annehmen mit Mengen je Position oder ablehnen mit Begründung, die wörtlich an den Kunden geht; danach Rücksendung erfassen und Erstattung buchen. Ohne erfasste Rücksendung ein Hinweis auf das Zurückbehaltungsrecht, keine Sperre (D-3)
- **Annehmen senkt die Forderung** um die Waren, der Versandanteil kommt mit der Buchung dazu. Der Versandanteil wird bei Widerruf der ganzen Bestellung vorgeschlagen, sonst 0 (D-3)
- **„Erstattung buchen"**: alles erstattet → Storno der Rechnung, sonst eine **Rechnungskorrektur** mit den erstatteten Positionen, dazu die negative Zahlung — nur so viel, wie über die verbleibende Forderung hinaus bezahlt wurde; unbezahlt sinkt nur die Forderung. Mail an den Kunden mit dem Beleg im Anhang. Fehlt der Nummernkreis, wird nichts gebucht und die Meldung nennt ihn (D-3)
- **Ohne Rechnung und nicht alles widerrufen** stellt „Erstattung buchen" die Rechnung mit aus, dann die Korrektur; der spätere Versand stellt keine zweite aus. Diese Rechnung trägt **keinen Giro-Code** — ihr Betrag ist nicht der zu zahlende —, und die Mail nennt den verbleibenden Betrag (D-3)
- **Menüpunkt „Widerrufe"** mit Spalten wie bei den Bestellungen, vorn drei Symbole (Widerruf, Rücksendung, Rückzahlung), überfällige Erstattung rot; **Befund auf der Startseite** bei offenen Widerrufen und fehlendem Nummernkreis für Rechnungskorrekturen (D-3)
- **Reklamationen als Merker** an der Bestellung (D-3)
- In der Bestellliste ist das Symbol „Widerrufe" nur bei einer Bestellung mit Widerruf aktiv, sonst gesperrt; „Reklamationen" ohne Eintrag grau, bleibt aber anklickbar, um die erste anzulegen (D-3)
- Die Bestellseite nennt Rechnungskorrekturen bei den Belegen (D-3)
- **Basisgruppe der Kunden** je Shop als Pflichtfeld, neben den Gruppen für Nettopreise und geprüftes Alter in drei Spalten; ein Hinweis auf der Startseite nennt Shops ohne Gruppe (D-4)
- **Menüpunkt „Kunden"**, berechnet statt gepflegt: Mitglieder mit Bestellung, Gäste nach E-Mail-Adresse, Konten der Basisgruppe ohne Bestellung; ein Gast mit der Adresse eines Mitglieds desselben Shops gehört zu diesem. Filter nach Shop, Suche, je Kunde die Bestellungen mit Links (D-4)
- **Inhaltselement „Meine Bestellungen"**: die Bestellungen des angemeldeten Mitglieds im Shop der Seite; ein Klick prüft die Zugehörigkeit und öffnet die Bestellseite über einen Link, der eine Stunde gilt. Bestellungen als Gast unter der Kontoadresse erscheinen nach Bestätigung der Adresse per Mail — Contao ändert die Adresse eines Mitglieds ohne Bestätigung (D-4)
- **Bestätigung einer E-Mail-Adresse** als Dienst für mehrere Stellen: Token über Contaos Opt-in, Mail über den Transport des Shops; bestätigt wird per Knopf, nie durch das Öffnen des Links, angemeldet im anfordernden Konto; begrenzt je Konto und je Adresse (D-4)
- Abgelaufene Bestell-Tokens werden täglich gelöscht (D-4)
- **Aufbewahrungsfrist** je Shop in Jahren (Pflicht, ohne Vorgabe; die Hilfe nennt AT 7 Jahre nach § 132 BAO und § 212 UGB, DE 8 Jahre für Buchungsbelege nach § 147 AO und § 257 HGB), gezählt ab Schluss des Kalenderjahres des jüngsten Belegs; Warnung ohne Frist, Ankündigung 30 Tage vor einer automatischen Anonymisierung (D-5)
- **Anonymisieren nach Fristende**, täglich und je Shop abschaltbar: Name, Adressen, E-Mail, Telefon, Geburtsdatum und UID verschwinden aus Bestellung, Beleg-Schnappschuss, Widerruf und Reklamation, dazu Verwendungszweck, Sendungsnummer, Anbieter-Referenz, Versionen, Links und archivierte PDFs. Nummern, Beträge, Steuer, Positionen und Daten bleiben (D-5)
- **Auskunft** auf der Kundenseite: ZIP mit allen Daten der Person als JSON und den Belegen als PDF (D-5)
- **Löschantrag** auf der Kundenseite: abgelaufene Bestellungen sofort anonymisiert, Bestellungen in der Frist vermerkt und am Fristende anonymisiert; Warenkörbe, offene Bestätigungen und die Consho-Felder des Kontos sofort. Mit Bestätigungshäkchen, nur mit dem Recht, die Bestellungen zu bearbeiten, und als Ganzes oder gar nicht (D-5)
- Die Kundenübersicht sieht aus wie Contaos Listen: Operationen am Zeilenende, Suche und Filter in der rechten Spalte, die Anzahl in „Anzeigen" (D-5)
- Mitgliedskonto und Bestellung öffnen sich von der Kundenseite aus im Popup, statt über ihr „Zurück" in „Mitglieder" oder „Bestellungen" zu führen (D-5)
- Die Mail zur Bestätigung einer Adresse schreibt die Adresse nicht mehr ins System-Log (D-5)
- **Generator-Hinweis** `<meta name="generator" content="Consho">` auf Shopseiten, neben Contaos eigenem und ohne Versionsnummer (D-6)
- **Links zur Bestellseite laufen ab:** aus Mails nach 90 Tagen, aus Weiterleitungen (nach dem Kauf, nach der Zahlung) nach einem Tag. Jede weitere Mail zur Bestellung bringt einen frischen Link; bestehende Tokens bekommen per Migration ihr Ablaufdatum, die nie ausgegebenen Widerrufs-Tokens werden gelöscht (D-6)
- **Hinweis, wenn ein Status dem Saldo widerspricht** — etwa „bezahlt", obwohl erstattet wurde; Consho ändert den Status nicht selbst. **Warnung** bei einem stornierenden Status als Ziel „nach Zahlung" oder „nach Lieferung": dieser Wechsel findet nie statt. „Wenn alles erledigt ist" darf stornieren — etwa nach einem vollen Widerruf vor dem Versand (D-7)
- **Zustellbarkeit auf der Testmail-Seite:** SPF, DMARC und ob der Absender zur Anmeldung passt — die Prüfung gab es seit Block A, aufgerufen wurde sie nie. Dazu ein Hinweis, wenn die Absender-Domain zu keinem Startpunkt des Shops passt (D-7)
- **„Zahlung erhalten" und die Eingangsbestätigung eines Widerrufs nennen die Bestellung** — Datum, Anschrift, Versandart, Artikel —, wie die Versandmail. Ohne diesen Block landeten beide bei Gmail im Spam (D-7)
- **Mails zu digitalen Inhalten:** Die Bestellbestätigung sagt, wann digitale Inhalte auf der Bestellseite stehen — gleich, nach Zahlungseingang, nach Ablauf der Widerrufsfrist mit Datum, oder beides. „Zahlung erhalten" meldet sie als bereit, wenn die Zahlung sie freigegeben hat. Eine eigene Mail „Ihre digitalen Inhalte" kommt nur nach einer Freigabe, die keine andere Mail ankündigt (Fristende, nachgefüllter Schlüsselvorrat), mit den freigegebenen Artikeln und dem Link zur Bestellseite — Schlüssel stehen in keiner Mail (F-7)
- **Auslieferung „Schlüssel aus dem Vorrat":** Codes werden am Artikel unter „Schlüssel einfügen" eingefügt, einer je Zeile, Doppelte übersprungen; die Beschriftung nennt, wie viele frei sind, die Schaltfläche „Schlüssel" zeigt den Vorrat. Jedes Stück bekommt einen Code — alle oder keiner, sonst wartet die Freigabe auf Nachschub. Die Codes stehen auf der Bestellseite, nicht in einer Mail. Vergebene Codes sind nicht löschbar, beim Kopieren eines Artikels wird der Vorrat nicht mitkopiert. Ein Hinweis nennt leere Vorräte und solche unter der Warnschwelle am Artikel (F-6)
- **Auslieferung „Datei":** Am Artikel wird eine Datei aus einem geschützten Ordner gewählt (ein öffentlicher wird abgelehnt); eine Variante ohne eigene übernimmt die des Grundprodukts. Die Bestellseite zeigt unter „Digitale Inhalte" die Berechtigungen mit Ende und einen Knopf „Herunterladen" — eine Aktion der Bestellseite, kein eigener Link, gestreamt und nur mit gültiger, nicht gesperrter Berechtigung. Jeder Download wird mit Zeitpunkt protokolliert, ohne IP-Adresse. Ein Hinweis nennt Artikel ohne abrufbare Datei; deren Bestellungen werden erst freigegeben, wenn die Datei da ist (F-5)
- **Berechtigungen und Freigabe digitaler Positionen:** Eine Berechtigung je digitaler Bestellzeile, mit Menge, Freigabedatum und optionalem Ende (Laufzeit in Monaten am Produkt, 0 = dauerhaft); unter der Bestellung „Berechtigungen", dort Ende änderbar und sperrbar. Freigegeben wird bei „Auf Rechnung" mit der Bestellung, sonst mit dem Zahlungseingang — mit Zustimmung (sobald die Bestellbestätigung verschickt ist) oder bei Geschäftskunden sofort, sonst nach Ablauf der Widerrufsfrist — ab Vertragsschluss bis zum Ende des letzten Tages plus Kulanz, wie das Widerrufsfenster (stündlicher Cron). Ein noch nicht entschiedener Widerruf hält die Freigabe an. Die Freigabe gilt als Lieferung: Consho meldet die digitalen Zeilen selbst als geliefert, Rechnung beim Versand und Statuswechsel laufen wie beim Paket, ohne „Versendet"-Mail. Paketlieferungen im Backend schlagen digitale Zeilen nicht mehr vor, freigegebene digitale Mengen sind nicht widerrufbar; nach einer Stornierung oder einem angenommenen Widerruf der Zeile gibt die Bestellseite nichts mehr heraus. Auslieferungsarten kommen über die Andockstelle `consho.delivery_handler` (F-4)
- **Zustimmung zum vorzeitigen Beginn bei digitalen Inhalten:** Enthält der Warenkorb eine digitale Position, fragt die Prüfseite einen Verbraucher, ob die Bereitstellung vor Ablauf der Widerrufsfrist beginnen darf und er dadurch sein Widerrufsrecht verliert (§ 18 Abs. 1 Z 11 FAGG, § 356 Abs. 6 BGB) — ein Häkchen, freiwillig, Text in der Sprachdatei. Der Zeitpunkt des Kaufklicks kommt an die Bestellung, die Bestellbestätigung hält die Zustimmung fest. Geschäftskunden (Netto-Kundengruppe oder geprüfte UID) werden nicht gefragt und als solche an der Bestellung vermerkt (F-3)
- **Elektronische Zustellung:** Enthält der Warenkorb nur digitale Positionen, bietet der Versandschritt statt der Versandarten die elektronische Zustellung an — ohne Kosten, ohne Einrichtung, nicht abschaltbar. Der Schritt bleibt, die Altersprüfung läuft wie bei einer Versandart ohne Prüfung an der Tür (nur altersgeprüfte Kundengruppen). Die Bestellung trägt „Elektronische Zustellung" als Versandart (F-2)
- **Digitale Güter erkannt:** Ein Produkttyp der Art „digital" oder „Dienstleistung" macht seine Artikel nicht-körperlich (bei Varianten zählt der Typ des Grundprodukts). Der Checkout fragt nur noch nach Versand, wenn mindestens eine Position körperlich ist; die Art der Position wird beim Kauf an der Bestellposition eingefroren. Artikel ohne Produkttyp gelten als körperlich (F-1)
- **Beträge an den Versand- und Zahlungsarten im Checkout**, wo es einen gibt — auch die Nachnahmegebühr steht schon bei der Auswahl, nicht erst auf der Prüfseite (E-7)
- **Lieferdatum auf der Rechnung beim Versand:** Entsteht die Rechnung mit oder nach der Versandmeldung, nennt sie den Tag der Lieferung statt eines voraussichtlichen Zeitraums; nach einer Teillieferung dazu den voraussichtlichen Tag der Restlieferung — Werktage je Bestellung, mit Grundwert am Shop (E-6b)
- **Element „Versandkosten"** zeigt die Versandarten mit Ländern, Preisen (Pauschale oder Gewichtsstaffel), Grenzen und Nachnahme aus den Daten; die Seite wird am Startpunkt gewählt, ein Hinweis nennt Startpunkte ohne sie (E-6)
- **Telefon für den Paketdienst:** Braucht der Paketdienst der gewählten Versandart die Nummer des Empfängers, fragt der Checkout danach, und nur dann steht sie an der Bestellung — Anonymisierung und Auskunft schließen sie ein (E-6)
- **Lieferländer und Grenzen je Versandart:** „Liefert nach" (leer = alle Lieferländer des Shops) sowie Höchstmaße für längste Seite, Gurtmaß und Gewicht je Stück — darüber wird die Versandart nicht angeboten. Der Checkout zeigt nur Länder, in die eine Versandart liefert; ein angehaktes Lieferland ohne Versandart nennt eine Warnung (E-5)
- **Versandart „Gewichtsstaffel":** Preiszeilen mit Obergrenze in kg; es gilt die kleinste Stufe, in die das Paket passt, darüber wird die Versandart nicht angeboten. Das Paketgewicht kommt aus dem Katalog — Versandgewicht vor Produktgewicht, Variante vor Grundprodukt —, und Versandarten bekommen jetzt Gewicht und Maße jeder Position (E-4)
- **Zahlungsart „Nachnahme":** nur mit einer Versandart, die kassiert — bei der Versandpauschale ein Häkchen „Nachnahme möglich"; Rechnung beim Versand, optionale Gebühr netto in einer Währung, deren Steuer der Betreiber wählt. Eine Warnung nennt eine Nachnahme mit Gebühr ohne Steuerwahl, die deshalb nicht angeboten wird (E-3)
- **Zahlungsart „Auf Rechnung":** Rechnung beim Versand mit „Zahlbar bis" (Zahlungsziel in Tagen), Bankverbindung und Giro-Code wie bei Vorkasse; einschränkbar auf Kundengruppen, einen Höchstbetrag in einer Währung und gleiches Rechnungs- und Lieferland. Keine Gebühr. Die Bestellung bleibt offen bis zur erfassten Zahlung; ein Hinweis nennt Rechnungen über dem Zahlungsziel (E-2)
- **Steuer auf eine Zahlungsgebühr wählt der Betreiber an der Zahlungsart:** anteilig nach Warenwert wie der Versand oder mit einer festen Steuerklasse. Ob eine Zahlungsgebühr Nebenleistung oder eigene Leistung ist, entscheidet Consho nicht; eine Zahlungsart mit Gebühr ohne diese Wahl wird im Checkout nicht angeboten. Bisher scheiterte eine solche Bestellung erst beim Kaufen-Klick (E-1)
- **„Neuen Link anfordern"** auf der Bestellseite statt einer 404: Bestellnummer und E-Mail, der Link geht an die Adresse der Bestellung, dieselbe Antwort bei Treffer und Fehlgriff, begrenzt je IP (5 in 15 Minuten) und je Adresse (3 je Stunde) (D-6)

#### Block Abo — Abonnements für digitale Produkte

- **„Verträge hier kündigen"** als Inhaltselement (§ 312k BGB), ohne Anmeldung: Knopf → Bestätigungsseite mit Art der Kündigung (ordentlich oder außerordentlich mit Grund), Name, Abonummer und E-Mail-Adresse des Abos, Zeitpunkt (leer = frühestmöglich) → „jetzt kündigen" → Ergebnisseite mit der ganzen Erklärung samt Datum und Uhrzeit zum Speichern oder Drucken, unter einer signierten Adresse. Fünf Versuche je IP in 15 Minuten; gefunden wird das Abo über die Adresse irgendeiner seiner Bestellungen, bestätigt wird an die des Abos. Seitenfeld „Seite ‚Verträge hier kündigen‘" am Startpunkt (Abo-7)
- **Frühestmöglicher Termin** einer ordentlichen Kündigung aus der eingefrorenen Regel: in der Mindestlaufzeit mit gewahrter Frist zu deren Ende, „endet" immer dann; „gleiche Laufzeit" ohne gewahrte Frist zum Ende der nächsten Runde, deren Stichtag noch offen ist; „unbefristet" Eingang + Frist. Ein späterer Wunschtag gilt, ein früherer wird hochgesetzt und so bestätigt. Die Kündigung setzt das Vertragsende; bis dahin wird abgerechnet und auf Verzug geprüft, danach endet das Abo, eine Erinnerung kommt nicht mehr (Abo-7)
- **Außerordentliche Kündigung** wird mit Grund festgehalten und wirkt erst, wenn der Betreiber sie im Backend unter „Abos → Kündigungen" annimmt (mit Vertragsende) oder mit Begründung ablehnt; beides geht dem Kunden per Mail zu. Die Erklärung selbst ist im Backend nicht änderbar (Abo-7)
- **Ein späteres Kündigungsende kostet angebrochene Perioden — gesagt, bevor und nachdem gekündigt wird:** Die Bestätigungsseite sagt, dass Abrechnungszeiträume, die vor einem späteren Ende beginnen, noch voll berechnet werden, und nennt unter „Meine Abos" das frühestmögliche Ende; Ergebnisseite und Eingangsbestätigung sagen es, wenn das Ende dahinter liegt. Die Ergebnisseite ist 90 Tage abrufbar und sagt danach, dass sie abgelaufen ist (Abo-7)
- **Eingangsbestätigung der Kündigung** sofort per Mail mit Inhalt, Eingang mit Uhrzeit und Zeitzone und Vertragsende, Kopie an den Betreiber; ging sie nicht hinaus, zeigt die Kündigung das und das Log sagt es (Abo-7)
- **„Meine Abos"** als Inhaltselement für die geschützte Kontoseite: Abos des Kunden im Shop mit Produkt, Modell, Stand, nächster Abrechnung und Ende, Link zur Bestellseite des Kaufs und „Kündigen" über dieselbe Bestätigungsseite ohne Abonummer und E-Mail, der Name aus dem Konto vorausgefüllt. Das Vertragsende einer außerordentlichen Kündigung nimmt der Betreiber als Tag an (Abo-7)
- **Befund „Verträge hier kündigen fehlt"** (Warnung) für einen Shop, der Abos verkauft, ohne erreichbare Seite mit dem Element — auch eine geschützte Seite zählt nicht; **Befund „Wartende Kündigungen"** je Shop für außerordentliche Kündigungen ohne Entscheidung (Abo-7)
- **Ein beendetes Abo mit ruhender Berechtigung** wird frei, sobald nichts mehr überfällig ist (Abo-7)
- **„Lizenz verlängern"** unter „Meine Abos" an Abos, die enden (gekündigt, *Endet*, beendet): nur wenn das Modell dem Kunden noch angeboten wird und einen Preis hat, mit dem heutigen Preis daneben; der Klick legt eine Zeile mit Modell und fester Menge des alten Abos in den Warenkorb. Das neue Abo beginnt am Ende des alten, übernimmt Berechtigung und Schlüssel und lässt sich nur einmal je altem Abo kaufen; offene Rechnungen des alten Abos lassen die übernommene Lizenz ruhen. Es beginnt dort, wo die bezahlte Lizenz des alten endet, nicht am Vertragsende; eine stornierte Verlängerung gibt die Sperre zurück und endet. Die Kasse sagt beim Zustimmungskasten, dass ohne Zustimmung die Lizenz erst nach der Widerrufsfrist übergeht. Menge und Modell eines laufenden Abos sind nicht änderbar (Abo-7b)
- **Storno der Kaufbestellung beendet das Abo** — vorher rechnete es weiter Folgebestellungen „Auf Rechnung" ab (Abo-Nachlese)
- **Folgerechnungen mit der Rechnungsadresse aus dem Kundenkonto**, solange das Land gleich bleibt und nur mit bestätigter E-Mail; wechselt das Land, bleibt die bisherige Anschrift und der Befund „Abo-Kunde hat das Land gewechselt" meldet es (Abo-Nachlese)
- **Prüfseite netto für die Nettogruppe** mit „zzgl. USt." wie Produktseite und Warenkorb; der Regeltitel eines Jahresabos zieht beim Übergang auf monatlich mit (Abo-Nachlese)
- **Seite „Meine Abos" am Startpunkt** (optional): die Erinnerung vor dem Ende eines Abos verlinkt dorthin zum Verlängern, sonst wie bisher auf die Produktseite (Abo-7b)
- **Widerruf einer Dienstleistung**: die Frist läuft ab dem Kauf, nicht ab einer Lieferung; die Freigabe mit Zustimmung schließt das Fenster nicht, eine freigegebene Dienstleistung bleibt widerrufbar. Digitale Inhalte unverändert (Abo-8)
- **Abo-Zeilen nur ganz widerrufbar** — auf der Bestellseite als Kästchen statt Mengenfeld, beim Erfassen und bei der Annahme durchgesetzt (Abo-8)
- **Angenommener Widerruf beendet das Abo** der widerrufenen Zeile sofort und sperrt dessen Berechtigung; eine widerrufene Verlängerung gibt die Lizenz ans alte Abo zurück wie beim Storno (Abo-8)
- **Wertersatz für Dienstleistungen**: Vorschlag bei der Annahme (Zeilenbetrag × begonnene Tage von der Freigabe bis zum Eingang / Tage der bezahlten Periode; ohne Zustimmung oder Freigabe 0), in der Widerrufsmaske mit Rechnung und änderbarem Betrag; er mindert die Gutschrift der Zeile, die Rechnung wird dann korrigiert statt storniert, die Forderung bleibt bis dahin um ihn höher. Die Mail „Erstattung gebucht" nennt ihn und das beendete Abo (Abo-8)
- **Abo-Liste** mit den Spalten „Nächste Abrechnung" und „Endet am" und einem Link zur Kaufbestellung; die Widerrufsmaske nennt die Abos der Bestellung (Abo-8)
- **Erinnerung vor dem Ende der Mindestlaufzeit** um den Erinnerungsvorlauf der Aboregel, einmal je Laufzeit, in vier Fassungen: endet (mit Link zum Neukauf), verlängert sich um die volle Mindestlaufzeit, läuft jederzeit kündbar zu den bisherigen Bedingungen weiter, endet als Altregel ohne monatliche Zahlung — jeweils mit dem letzten Kündigungstag. Geht die Mail nicht hinaus, versucht der nächste Lauf es erneut (Abo-6)
- **Am Ende der Mindestlaufzeit** endet das Abo, verlängert sich um die volle Mindestlaufzeit (vom Beginn aus gerechnet) oder läuft monatlich weiter, jederzeit kündbar. Eine Umwandlung eines Jahresabos in den Preis des Monatsabos gibt es nicht (Variante A); eine Altregel „jederzeit kündbar" ohne monatliche Zahlung endet. Ein bekanntes Ende beendet ein Abo in jedem Zustand. `consho:subscription:run` und der Cron führen Erinnerung, Abrechnung, Übergang, Abrechnung und Zahlungsstand in dieser Reihenfolge aus (Abo-6)
- **Eine Steuerklasse ist wieder löschbar**, wenn nur noch beendete Abos an ihr hängen (Abo-6)
- **„Speichern und duplizieren"** nimmt Shop-Zuordnung und Eigenschaften mit, bei einer Variante nicht deren Achsenwerte (Abo-5, Abo-6)
- **Zahlungsbereich einer Bestellung** zeigt Beträge als Geld („1,20 €") statt als Dezimalzahl (Abo-5)

- **Verzug:** Ist eine Bestellung eines Abos — der Kauf oder eine Folgebestellung — nach Zahlungsziel und Nachfrist (Kalendertage, an der Aboregel, eingefroren am Abo) nicht beglichen, ruht das Abo und jede Berechtigung daran: kein Download, keine Schlüssel auf der Bestellseite („ruht, bis die offene Rechnung bezahlt ist"). Mit der Zahlung, die die Bestellung begleicht, lebt es sofort wieder auf, nach einer Stornierung spätestens mit dem nächsten stündlichen Lauf. Der Zustand wird jedes Mal aus den Bestellungen berechnet; abgerechnet wird auch im Ruhen weiter, Consho kündigt und mahnt nicht (Abo-5)
- **Mails „Ihr Abo ruht"** mit der offenen Rechnung im Anhang, Zahlungsziel und offenem Betrag, Kopie an den Betreiber, und **„Ihr Abo ist wieder aktiv"** an den Kunden (Abo-5)
- **Befund „Ruhende Abos"** je Shop als Hinweis; die Berechtigungsliste im Backend zeigt „ruht seit …" (Abo-5)
- **`consho:subscription:run`** führt alle Stufen des Abo-Crons sofort aus: Abrechnung, dann Zahlungsstand (Abo-5)
- **`EntitlementQuery` als Andockstelle für Module:** ob eine Berechtigung jetzt gilt (nicht gesperrt, nicht ruhend, nicht abgelaufen, Bestellzeile nicht storniert oder widerrufen) und welche ein Kunde für ein Produkt hat; die Bestellseite fragt dieselbe Stelle (Abo-5)
- **„Zahlungsart ändern" an einer Folgebestellung** bietet jede Zahlungsart an, aber ohne Gebühr und ohne Nachlass — der Vertragspreis bleibt. Eine Bestellung eines Abos behält beim Wechsel ihr Zahlungsziel; nach dem Ziel ist kein Wechsel mehr möglich (Abo-4, Abo-5)
- **Befund „Startpunkt ohne Domain"**: Mails aus Cron und Konsole — Abo-Rechnungen, „Ihre digitalen Inhalte" — verlinken sonst auf `localhost`. Still, sobald der Startpunkt eine Domain hat oder `framework.router.default_uri` gesetzt ist (Abo-4)

- **Folgebestellungen:** Zu Beginn jeder Periode innerhalb der Mindestlaufzeit entsteht je Abo eine Folgebestellung „Auf Rechnung" — auch wenn die erste Zahlung Vorkasse war — mit dem Preis, den Bedingungen, dem Namen und der Artikelnummer vom Kauf; nur der Steuersatz folgt dem geltenden Recht. Die Folgeposition gilt sofort als geliefert, das stellt die Rechnung samt Zahlungsziel aus; die bestehende Berechtigung reicht bis zum neuen Periodenende, ein neuer Schlüssel wird nicht vergeben. Versäumte Perioden werden einzeln nachgeholt (Abo-4)
- **Cron und Befehl:** `SubscriptionCron` stündlich neben der digitalen Freigabe; `consho:subscription:bill` führt denselben Lauf sofort aus, ohne Möglichkeit, ein anderes Datum vorzugeben (Abo-4)
- **Mail „Ihre Rechnung zum Abo"** mit Rechnung im Anhang, Leistungszeitraum und Link zur Bestellseite, ohne Widerrufsbelehrung — eine Folgebestellung öffnet kein neues Widerrufsfenster; Kopie an den Betreiber (Abo-4)
- **Rechnung und Bestellseite nennen Abo und Leistungszeitraum** einer Folgebestellung; der Zeitraum ist an der Bestellung eingefroren. Rechnungs-Schnappschuss Fassung 7 (Abo-4)
- **Befund „Abos ohne Zahlungsart Auf Rechnung"**, wenn ein Shop Abos verkauft und keine Rechnungs-Zahlungsart hat — dann entstehen keine Folgebestellungen, und das Log sagt es je Abo (Abo-4)
- **Eine Folgebestellung bietet keinen Widerruf an** — das Widerrufsfenster gehört zum Kauf, nicht zu jeder Periode (Abo-4)
- **Die Rechnungs-PDF entsteht erst nach dem Abschluss** der digitalen Freigabe bzw. der Abo-Abrechnung, nicht mitten darin: Scheitert danach noch etwas, bleibt keine Datei zu einer wieder freigegebenen Rechnungsnummer zurück (Abo-4)
- **Das Abo entsteht beim Kauf:** je Abo-Position ein Abo in derselben Transaktion wie die Bestellung, mit Nummer aus der Bestellnummer und der laufenden Nummer der Abo-Position (`WEB-00083-1`, kein eigener Nummernkreis). Eingefroren sind die Werte der Aboregel, Netto je Lizenz, Menge, Steuerklasse, Währung, Reverse Charge, Geschäftskunde, Art (digital oder Dienstleistung) und der Bedingungstext; der Steuersatz folgt dem geltenden Recht. Ohne Kundenkonto oder mit einer eben verschwundenen Regel wird nicht gekauft (Abo-3)
- **Perioden vom Kauf aus:** jede Grenze ist Beginn + n Monate, am Monatsende geklemmt (31.01. → 28.02. → 31.03.), zur Uhrzeit des Kaufs in der Zeitzone der Installation — auch über die Zeitumstellung (Abo-3)
- **„Abos" im Backend** direkt nach den Bestellungen, schreibgeschützt: Liste mit Nummer, Kunde, Artikel, Modell, Zustand und Periodenende, dazu die Details (Abo-3)
- **Die Berechtigung einer Abo-Position verweist auf ihr Abo** und endet mit der bezahlten Periode statt nach der Laufzeit des Einmalkaufs (Abo-3)
- **Eine Steuerklasse, an der ein Abo hängt, ist nicht löschbar**, und `consho:tax:diagnose` nennt ein Abo mit verwaister Klasse bei seiner Nummer — jede Folgeabrechnung fragt die Klasse neu (Abo-3)
- **Modellwahl im Kaufformular:** Wird ein Produkt im Abo verkauft, bietet die Produktseite Einmalkauf und Aboregeln als Auswahl an, je mit Betrag und Bedingungen („1,00 € / Monat · Laufzeit 1 Jahr · danach unbefristet, jederzeit mit 14 Tagen Frist kündbar"); vorausgewählt ist das erste Modell in der Reihenfolge am Produkt, Einmalkauf zuerst. Ein reines Abo-Produkt zeigt oben den Preis seines ersten Modells und im strukturierten Markup keinen Preis. Nur Ziffern gelten als Modell — alles andere wird als „nicht erhältlich" abgelehnt, nie als Einmalkauf gelesen (Abo-2)
- **Wer welches Modell bekommt, entscheidet eine Stelle:** die Verkaufsart des Produkts und die Kundengruppen der Aboregel (leer = alle, wie ein Gruppenpreis). Eine Regel „verlängert sich jeweils um die volle Mindestlaufzeit" beschränkt der Betreiber über die Gruppen auf Geschäftskunden; steht sie weiter offen, sagt es ein Hinweis (Abo-2, Variante A)
- **Das Modell an der Warenkorbzeile:** dasselbe Modell zweimal erhöht die Menge (Lizenzen), ein anderes Modell desselben Artikels ist eine eigene Zeile; Preis und Bedingungen je Modell, beim Anmelden bleibt das Modell erhalten. Ein Modell, das dem Besucher nicht mehr angeboten wird, steht als nicht verkäuflich da (Abo-2)
- **Ein Abo braucht ein Kundenkonto:** Ein Gast darf es in den Warenkorb legen, der Warenkorb sagt vorher, dass die Kasse die Anmeldung verlangt — auch in einem Shop mit Gastbestellung (Abo-2)
- **Zustimmungskasten je Art:** Bei einer Dienstleistung lautet der Satz „Ich verlange ausdrücklich, dass Sie vor Ablauf der Widerrufsfrist mit der Erbringung der Dienstleistung beginnen …" (§ 10 FAGG, § 356 Abs. 5 Nr. 2 BGB), bei gemischtem Warenkorb stehen beide Sätze in einem Kasten; die Bestellbestätigung hält den passenden Satz fest. Text in der Sprachdatei, änderbar (Abo-2)
- **Die Bestellzeile friert das Abo ein:** Aboregel, Bedingungen in der Bestellsprache und Art; Bestellseite, Bestätigung, Betreibermail und Rechnung zeigen die Bedingungen an der Zeile. Der Rechnungs-Schnappschuss trägt sie ab Fassung 6 (Abo-2)
- **Aboregeln** im Bereich „Einrichten": Laufzeit (Zahl und Einheit), Zahlungsintervall in Monaten (0 = eine Zahlung), Verlängerung (endet / verlängert sich jeweils um die volle Mindestlaufzeit / läuft weiter, jederzeit kündbar — mit Beispiel ab Monat 13 in der Feldhilfe), Kündigungsfrist, Erinnerungsvorlauf, Nachfrist und Kundengruppen. Beim Speichern geprüft: das Intervall teilt die Laufzeit, „jederzeit kündbar" nur mit monatlicher Zahlung und höchstens 28 Tagen Frist, die Erinnerung kommt vor der Kündigungsfrist. Eine Regel mit Preiszeile ist nicht löschbar; eine geänderte Regel macht die Katalogseiten ungültig (Abo-1, Abo-2)
- **Verkaufsart am Produkt:** Einmalkauf und/oder Abo mit Auswahl der Aboregeln in eigener Reihenfolge, für digitale Produkte und Dienstleistungen; bestehende Produkte bleiben Einmalkauf, Varianten übernehmen die Einstellung des Grundprodukts, körperliche Ware ist immer Einmalkauf. Die Preiszeile hat die Spalte „Verkauft als" und bietet genau die Arten des Produkts an; ein Hinweis nennt eine angebotene Art ohne Preis und ein Produkt, das Verbraucher nicht kaufen könnten. Listenpreis, Gruppenpreis- und Gleichstand-Prüfungen lesen nur Einmalkauf-Zeilen (Abo-1)
- **Mail „Abbuchung zu Ihrem Abo"**, wenn eine Abbuchung mit dem Mandat als ausstehend startet: Betrag, Zeitraum, Zahlungsart, die Rechnung folgt mit der Zahlung. Ob eine Vorabankündigung Pflicht ist, ist nicht geprüft (E7)
- **Zahlungsziel verschieben** an jeder offenen, nicht stornierten Bestellung mit Zahlungsziel — nur auf einen späteren Tag, ohne Mail an den Kunden, mit Eintrag im Systemlog. Ein Abo, das nur wegen dieser Bestellung ruht, läuft sofort wieder. Die Stundung ohne erfasste Scheinzahlung (E8)
- **Entscheidung über eine Kündigung erneut senden:** `decisionSentAt` hält fest, wann die Entscheidungsmail hinausging; ging sie nicht hinaus, warnt `decisionNotSent`, und „Entscheidung erneut senden" an der Kündigung holt es nach. Entscheidungen von vorher stehen auf 0 (E10)

#### Block Dienstleistung

- **Art am Produkttyp** — körperliche Ware, digital oder Dienstleistung — statt des Häkchens „Körperliche Ware"; sie bestimmt Versand, Produktsicherheit, Widerruf, Steuerland und ob ein Abo verkauft werden kann, und wird beim Kauf an Bestellzeile und Abo eingefroren. Das Produktfeld „Widerruf wie" entfällt, die Widerrufsart folgt aus der Art. Keine Übernahme alter Spalten: bestehende Installationen werden neu aufgesetzt (Dienstleistung)
- **Abo auch für Dienstleistungen**, etwa eine Mitgliedschaft im Fitnesscenter (Dienstleistung)
- **Steuerland je Zeile:** Eine Dienstleistung wird im Land des Shops versteuert, Ware und digitale Produkte im Land des Kunden — im Warenkorb, in der Bestellung (neues Feld „Steuerland" an der Zeile) und in Folgerechnungen. Versand und Zahlungsart folgen der Lieferung, Reverse Charge gilt weiter für den ganzen Korb; ein Dienstleistungs-Abo übernimmt eine neue Anschrift auch aus dem Ausland ohne Befund „Land gewechselt" (Dienstleistung)
- **Rechnung mit Steuerland:** Der Rechnungs-Schnappschuss (Fassung 8) friert das Steuerland je Zeile ein. Tragen die besteuerten Zeilen mehr als ein Land, nennen Steuerübersicht und Zeilen das Land vor dem Satz („AT 20 %", „FR 20 %") statt gleiche Sätze zweier Länder zusammenzufassen; mit einem Land und bei Reverse Charge wie bisher (Dienstleistung)
- **Produktmaske nach Art:** Abschnitt „Auslieferung und Gültigkeit" — körperlich ohne, Dienstleistung ohne Auslieferungsart, Datei und Schlüssel, digital mit allem; der Produkttyp schickt die Maske beim Wechsel ab (Dienstleistung)
- **Freischaltung statt Bereitstellung:** Eine Dienstleistung wird ohne Auslieferung freigegeben; Bestellseite („freigeschaltet", beim Abo „läuft"), Bestätigung, Zahlungsmail und Freigabemail sagen es so, bei gemischten Bestellungen beides (Dienstleistung)
- **„Leistung erbracht"** an der Bestellzeile einer freigeschalteten Dienstleistung ohne Abo, mit Rückfrage, nicht zurücknehmbar; mit Zustimmung zum vorzeitigen Beginn endet damit das Widerrufsrecht für die Zeile (§ 356 Abs. 4 BGB, § 18 Abs. 1 Z 1 FAGG). Die Bestellseite zeigt „erbracht am …" (Dienstleistung)
- **Widerrufene einmalige Dienstleistung wird gesperrt**, wenn die ganze Menge widerrufen ist (Dienstleistung)
- **Art je Zeile** in der Liste der Bestellzeilen; der Rücksendehinweis der Widerrufsmaske nur noch, wenn Ware zurückkommt (Dienstleistung)
- **Befund „Produkt passt nicht zu seiner Art"** (Hinweis): Auslieferungsart, Datei oder Schlüssel an einer Dienstleistung oder Ware, Abo-Verkauf an Ware. Die Maske zeigt solche belegten Felder weiter, mit dem Hinweis „Nicht verwendet", damit sie sich leeren lassen (Dienstleistung)
- **Auskunft und Anonymisierung kennen Abos und digitale Güter:** Die Auskunft enthält die Abos mit Bedingungen, Laufzeiten und Kündigungen sowie je Bestellung die Berechtigungen mit Download-Zeitpunkten und den zugeteilten Schlüsseln. Mit der Bestellung löst die Berechtigung das Konto und das Download-Protokoll wird gelöscht; ein Abo wird anonymisiert, wenn es beendet ist und alle seine Bestellungen anonymisiert sind (Konto, Name, E-Mail und Begründungen der Kündigungen). Ein Löschantrag nennt laufende Abos, statt abzubrechen (Abo-DSGVO)
- **Abo-Produkte in Listen und Kacheln:** Ein Produkt, das nur im Abo verkauft wird, steht jetzt in Produktlisten, Filtern und Sortierung — mit der Zahl, die oben auf seiner Produktseite steht: dem ersten Modell mit seinem Rhythmus („1,20 € / Monat"), ohne Kaufknopf auf der Kachel. Ein Produkt mit Einmalkauf und Abo zeigt den Einmalkauf-Preis und darunter „auch im Abo". Gezeigt werden nur Modelle, die allen offenstehen; wer nur Modelle für Kundengruppen anbietet, bekommt den Befund „Produkt steht in keiner Liste" (Hinweis). Eine geänderte Aboregel oder Produktart rechnet die Listenpreise neu (Abo-2b)

- **Folgezahlungen über ein Zahlungsmodul:** Ein Modul, das ohne den Kunden abbuchen kann (`RecurringPaymentHandlerInterface`, optional), bekommt beim ersten Kauf die Abo-Zeilen und gibt mit der Zahlung ein Mandat zurück; der Kern legt es mit der Zahlungsart ans Abo. Folgebestellungen werden direkt nach dem Anlegen abgebucht — bezahlt: Rechnung nach dem Auslöser des Moduls und „Rechnung zum Abo" mit „Der Betrag wurde am … über … abgebucht"; fehlgeschlagen: sofort „Auf Rechnung" ohne Gebühr; ohne Antwort nach 7 Tagen ebenso. Zahlungsart nicht mehr verfügbar: „Auf Rechnung" und Befund (Warnung). Die Auskunft nennt nur die Zahlungsart, das Backend „Mandat vorhanden"; das Mandat endet mit dem Abo. Der Test-Anbieter kann es mit der Option „Folgezahlung" (bezahlt, ausstehend, fehlgeschlagen) vorführen (Abo-4b)

- **Abo pausieren:** Die Aboregel legt fest, wie viele Monate je Vertragsjahr pausiert werden darf (Vorgabe 0). Der Kunde pausiert unter „Meine Abos" in ganzen Perioden ab dem Ende der laufenden und bekommt eine Bestätigung per Mail; bis zum Beginn kann er die Pause zurücknehmen. In der Pause wird nichts berechnet und der Zugang ruht; Perioden, Mindestlaufzeit, Kündigungstermine und Erinnerung verschieben sich um die Pause. Der Betreiber kann im Backend bis zu einem Jahr pausieren, auch über das Kontingent hinaus; die Liste zeigt „Pause bis", jedes Abo seine Pausen, die Auskunft ebenso (Abo pausieren)
- **Bestand:** Am Produkt „Bestand führen" (Vorgabe aus, dann unbegrenzt wie bisher). Jeder Artikel — Produkt ohne Varianten oder jede Variante — hat seinen Bestand; geändert wird er in der Produktmaske, gebucht wird die Änderung gegenüber dem Wert beim Öffnen, damit ein Verkauf dazwischen nicht verloren geht. Jede Änderung steht mit Grund, Bestand danach und Benutzer im Bewegungsprotokoll (G-1)
- **Abbuchung beim Kaufklick:** Der Kaufklick bucht den Bestand ab; reicht er nicht, wird nichts bestellt und die Kasse sagt es. Der Warenkorb hält nichts zurück, zeigt aber „nur noch n verfügbar", und die Kasse geht erst weiter, wenn die Menge passt. Ausverkauftes kommt nicht in den Warenkorb. Optional „auch ohne Bestand verkaufen" mit dem Hinweis „auf Bestellung, längere Lieferzeit" (G-2)
- **Verfügbarkeit im Shop:** Produktseite, Kachel und Variantenwahl zeigen „lieferbar", „nur noch wenige" oder „derzeit nicht verfügbar" — nur bei geführtem Bestand, nie die Zahl. Ausverkauft behält die Seite ihre Adresse und ihren Sitemap-Eintrag, nur der Kaufknopf entfällt. Das Produkt-Markup (JSON-LD) sagt `InStock`, `LimitedAvailability`, `OutOfStock` oder `BackOrder`. Ändert sich der Zustand durch einen Kauf oder Storno, wird der Seiten-Cache des Produkts entwertet (G-3)
- **Ware zurück ins Lager:** Ein Storno bucht den Bestand zurück; eine Rücksendung beim Widerruf mit dem Häkchen „ins Lager" (Vorgabe an) — nie mehr, als die Bestellung genommen hat, und eine korrigierte Menge bucht nur die Differenz (G-4)
- **Schlüsselvorrat als Bestand:** Bei Artikeln mit Auslieferung „Schlüssel" sind die freien Codes abzüglich offener Bestellungen der Bestand; ist er leer, ist der Artikel „derzeit nicht verfügbar" statt bestellbar mit wartender Freigabe. Eine Schwelle „Nur noch wenige ab" für Lager und Schlüssel, ein Befund „Bestand knapp oder leer" (G-5)
- **„Benachrichtigen, wenn wieder da":** Angemeldete Kunden können sich bei einem ausverkauften Artikel eintragen und bekommen genau eine Mail, sobald er wieder lieferbar ist. Der Link darin bestätigt — angemeldet, per Knopf — die E-Mail-Adresse des Kontos. Am Artikel kann „wieder lieferbar ab" stehen. Wünsche stehen in der Datenauskunft und werden mit der Löschung entfernt (G-6)
- **Seite „Lagerstand"** neben den Bestellungen: alle Artikel mit begrenztem Bestand mit Bestand, bestellt, Zustand, Benachrichtigungen und Lieferant. **„Einkauf"** stellt eine Liste aus dem Meldebestand zusammen — vorbelegt bis zum Sollbestand, abzüglich des schon Bestellten, in ganzen Verpackungseinheiten — und gibt sie in die Zwischenablage, als Druckansicht oder als CSV aus; die Liste wird dabei gespeichert. **„Einkaufslisten"** geben sie erneut aus und bestätigen den Eingang ganz oder teilweise, mit „Rest nicht lieferbar". Am Produkt Sollbestand, Verpackungseinheit (Einkauf), Lieferant mit Vorschlägen aus den schon verwendeten Namen und die Bestellnummer beim Lieferanten (G-7)

#### Block Wertgutscheine

- **Bestellung über 0 € gilt mit dem Kaufklick als bezahlt** — auch eine, die ein 100-%-Code oder Gutscheine ganz decken: Zahlungseingang, Rechnung „bei Zahlung", digitale Freigabe. Bis dahin blieb digitale Ware einer solchen Bestellung für immer gesperrt (WG-1)
- **Bremse gegen Code-Raten:** Zehn falsche Rabatt- oder Gutscheincodes in einer Viertelstunde, je IP und je Warenkorb, dann wird kein Code mehr angesehen (WG-1)
- **Rechnung nennt die Zahlungen:** „Bereits bezahlt", „Erstattet", „Offener Betrag"; Giro-Code und Zahlungsziel nur über den offenen Betrag (Rechnung Fassung 9, WG-1)
- **Wertgutscheine** mit Saldo und Bewegungen, Modul „Wertgutscheine" im Backend: von Hand ausstellen (Kulanz), Saldo nur mit Grund korrigieren, sperren, Ablaufdatum. Codes aus 16 Zeichen ohne verwechselbare, die Eingabe wird in Großbuchstaben umgewandelt (WG-2)
- **Gutscheine verkaufen:** Produktart „Wertgutschein" mit Wert je Artikel und Gültigkeit in Monaten; die Steuerklasse wird als „nicht steuerbar (Mehrzweck-Gutschein)" markiert, die Rechnung führt die Zeile so. Gutscheine zählen nicht zum Mindestbestellwert, nicht zur Basis von Rabatten, Preisregeln, Zahlungsart-Nachlass und Versandsteuer (WG-3)
- **Ausgabe nach Zahlungseingang**, auch „Auf Rechnung", je Stück ein Code: Mail „Ihr Gutschein" mit Code und PDF, Bestellseite mit Restguthaben (WG-4)
- **Gutscheine einlösen:** Feld „Gutschein einlösen" im Warenkorb, mehrere Gutscheine je Einkauf, mit Guthaben und Grund, wenn einer nicht zahlt. Die Kasse rechnet sie in der Reihenfolge der Eingabe auf den Gesamtbetrag samt Versand und Gebühr an und zeigt „Noch zu zahlen"; decken sie alles, entfällt die Zahlungsart. Gebühr, Nachlass und Grenzen der Zahlungsart gelten weiter für die ganze Bestellung. Der Kaufklick bucht jeden Gutschein unter Sperre; zahlt einer nicht mehr, was die Seite zeigte, wird nichts bestellt. Auf der Rechnung steht nur die letzte Vierergruppe. Zahlungsmodule bekommen den offenen Betrag (`OrderView::$outstanding`) (WG-5)
- **Zurück auf den Gutschein:** Ein Storno bucht, was Gutscheine bezahlt haben, auf sie zurück und sperrt die mit der Bestellung gekauften Gutscheine. Eine Widerrufserstattung geht zuerst auf die Gutscheine (dasselbe Zahlungsmittel), der Rest an die Zahlungsart; die Aufteilung lässt sich in der Erstattungsmaske ändern, die Mail nennt sie. Ein abgelaufener Gutschein wird durch die Rückbuchung wieder unbefristet gültig (WG-6)
- **Widerruf eines Gutscheinkaufs:** Je widerrufenem Stück wird ein nicht eingelöster Gutschein gesperrt und voll erstattet; ist einer schon eingelöst, nennt die Maske die Bestellung, die zuerst zurück muss. Ein gesperrter Gutschein bekommt keine Rückbuchung, sein Anteil geht an die Zahlungsart. Die Datenauskunft nennt die gekauften Gutscheine (WG-6, WG-7)
- **Kein Skonto mit Gutschein:** Zahlt ein Gutschein mit, entfällt der Nachlass der Zahlungsart (WG-7)
- **Nicht steuerbar ohne „inkl. MwSt.":** Produktseite, Kacheln, Warenkorb und Kasse lassen den Steuersatz weg, wo alles Gezeigte nicht steuerbar ist; Bestellseite und Bestellbestätigung sagen „nicht steuerbar" statt 0,00 (WG-7)
- **Einheitlich „USt.":** Der deutsche Shop schreibt auch brutto „inkl. USt." statt „inkl. MwSt." — so heißt die Steuer in AT und DE im Gesetz. Wer anders schreiben will, überschreibt den Text in der Installation; die Anleitung steht in `docs/rollout.md` (WG-7)
- **Zahlungen auf der Bestellseite:** bezahlt, erstattet und was noch offen ist — wer einen Teil mit Gutschein zahlt, sieht den Rest (WG-7)

#### Block R — Rechnung und Steuermeldung

- 🔴 **„Steuer im Bestimmungsland" als Schalter am Shop, Standard aus.** Ware und digitale Leistungen an Privatkunden in einem anderen EU-Land werden ohne ihn mit der Steuer des Shoplandes berechnet, wie unter der Lieferschwelle von 10.000 € (Art. 59c MwStSystRL); Versand und Gebühren folgen der Ware. Bis dahin rechnete Consho immer mit dem Satz des Kundenlandes — als wäre die Schwelle überschritten. Wer über der Schwelle liegt oder verzichtet hat, schaltet ihn ein. Der Schalter gilt für alle Shops mit derselben UID; Drittländer, Dienstleistungen und Reverse Charge bleiben, wie sie sind. Folgebestellungen von Abos lesen ihn bei jeder Abrechnung neu (R-1)
- **Bestimmungsland je Bestellzeile** (`destinationCountry`): wohin die Leistung ging, auch wenn sie im Shopland versteuert wird — für die Lieferschwelle und die Aufzeichnungen zum One-Stop-Shop (R-1)
- **Seite „Steuermeldung"** (Gruppe Consho): je Unternehmen (Shops mit derselben UID) die Fernverkäufe an Privatkunden in anderen EU-Ländern im laufenden und im vorigen Jahr, netto je Währung, mit dem Anteil an der Lieferschwelle von 10.000 € (nur Euro zählt). Je Quartal zwei CSV-Dateien: die **Meldung** (Teil A: Umsätze je Land und Satz; Teil B: Berichtigungen früherer Quartale je Land und Ursprungsquartal) und die **Belegliste** mit Bestell-, Zahlungs- und Lieferdatum je Zeile. Ein Umsatz zählt zum früheren Datum von vollständiger Zahlung und Lieferung; Storno und Gutschriften berichtigen. Kein Upload-Format einer Behörde (R-2)
- **Befund „Lieferschwelle"** als Hinweis ab 80 % und ab 100 %, im laufenden oder vorigen Jahr, solange „Steuer im Bestimmungsland" aus ist (R-2)
- **E-Rechnung (ZUGFeRD, Profil EN 16931)** als Schalter je Shop, Standard aus: Rechnungen, Stornos und Korrekturen an Geschäftskunden tragen die maschinenlesbaren Daten im PDF/A-3, an Verbraucher nie. Einschalten geht nur mit Firmenname, Land, eigener UID und der neuen **Kontakt-E-Mail für Rechnungen**; fehlt später etwas, warnt ein Befund und die Rechnung geht ohne XML hinaus. Storno und Korrektur sind Gutschriften (381) mit Verweis auf die Rechnung; Reverse Charge ist K für Ware und AE sonst, Ausfuhr G, „nicht steuerbar" O (neben steuerbaren Zeilen kein XML, EN 16931 lässt das nicht zu). Mit veraPDF geprüft: das PDF bleibt PDF/A-3b. Neue Abhängigkeit `horstoeko/zugferd` (R-3)
- **Rechnung Fassung 10:** `eInvoice`, Zahlungsmittel nach Art der Zahlungsart (`payment.meansCode`), Kontakt-E-Mail des Absenders, Art je Zeile (R-3)
- **Andockstelle für Buchhaltungsmodule** (`IssuedDocumentHandlerInterface`): jede Rechnung, Gutschrift und jeder Storno einmal nach dem Commit, mit Schnappschuss und PDF — etwa zur Übergabe an sevDesk oder Lexware Office. Consho stellt weiter selbst aus; ein scheiterndes Modul hält nichts auf (R-4)

#### Block Dashboard

- **Menüpunkt „Dashboard"** als erster der Gruppe Consho; Contaos Startseite bleibt (DB-1)
- **Kopf „Consho Dashboard", darunter je Shop ein Block**, höchstens zwei nebeneinander: Kennzahlen als Karten, Lieferschwelle, „Offene Punkte" (D1–D4)
- **„Offene Punkte" je Shop** als Karten: Zahlungen (davon überfällig), Lieferungen (bezahlt oder auf Rechnung), Widerrufe und Erstattungen mit „bis Datum", Reklamationen nur wenn vorhanden. Darunter in eigenen Boxen: Steuermeldung, „Nachbestellen" mit den Artikeln unter Meldebestand samt Restmenge (höchstens zehn, der Rest über die gefilterte Lagerliste) und die Hinweise. Gezählt mit derselben Regel wie die Signale der Bestellliste; die vier Karten stehen immer, eine 0 grau und ohne Link. Jede Zahl öffnet die Liste **gefiltert** auf genau diese Datensätze, mit „Alle anzeigen" (DB-2)
- **Hinweise im Dashboard** mit „Zur Kenntnis genommen"; Contaos Startseite zeigt nur noch die Warnungen und eine Zeile „N Hinweise im Shop-Dashboard" — wer das Dashboard nicht öffnen darf, sieht die Hinweise weiter dort. „Einrichtung unvollständig" je Shop, solange ein Befund den Verkauf sperrt (DB-3)
- **Kennzahlen:** Bestellungen und Bruttobestellwert ohne Stornos, heute, 7 Tage und laufender Monat, je Shop und Währung; Index auf `tl_consho_order.createdAt` (DB-4)
- **Steuermeldung im Dashboard:** die Lieferschwelle an jedem Shop, dieses und voriges Jahr, orange ab 90 %, rot und fett ab 100 %; Shops mit derselben UID nennen einander. Dazu der Weg zur Seite mit dem Quartalsexport. Der eigene Menüpunkt entfällt (DB-4)
- Jede Kachel erscheint nur für Benutzer, die das Zielmodul öffnen dürfen (DB-1)
- **Hinweise und Warnungen nach Modulrechten:** jeder Befund nennt die Module, in denen er behoben wird, und erscheint — im Dashboard wie auf der Startseite — nur Benutzern, die eines davon öffnen dürfen; Administratoren sehen alles. „Einrichtung unvollständig" bleibt für alle und sagt, wer die Gründe sieht. Ein verborgener Hinweis lässt sich nicht quittieren (H1–H5)
- **Hinweis „Vorkasse seit mehr als 14 Tagen unbezahlt"** je Shop mit Anzahl und Bestellnummern: Solche Bestellungen halten ihren Bestand, Consho storniert nicht von selbst (E15)

#### Block I — Einrichtung und Betrieb

- **Seite „Einrichtung"** im Dashboard: je Shop „Bereit" oder „Noch nicht bereit" und acht Schritte bis zum ersten Verkauf (Shop und Startpunkt, Grunddaten, Mailversand, Versandart, Zahlungsart, Nummernkreise, Shopseiten, Rechtstexte), jeder mit seinen Befunden und den Masken, in denen er behoben wird. Die Schritte kommen aus denselben Prüfungen wie die Hinweise; ein Test hält jeden sperrenden Befund an einem Schritt fest. „Bereit" verlangt zusätzlich einen veröffentlichten Startpunkt, der den Shop nennt — ohne ihn meldet die Kaufsperre nichts. Erreichbar über „Einrichtung fortsetzen" im Dashboard, „Einrichtung beginnen" ohne jede Shop-Konfiguration und als Operation an der Shop-Konfiguration (I-1, I-2)
- **Nummernkreise auf Knopfdruck**: genau die Typen, die die Befunde verlangen, mit Präfixen `B-`, `RE-`, `ST-`, `RK-`; ein schon belegtes Präfix bekommt die Shop-ID davor. Nur für Administratoren (I-3)
- **Shopseiten auf Knopfdruck**: Warenkorb, Kasse, Bestellung, Versandkosten und — wo die Befunde sie verlangen — Widerrufsformular und Kündigung, je mit Artikel und Element, am Startpunkt verknüpft; versteckt, `noindex`, nicht in der Sitemap, Titel in der Sprache des Startpunkts. Legt nur an, was fehlt, mit einer Version des Startpunkts. Keine Rechtsseiten (I-4)
- **Seiten-Cache in der Einrichtung**: die Einstellung je Startpunkt, ein Knopf „Zwischenspeichern einschalten (1 Stunde)" und „Jetzt messen" — zwei Abrufe wie ein Gast, ausgewertet nach `Age`, `Cache-Control` und Spuren eines Proxys (Cloudflare, Varnish, `X-Cache`). Sperrt nie, zählt nicht zu „Bereit" (I-5)
- **Befehl `consho:check`**: alle Befunde je Shop, sperrende zuerst, Exit-Code 1, sobald ein Shop nicht verkauft — für Deploy-Skripte und Überwachung; `--shop`, `--language` (I-6)

#### Nachlese — Kundenkonten

- **„Konten sofort freischalten"** am Contao-Registrierungsmodul: neue Konten sind sofort aktiv und kommen zusätzlich zu den Gruppen des Moduls in die Kundengruppe des Shops, dessen Startpunkt die Seite trägt. Schließt die Aktivierungsmail aus; kein automatisches Anmelden (KK-1)
- **Rückkehr-Parameter von Zahlungsmodulen**: Ein Modul nennt über `ReturnParametersInterface` die Parameter, die sein Anbieter an die Rückkehradresse hängt (etwa `session_id`); der Befund zu `QUERY_PARAMS_ALLOW_LIST` prüft sie mit (K3)
- **Hinweis an der Bestellung bei unbestätigter Adresse**: Gingen digitale Güter an eine Adresse, die weder über den Link der Bestellseite noch am Konto bestätigt ist, nennt die Bestellmaske sie — die Mail ist dort der Lieferweg (E4)
- **Unbezahlte digitale Einmalkäufe ruhen**: Ist eine Rechnung „Auf Rechnung" über Ziel und Nachfrist (neues Feld an der Zahlungsart, leer 14 Tage) offen, ruhen die Berechtigungen der Bestellung; mit der Zahlung oder einem Storno leben sie wieder auf. Dazu der Schalter „Nicht für digitale Güter": „Auf Rechnung" wird für einen Korb mit Downloads, Schlüsseln oder Wertgutscheinen nicht angeboten. Der Kunde bekommt eine Mail, wenn seine Inhalte ruhen (mit der offenen Rechnung) und wenn sie wieder verfügbar sind (E5)
- **Auslieferungsmodule erfahren Sperren**: optional `RevocableDeliveryHandlerInterface::revoke()` — gerufen, wenn eine Berechtigung durch Widerruf, durch das Ende eines Abos per Widerruf oder per Häkchen im Backend gesperrt wird (E6)
- **Befunde zu Kundenkonten** (Warnungen, auch auf der Seite „Einrichtung" unter „Shopseiten"): „Registrierungsweg fehlt" — ein Shop mit Abos ohne Registrierungsmodul, das Kundengruppe und Freischaltung vergibt; „Kundenseite sperrt Kunden aus" — „Meine Bestellungen"/„Meine Abos" geschützt ohne Kunden- oder Nettogruppe, auch über eine Elternseite; „Anmeldeseite fehlt" — geschützte Kundenseite ohne 401-Seite am Startpunkt (KK-2)

#### Verfügbarkeit in Filter und Sortierung

- **„Nur verfügbare" im Filter-Element**, am Element zuschaltbar: blendet aus, was derzeit nicht verfügbar ist — „auf Bestellung" bleibt. Mit gewählter Variante (etwa „rot") muss genau diese verfügbar sein; die Trefferzahlen rechnen mit. Steht als `only_available:1` im Filterparameter, darf auf einer Landingpage stehen und führt nie zu einer 404 (VF-3)
- **„Nicht Verfügbares ans Ende"** am Listen-Element: ausverkaufte Produkte hinter alle anderen, vor jeder gewählten Sortierung (VF-2)
- **Projektion `tl_consho_sold_out`** der derzeit nicht verfügbaren Artikel, nachgeführt bei Buchung, Wareneingang, Kauf, Storno und beim Speichern eines Produkts, stündlich neu aufgebaut; Befehl `consho:sold-out:verify` (`--rebuild`). `contao:migrate` baut sie beim ersten Mal (VF-1)

#### GARAN-Label

- **Haltbarkeitsgarantie des Herstellers am Produkt** (§ 4 Abs. 1 Z 12a FAGG, ab 27.09.2026): Dauer in Jahren (nur mehr als zwei) und das ausgefüllte GARAN-Label als PNG/JPG, am Hauptprodukt einer Ware; Varianten erben, für Dateien, Dienstleistungen und Gutscheine ausgeblendet und abgelehnt (GA-1)
- Das Label steht auf der **Produktseite** neben dem Preis und im Checkout **an jeder betroffenen Position unmittelbar vor dem Kaufknopf** (§ 8 Abs. 1 FAGG), mit einem Alternativtext, der Garantie, Dauer und das Gewährleistungsrecht nennt (GA-2)
- Dauer und Label werden **an der Bestellposition eingefroren**; die **Bestellbestätigung** nennt die Garantie und trägt das Label eingebettet (nicht verlinkt), die **Bestellseite** zeigt es ebenso (GA-3)
- Befunde „Haltbarkeitsgarantie ohne GARAN-Label", „GARAN-Label ohne gültige Dauer" und „GARAN-Label nicht öffentlich" (Warnungen), „GARAN-Label zu groß" (über 100 KB) und „Garantie an einer Variante" (Hinweise); „Produkt passt nicht zu seiner Art" nennt auch eine Garantie an einer Nicht-Ware (GA-1)
- Ein GARAN-Label aus einem **nicht öffentlichen Ordner** wird beim Speichern abgelehnt und im Shop nicht gezeigt — Contao liefert solche Dateien im Frontend nicht aus, die Seite zeigte ein kaputtes Bild (GA-1)
- **Kopf und Fuß in allen Mails an Kunden:** über dem weißen Bereich das Logo der Shop-Konfiguration (eingebettet, bis 200 px), darunter Firma, Rechtsform, Anschrift und die Fußzeile — dieselben Felder wie auf der Rechnung, jetzt „Logo (Rechnung und Mails)" und „Fußzeile (Rechnung und Mails)". Kopien an den Betreiber bleiben ohne (GARAN Teil 2, L1–L4)
- Hinweise „Mail-Fußzeile leer" (weder Firma noch Fußzeile) und „Logo zu groß für Mails" (über 100 KB) (GARAN Teil 2, L4, L5)
- Die Garantiedauer nimmt auch **halbe Jahre** (2,5 oder 4,5), andere Kommastellen werden abgelehnt — so sehen es die Leitlinien der Kommission vor; das Feld steht nicht mehr im Filter der Produktliste, der die Werte als „5.0" zeigte (GA9)
- Unter dem Label steht überall ein **Link „Mehr zur Haltbarkeitsgarantie (Ihr Europa)"** auf die Seite, zu der der QR-Code führt — Produktseite, Checkout, Bestellseite und Bestätigung (GA10)
- Das eingebettete Label trägt in der Mail eine **Dateiendung** (`.png`/`.jpg`) — weitergeleitet erschien es als namenloser Anhang (Sichtprüfung GARAN)
- **Geschachteltes GARAN-Label** auf den Kacheln der Produktliste: optionales Bild am Hauptprodukt, der Klick öffnet das volle Label; Hinweis, wenn es nicht erscheinen kann (GA8)
- Insert-Tag **`{{consho_logo}}`**: das Logo aus Rechnung und Mails im Theme, als `<figure>` mit Bildgröße und eigenem Template wie `{{figure}}`, oder nur der Pfad (`::url`) (GARAN Teil 2, L6)

#### Offene Punkte nachgezogen

- Warnung, wenn ein **Startpunkt auf eine Produktseite weiterleitet** — Contao leitet auf die erste Seite weiter, und eine Produktseite hat ohne Produkt keine Adresse: die Domain antwortet mit 500 (Nebenfund GARAN)
- Die Sortierung heißt in der Filteradresse **`sort_by`** statt `sort` — eine Merkmalgruppe mit dem Alias „sort" ist damit filterbar (Verfügbarkeit, offener Punkt)
- Ein Kauf setzt die **Ausverkauft-Marken** gesammelt und aufsteigend, wie der stündliche Lauf — dieselbe Sperrreihenfolge macht Verklemmungen mit dem Lauf seltener; ausgeschlossen sind sie damit nicht (Lücken- und Schlüsselsperren unter REPEATABLE READ) (Verfügbarkeit)
- Die Warnung zum Startpunkt nimmt eine `index`-Seite nur als Ausweg, wenn Contao sie auch ausliefert — abgelaufen, noch nicht freigegeben oder ohne Adresse leitet der Startpunkt wieder weiter; Zeitgrenzen auf die Minute wie Contao
- Die **404-Nachzählung der Produktliste** ist eine eigene, gegen die echte Abfrage getestete Methode (Verfügbarkeit, offener Punkt)

#### Dashboard

- **Warnungen und Hinweise als zwei Kästen** oben im Dashboard: sie zählen nur, grau bei 0, rot bzw. blau ab 1; ein Klick öffnet die Liste samt „Zur Kenntnis genommen" in einem Dialog. Die lange Box unten entfällt, die Contao-Startseite bleibt wie sie ist (Dashboard, DB1–DB4)

#### Katalog-Lesedienst und JSON-LD (Kern-Anteil von Consho Connect)

- **Katalog-Lesedienst** `CatalogReader` ohne Seite und Request: Kontext vom Startpunkt (Shop, Sprache, Währung, Lieferland, Kundengruppen), die sichtbaren Hauptprodukte nach id und je Produkt ein Eintrag pro kaufbarem Artikel mit Texten als Klartext, Variantenoptionen, absoluten Adressen, öffentlichen Bildern, gültiger GTIN, Hersteller, Bestand und einmaligem Preis; ein Startpunkt ohne Shop, Währung oder Domain und ein nicht beliefertes Land werden mit Grund abgelehnt (Connect-1, CN-1 bis CN-3)
- Der Preis eines anderen Lieferlands ist der, den der **Checkout** verlangt — bei OSS zum Satz dieses Landes, samt Streichpreis (Connect-1, K1)
- **`OneTimeOffer`**: die Regeln des einmaligen Preises (nicht einmalig verkauft → kein Preis, Streichpreis nur neben einer Aktion) an einer Stelle für Produktseite und Lesedienst; ein Test hält beide aneinander (Connect-1, K2)
- **`ArticleShippingRates`**: der günstigste Versand eines Stücks in ein Land, gefragt wie der Checkout (Connect-1, K3)
- **JSON-LD der Produktseite** nennt am Angebot eines bestimmten Artikels den **Grundpreis** (`UnitPriceSpecification` mit Inhalt und Bezugsmenge), den **Streichpreis** (`StrikethroughPrice`), die **Versandkosten je Lieferland** samt Lieferzeit — ohne Lieferzeit am Shop keine, Google verlangt sie — und die **Rückgabefrist** aus der Widerrufsfrist (0: keine Angabe), Versand und Rückgabe nur für physische Waren (Connect-1, S6, K3, K4)
- Versandarten und Versandpreise entwerten den Seiten-Cache der Produktseiten (Connect-1)
- Der Lesedienst braucht **keine Domain am Startpunkt**: ohne sie gilt die der Anwendung (`framework.router.default_uri` auf der Konsole, der Host im Request) — eine Domain an nur einem Startpunkt verdrängt die anderen (Connect-1)
- Ein **unveröffentlichter**, noch nicht freigegebener oder abgelaufener Startpunkt ist kein lesbarer Katalog; ohne Land gilt das erste belieferte, wenn der Shop sein eigenes nicht beliefert (Connect-1)
- Die Lieferzeit im JSON-LD nennt ausdrücklich **Werktage** Mo–Fr (`businessDays`) (Connect-1)
- Der Lesedienst nennt die **Mindestmenge** eines Artikels und, wo sie über eins liegt, was so viele Stück zusammen kosten — gerechnet wie der Warenkorb, mit Staffelpreis; `ArticleShippingRates` fragt dafür nach dieser Stückzahl (Connect-1)
- Die Produktseite fragt die Abo-Angebote eines Artikels nur noch einmal (Connect-1)
- **Versionen von Bestellungen, Positionen, Zahlungen, Lieferungen, Reklamationen, Berechtigungen und Gutscheinen** lassen sich vergleichen, aber nicht mehr wiederherstellen — weder in der Maske noch über einen anderen Weg (etwa `contao-ai-cli version restore`): Wiederherstellen schrieb die ganze alte Zeile zurück, samt Zahlungseingang, Status und Sperre, an allen Prüfungen vorbei (Connect-2, CW-1)
- **Kunde und Adressen einer Bestellung** sind korrigierbar, bis ein Beleg sie trägt: die Lieferadresse bis zur ersten erfassten Lieferung oder zum Lieferschein, Kunde und Rechnungsadresse bis zur Rechnung; danach schreibgeschützt — auch über „Mehrere bearbeiten", „Überschreiben" und Befehle: das Speichern lehnt ein eingefrorenes Feld ab, ebenso jede Änderung einer gesperrten Zahlung oder Lieferung (Connect-2, E2)
- **Bestand buchen, Preise eingeben und Übersetzungen setzen ohne Backend-Maske**, mit denselben Regeln: `ManualStock` bucht eine ausdrückliche Änderung mit Benutzer, `PriceInput` rechnet brutto/netto um oder lehnt mit einem benannten Grund ab, `TranslationWriter` setzt einen Sprachblock samt Alias und Weiterleitungen und prüft Sprache und Felder. Die Masken nutzen dieselben Dienste und verhalten sich unverändert; neu ist nur die Meldung, wenn ein Preis keine Zahl ist (Connect-2, CW-2)
- **Shop-Zuordnung eines Produkts als Dienst** `ProductShops`: prüft für Befehle Produkt, Shops und dass eine Variante nur in Shops ihres Hauptprodukts steht; die Maske schreibt wie bisher (Connect-2, CW-3)
- **Eigenschaften und Variantenachsen eines Produkts als Dienst** `ProductProperties`: prüft für Befehle Produkt und Optionen und lehnt wie die Maske eine Variante ab, die dieselben Werte wie eine Schwester hätte; die Maske schreibt wie bisher (Connect-2, CW-4)
- **Die Währungspflicht der Warenkorbregel als Dienst** `CartRuleCurrency`, damit ein Befehl dieselbe Regel prüft wie die Maske; die Maske verhält sich unverändert (Connect-2, CW-4b)

#### Block Lizenz

- **Auslieferungsmodule zeigen auf der Bestellseite, was sie ausgeliefert haben** (`PresentableDeliveryHandlerInterface`, `DeliveredItem`): je Stück einen Text zum Kopieren (etwa einen Lizenzschlüssel), einen Download und einen Knopf für eine Kunden-Aktion (etwa „Installation freigeben"). Download und Knopf laufen über die Bestellseite selbst, mit ihrem Zugang und nur für ein Stück, das das Modul genau so anbietet; der Download ist privat und wird protokolliert, nach der Aktion zeigt die Seite den Hinweis des Moduls. Alles nur, solange die Berechtigung nutzbar ist, und nie in einer Mail (LZ-1)
- **Warnung auf der Startseite, wenn ein Auslieferungsmodul nicht ausliefern kann** (`DeliveryReadinessInterface`, Befunde `deliveryTypeNotReady` und `deliveryArticleNotReady`): Das Modul nennt die Gründe — für die ganze Auslieferung (etwa kein Schlüsselpaar, nur für Administratoren) oder für einzelne Artikel —, der Kern zeigt je Grund eine Warnung, solange ein veröffentlichter Artikel die Auslieferung benutzt. Der Checkout bleibt offen; die Bestellungen werden freigegeben, sobald es behoben ist (D7)

#### Zusatzfeld-Werte

- **Werte der Zusatzfelder am Produkt eingeben:** je Zusatzfeld des Produkttyps ein Feld im Abschnitt „Zusatzfelder" — Text, Zahl, Datum mit Kalender, Ja/Nein als Auswahl mit leerer Wahl; geprüft am Feld, gespeichert als JSON mit Version. Eine Variante erbt jeden Wert ihres Hauptprodukts und überschreibt ihn einzeln; der Hilfetext nennt den geerbten Wert. Das Feldrecht „Zusatzfelder" in der Benutzergruppe gilt für alle (Zusatzfeld-Werte, ZW-1, ZW-2)
- **Übersetzbar:** der Titel eines Zusatzfelds wie bei Herstellern, die Texte der Textfelder je Übersetzungssprache des Produkts im Abschnitt „Zusatzfelder (fr)"; leer gilt der Text der Standardsprache. Zahl, Datum und Ja/Nein lesen sich in jeder Sprache gleich (ZW-3)
- **Auf der Produktseite:** die befüllten Zusatzfelder als Liste „Angaben" in der Reihenfolge des Produkttyps, in der Sprache der Seite — Zahlen mit den angegebenen Nachkommastellen ohne Tausenderpunkt (auch über 15 Stellen ohne Rundung), Datum nach Sprache (ein unmögliches wie `2024-02-30` bleibt stehen), Ja/Nein als Wort; die Teilvorlage des Produkttyps bekommt sie zusätzlich nach Alias (`customFields.jahrgang`) (ZW-4)
- **Per Befehl und im Katalog (Connect):** `consho:product:create|update --custom-field alias=wert`, Texte übersetzen mit `consho:translation:set … --custom-field alias=text`; Katalog-JSON und Markdown nennen die Zusatzfelder je Artikel, die Feeds nicht. Im Kern dafür `CustomFieldValues::fieldsOfType()` — geprüft wird vor dem Schreiben (ZW-5)
- **Ein Textwert ist eine Zeile:** Zeilenumbruch und Steuerzeichen werden abgelehnt — in der Maske, per Befehl und in der Übersetzung gleich (ZW-5)
- **Behoben vor der Auslieferung:** Eine Übersetzung nur mit Zusatzfeld-Texten verlangt keinen Alias mehr — vorher ließ sich das Produkt ab dem zweiten Speichern nicht mehr speichern. Titel und Übersetzung eines Zusatzfelds entwerten den Seiten-Cache. Ein nicht passender alter Wert unter einem Zahlenfeld erscheint, wie er ist, statt als „0". Das geerbte Datum im Hilfetext steht im Datumsformat der Installation (ZW-1–ZW-5)

#### CLI-Abdeckung

- **Die Wartungsbefehle sind über contao-ai erreichbar** (`#[AiContract]`): `consho:catalog:diagnose`, `consho:catalog:verify`, `consho:price:verify`/`:rebuild`, `consho:visibility:verify`/`:rebuild`, `consho:sold-out:verify`, `consho:tax:diagnose`, `consho:document:verify` und `consho:url:prune` — mit den Tabellen, die sie lesen oder schreiben, `url:prune` als endgültig. Der Vertrag kostet den Kern keine Abhängigkeit. Weiter nur auf der Konsole: `consho:dev:*`, `consho:subscription:run`/`:bill` und `consho:check` (für Agenten gibt es `consho:connect:findings`) (CLI-Abdeckung, E1)
- **Schlüsselvorrat als Dienst** `KeyPool`: nimmt Codes zeilenweise auf, überspringt Leerzeilen und schon vorhandene, und antwortet nur mit Zahlen (neu, übersprungen, noch frei) — damit ein Befehl dieselbe Regel nutzt wie „Schlüssel einfügen" in der Maske, ohne die Codes zu wiederholen; die Maske verhält sich unverändert (CLI-Abdeckung, K2)

### Behoben

Noch nichts veröffentlicht: Hier stehen nur Korrekturen an Verhalten aus der Entwicklung vor dieser Version.

- **`consho:url:prune --older-than` liest nur noch Anzahl und Einheit** (Tage, Wochen, Monate, Jahre): `10y` las
  PHP als Zeitzone und ergab eine Grenze in der Zukunft — mit `--force` wären alle alten Produktadressen gelöscht
  worden. Alles andere wird abgelehnt, nichts gelöscht (CLI-Abdeckung)

- **Verwendete Produkttypen, Hersteller, Eigenschaften und Werte lassen sich nicht mehr löschen.** Ein gelöschter Produkttyp ließ seine Produkte still als physisch gelten — ein E-Book brauchte dann Versand; gelöschte Hersteller und Werte hinterließen Verweise auf nichts, an Variantenachsen, Regeln und Produktlisten. Wer noch verwendet, sagt `CatalogReferences`; die Maske fragt es über vier Voter, die Löschbefehle direkt. Facettenseiten halten einen Wert nicht fest (sie antworten dann 404, Block B 4.5) (Connect-2, CW-4b)
- **Verwendete Shops, Bestellstatus und Mail-Versände lassen sich nicht mehr löschen.** Ein Shop mit Bestellungen ließ sich löschen und nahm seine Nummernkreise mit — eine Rechnungsreihe, die niemand fortsetzen kann; ebenso hielten Abos, Gutscheine, Warenkorbregeln, Produktzuordnungen und Startseiten ihn nicht fest. Ein Status hängt an Bestellungen und an den automatischen Wechseln seines Shops, ein Mail-Versand an den Shops, die darüber senden. Dieselbe Prüfung wie bei den Stammdaten (`CatalogReferences`, drei weitere Voter); ein offener Warenkorb hält den Shop nicht fest (Connect-2, CW-5)
- **Eine Zahlungsart, über die ein laufendes Abo abbucht, lässt sich nicht mehr löschen.** Gezählt wurden nur Bestellungen; die nächste Folgeabbuchung hätte keine Zahlungsart mehr gehabt. Ein beendetes Abo hält sie nicht fest. Gefunden, als die Lösch-Regeln von Versand- und Zahlungsart, Abo-Regel und Steuerklasse in `CatalogReferences` zusammengeführt wurden — dort leitet die Liste sie aus den DCAs ab; Maske und Löschbefehle fragen seither dieselbe Stelle (Connect-2, CW-5)
- **Die E-Rechnung prüft ihre Pflichtangaben auch ohne Formular.** Die Prüfung las die Angaben aus dem abgeschickten Formular, sonst aus dem gespeicherten Stand — ein Befehl, der die E-Rechnung zusammen mit Firma oder Kontaktadresse einschaltet, wäre an Angaben gescheitert, die er gerade setzt. Jetzt zählt dazwischen der Datensatz mit den Werten, die gespeichert werden; in der Maske bleibt das Formular das letzte Wort (Connect-2, CW-5)
- **Ein Nummernkreis lässt sich nicht mehr unter eine schon vergebene Nummer zurückdrehen.** Der Zähler war frei editierbar, und ein Zurücksetzen hätte Rechnungsnummern doppelt vergeben. Weiter erlaubt: fortsetzen nach einem Umstieg und mit neuem Präfix bei 0 beginnen (Jahreswechsel). Geprüft wird gegen die höchste vergebene Nummer unter demselben Präfix im Shop, nicht nur gegen die nächste — Bestellnummern haben Lücken. Die vier Belegarten (Rechnung, Lieferschein, Gutschrift, Storno) sind dabei ein Nummernraum, und ein Belegpräfix gehört genau einem Beleg-Nummernkreis des Shops: Zwei Arten auf einem Präfix vergäben früher oder später dieselbe Nummer, und eine Gutschrift ist steuerlich eine Rechnung. Bestellnummern bleiben eine eigene Reihe. Groß-/Kleinschreibung trennt keine Nummern; entschieden wird in PHP, nicht über `LIKE`/`LOWER()` der Datenbank. Regel in `NumberRangeChange`, in der Maske über `onbeforesubmit` und damit ab contao-ai v1.5.0 auch für Befehle (Connect-2, CW-5)
- **Zwei Steuersätze mit gleicher Klasse, gleichem Land und gleichem „Gültig ab" werden abgelehnt.** Welcher galt, entschied bisher die Datenbank. Abgelehnt beim Speichern (`TaxRateDuplicateListener`, Maske und Befehle); eine Kopie, die ein Paar bilden würde, wird zum Entwurf. `findRate()` übergeht Entwürfe und lässt bei gleichem Beginn den zuletzt angelegten Satz gelten — für Paare, die über Undo oder eine wiederhergestellte Version entstehen. Ein späterer Beginn löst den früheren weiterhin ab; `consho:tax:diagnose` nennt Entwürfe der Klassen eines Shops, damit ein Satz ohne `tstamp` (Import) keine namenlose Lücke bleibt (Block A)
- **Ein gelöschtes Produkt nimmt seine Varianten und Zuordnungen mit.** Varianten blieben mit einem `pid` auf nichts zurück und erschienen in der Liste wie eigene Produkte; Shop-, Eigenschafts- und Achsenzuordnungen blieben verwaist, und ein wiederhergestelltes Produkt hatte keine Shops mehr. Jetzt geht alles in denselben Papierkorb-Eintrag und kommt mit „Wiederherstellen" ganz zurück; freie Codes der Varianten werden mitgelöscht. Auch die Listenpreis-Zeilen der Varianten verschwinden: das Löschen meldet die Varianten zur Neuberechnung, solange es sie noch gibt — vorher blieb ihre Zeile stehen und `consho:price:verify` meldete sie (Connect-2, CW-3)
- **Zwei Filter auf Variantenachsen prüfen dieselbe Variante.** „rot" + „M" fand auch ein Shirt, das es rot nur in S und in M nur in blau gibt; jede Gruppe suchte ihre eigene Variante. Ebenso die Trefferzahlen der Achsen (Verfügbarkeit, F2)

- Zwei gleichzeitige Widerrufe derselben Restmenge konnten beide durchgehen; die Restmenge wird jetzt unter der Sperre der Bestellung geprüft (Nachlese K2)

- **Eine erbrachte Dienstleistung gilt als geliefert.** „Leistung erbracht" setzte nur `performedAt`; die Bestellung blieb in der Liste „Lieferung: offen" und im Dashboard unter „Zu liefern" (A4)
- **Jede Widerrufs-Kachel nennt ihre eigene Frist.** Unter „zu entscheiden" stand die Frist der offenen Erstattung
- **Das Zahlungssignal der Bestellliste nennt den Zustand, nicht die Farbe.** Der Tooltip war nach der Farbe beschriftet, und „erstattet" ist grau wie „offen" — eine stornierte, erstattete Bestellung hieß „Zahlung: offen". Jetzt sechs Texte, einer je Zustand, darunter „erstattet" und „nichts fällig"
- **Bestellnummern sind je Shop eindeutig**, nicht mehr über alle Shops. Die Nummernkreise zählen je Shop mit freiem Präfix; zwei Shops mit gleichem oder leerem Präfix — typisch ein kopierter Shop — vergaben dieselbe Nummer, und der Kauf im zweiten scheiterte beim Speichern. Der Schlüssel ist jetzt `(shop, orderNumber)` wie bei den Belegen; `contao:migrate` tauscht ihn aus, Altbestände können daran nicht scheitern
- **Mail-Betreffe** werden nicht mehr wie HTML maskiert: Ein „&" oder Anführungszeichen im Betreff, etwa in einem Produkt- oder Shopnamen, kam als „&amp;amp;" an (G-6)
- **„zzgl. Versandkosten" nur, wo etwas versandt wird:** Produktseite, Kachel, Warenkorb und Mini-Warenkorb sagten es auch bei digitalen Produkten; jetzt dort nur „inkl. MwSt." bzw. „zzgl. USt." (Dienstleistung)
- **Auskunft ohne Eingabekodierung:** Die Datenauskunft gab Texte so aus, wie Contao sie speichert („E-Book &#40;Datei-Abo&#41;"), und nannte nie gesetzte Zeitpunkte als 0; jetzt lesbarer Text, leere Zeitpunkte fehlen (Abo-DSGVO)
- **Rechnung bei elektronischer Lieferung „Auf Rechnung":** Die Freigabe stellte die Rechnung aus, ohne sie zu verschicken — sie stand nur auf der Bestellseite. Die Freigabemail geht jetzt mit, wenn die Freigabe eine Rechnung ausstellt, und trägt sie im Anhang (Dienstleistung)

- **Zahlungsart nach gemeldeter Lieferung:** Wechselte eine schon gelieferte Bestellung auf eine Zahlungsart, die bei Lieferung ausstellt, wurde die Rechnung storniert und nie neu ausgestellt. Jetzt sofort (Abo-4)

- Der Hinweis auf fehlende Nummernkreise verlangte Rechnungs- und Storno-Kreis nur, wenn eine Zahlungsart schon bei der Bestellung ausstellt. Seit Block D stellen auch Zahlung und Versand Rechnungen aus; ohne Kreis wäre dort die Meldung gescheitert (E-2)
- 🔴 **Eine online bezahlte Bestellung bekam nie eine Rechnung.** Umgesetzt war seit C-6 nur der Auslöser „bei Bestellung"; „bei Zahlung" und „bei Versand" hatten keinen Aufrufer. Jetzt entsteht die Rechnung im Moment der Zahlung, auch bei doppelter Anbieter-Meldung genau einmal (D-1)
- 🔴 **Die Mails „Zahlung erhalten" und „Versendet" hätten „consho.mail.…" gezeigt:** Schlüssel, die es nirgends gab, und benannte Platzhalter, die Contaos `vsprintf` nicht kennt. Jetzt `CONSHO.mail.*` mit Listenparametern, geprüft mit den echten Vorlagen und Sprachdateien (C-8, D-1)
- **Der Lieferstand in der Bestellliste zählte Versand- und Zahlungszeilen mit** — jede Bestellung mit Versand wäre nach der ersten Lieferung auf „teilweise" stehen geblieben (C-10, D-1)
- **Das Statusfeld einer Bestellung bot die Status aller Shops an**, die Position einer Lieferung alle Positionen aller Bestellungen samt Versandzeilen; beide zeigen jetzt nur, was zu dieser Bestellung gehört (D-1)
- **Eine neue Zahlung schlug 01.01.1970 als Eingangsdatum vor**; jetzt „jetzt" (D-1)
- 🔴 **Ein Shop ohne AGB konnte nicht verkaufen** — weder öffnete sich der Checkout, noch hätte der Kaufklick die Bestellung geschrieben. AGB sind aber keine Pflicht. Jetzt sperren AGB nur mit „AGB-Häkchen verlangen", die Widerrufsbelehrung nur bei Sitz in EU/EWR mit Widerrufsfrist; Befunde und Kauf fragen dieselbe Regel (C-6, D-2)

- 🔴 **Passwort, Client-Secret und Benutzername der Mail-Konfiguration kamen verändert an.** Contao schreibt in Textfeldern `# < > ( ) \ = " '` als HTML-Entities, bevor gespeichert wird — ein Passwort mit einem `#` oder `=` scheiterte am Server mit „535 authentication failed". Aufgefallen beim ersten echten Versand; die drei Felder kommen jetzt roh aus der Anfrage. **Vorher gespeicherte Passwörter mit solchen Zeichen neu eingeben** (C-9)
- 🔴 **„Info" an jedem Unterdatensatz einer Bestellung war ein 500er** (`Unknown column 'signals'`): Contao zeigt `pid` über das erste Listenfeld der Elterntabelle, und das ist bei Bestellungen eine reine Anzeigespalte. Betraf Positionen, Zahlungen, Lieferungen, Belege, Rechtstexte, Token und Zahlungsversuche (C-9)
- Backend-Meldungen mit fremdem Text — Antwort des Mailservers, eingetippter Empfänger, Kundenadresse — werden escaped; Contao gibt Meldungen ungefiltert als HTML aus (C-9)
- 🔴 **Mit Microsoft Graph wäre keine einzige Mail rausgegangen.** Seit A-9 baute die Mail-Konfiguration `microsoft-graph+api://…?tenant=`; das Paket kennt nur `microsoftgraph+api` und liest `tenantId`. Aufgefallen ist es erst, weil C-9 der erste Versender ist — der Test prüfte genau das falsche Präfix. Jetzt baut ein Test jede Adresse mit Symfonys eigenen Fabriken (C-9)

- **Der Steuersatz-Befund auf der Startseite nennt jetzt die Shop-Konfiguration.** Er war der einzige der drei, der es nicht tat — `mailTransportMissing` und `homeCountryMissing` tragen den Shop seit jeher. Liefern zwei Shops in dasselbe Land und fehlt dort derselbe Satz, standen zwei wortgleiche Zeilen da, direkt neben Versandart-Befunden, die sich nur deshalb unterscheiden lassen, weil sie den Shop nennen. `ConfigurationCheck::fromIncompleteTaxRates()` nimmt Titel und ID jetzt **ohne Vorgabewert** entgegen — ein `= 0` wäre der Weg zurück (A/C-12)
- 🔴 **Der Rechnungszähler und die Bestellzeilen waren löschbar.** `tl_consho_number_range` und `tl_consho_order_item` lassen den Löschen-Knopf weg — das **versteckt** die Tat, es verbietet sie nicht: `DC_Table::delete()` und `deleteAll()` fragen allein `notDeletable`, und „Mehrere bearbeiten" baut seine Aktionen aus der Konfiguration statt aus der Operationsliste. Nachgemessen: Die Mehrfachbearbeitung der Nummernkreise bot Löschen an. Ein gelöschter Rechnungskreis hätte die Zählung wieder bei 1 beginnen lassen, neben bereits ausgestellten Rechnungen — die lückenlose Folge ist der Grund, warum es diese Tabelle gibt. Und die Bestellung war seit C-7 `notDeletable`, ihre Zeilen nicht: Die Rechnung wäre geblieben, mit fehlenden Posten darin. Beide jetzt `notDeletable`; die Kaskade vom Shop bleibt, weil `deleteChildren()` `doNotDeleteRecords` fragt und nicht dieses Kennzeichen (A/C-12)
- 🔴 **Der Löschen-Knopf fragte nicht.** Siebzehn Masken schrieben die Löschen-Operation von Hand aus, mit einem Bestätigungsdialog aus der Contao-3/4-Zeit: `document.getElementById('tl_confirm')`. In Contao 5 gibt es `tl_confirm` nur noch als CSS-Klasse, nie als ID — der Ausdruck wirft, bevor `confirm()` gerufen wird, und ein geworfener Inline-Handler bricht den Klick nicht ab. **Der erste Klick löschte**, ohne zu fragen. Nachgeprüft: Die Operation stand als einfacher Link da, und ein GET auf die URL allein hat den Datensatz entfernt. Jetzt Contaos eigene Operation, die den Text als Zeichenkette mitbringt, ein echtes `DELETE` sendet und die Rechteprüfung schon beim Zeichnen der Liste stellt (A/C-12)
- **Der Kopieren-Knopf lief über GET und ohne Rechteprüfung.** Einundzwanzig Masken schrieben die Operation von Hand aus, und ein ausgeschriebenes Array bekommt von Contao nichts dazu — weder ein HTTP-Verb noch den `button_callback`, der den Voter schon beim Zeichnen der Zeile fragt. Elf Masken ohne `ptable` nennen jetzt Contaos eigene Operation: Dort ist der Standard derselbe Aufruf (`act=copy`), die Änderung ist also unsichtbar und bringt beides geschenkt. Die fünf Kindtabellen können das nicht, weil Contao für Tabellen mit `ptable` eine andere Fassung baut (`act=paste&mode=copy`, Zwischenablage statt sofortiger Kopie): Die volle Zwischenablage nimmt „Neu" aus der Liste, solange sie gefüllt ist, und drei der fünf haben gar keine `sorting`-Spalte, sodass der zweite Klick genau ein mögliches Ziel hätte. Sie bleiben ausgeschrieben und holen sich beides selbst — `method: POST` in der DCA und `CopyOperationPermissionListener` für die Rechteprüfung (A/C-12)
- **Die Listen haben die Form bekommen, die Contao 5.7 vorgibt.** `edit` (22 Masken) und `toggle` (3) sind jetzt Contaos eigene Operationen und bringen die UpdateAction-Prüfung beim Zeichnen der Zeile mit. Anders als bei `copy` und `delete` ist das sichtbar: Beide tragen `primary`, und **eine einzige Operation mit diesem Kennzeichen stellt die ganze Liste um** — alles ohne `primary` wandert dann hinter das ⋯-Menü. Deshalb tragen die zwölf Sprünge in eine Kindtabelle jetzt `primary`; sonst wäre von der Bestell-Liste nur der Stift übrig geblieben, statt der fünf Wege, für die es sie gibt. Im Kern ist der Sprung zu den Kindern ebenfalls `primary`. Ergebnis ist die Form von `tl_news`: Sprünge, Stift und Auge in der Zeile, kopieren, löschen und ansehen hinter ⋯ (A/C-12)
- 🔴 **Dabei verschwand der ausgegraute Löschen-Knopf — und zwar lautlos.** `disable()` nimmt den Link weg und tauscht das Symbol; das Template zeichnet eine Operation ohne Link **nur in der Zeile** als blankes Symbol (`elseif icon and not menu`) und im ⋯-Menü **gar nicht**. Damit war die Zusage aus C-2 („der Löschen-Knopf ist ausgegraut") unsichtbar geworden, obwohl der Schutz selbst nie weg war. Nachgemessen: kein `act=delete` und kein `--disabled`-Symbol mehr in der Versandarten-Liste. Die drei Masken mit einem Lösch-Voter nennen die Operation jetzt `'!delete'` — das Ausrufezeichen setzt `primary` und hält den Knopf dort, wo man ihn sieht (A/C-12)
- 🔴 **Zwanzig versionierte Masken hatten keinen Weg in ihre eigene Historie.** `versions` ist seit 5.7 eine Standardoperation, aber Contao stellt die Standards nur **voran**, solange keine deklarierte Operation ein Name ist — und diese Listen schrieben alles aus. Nachgeprüft: Ein Shop hatte **17 Versionen** und die Liste kein `diff`-Symbol. Kein Datenverlust, das Versions-Auswahlfeld steht im Bearbeiten-Formular; es fehlte der Weg aus der Liste. Der Knopf trägt kein `primary`, es bewegt sich also keine Zeile, und `diffCallback()` schaltet ihn für Datensätze mit weniger als zwei Versionen ab — geprüft an den Steuersätzen: Eintrag genau bei dem einen Satz mit drei Versionen, bei keinem der sieben mit einer (A/C-12)
- Doctrine quotet reservierte Spaltennamen **nicht** selbst — auch nicht in `insert()`/`update()` mit einem Array. Die Spalte `order` am Warenkorb hätte den ersten Schreibvorgang auf dem Server mit einem Syntaxfehler beendet, der die Spalte nennt und nichts erklärt. Aufgefallen ist es erst, weil C-7 der erste Schreiber ist; das Testschema wich der Frage bis dahin aus, indem es die Spalte anders nannte (C-7)
- Befunde nannten Shops und Seiten mit HTML-Entities statt mit ihrem Namen — „Testshop 2 &#40;DE&#41;" statt „Testshop 2 (DE)". Betraf jeden Befund, der einen Titel aus der Datenbank nennt (C-6)

##### Die Währung gehört an den Startpunkt (C-1c)

> ⚠️ **Für bestehende Installationen ändert sich nichts.** Eine Migration trägt die Währung jedes Shops an seine Startpunkte und macht sie zu dessen einziger erlaubter; wer einen Shop mit einer Währung betreibt, sieht von der Änderung kein Feld und kein anderes Verhalten.

- **Der Shop sagt, welche Währungen er *annehmen kann*, der Startpunkt, welche *hier gilt*.** Bisher hatte ein Shop genau eine Währung — zwei Währungen zwangen zu zwei Shops und damit zu doppelten Zahlungs- und Versandarten, doppelten Lieferländern, zwei Bestellnummernkreisen und zwei UIDs. Block A hatte dieses 1:1-Modell für Sprachen ausdrücklich verworfen und für Währungen trotzdem vorgeschrieben; der Widerspruch ist damit aufgelöst (C-1c, Spezifikation A 4.0)
- **Ein Shop ist eine rechnungsstellende Einheit.** Was zwei Shops trennt, ist, wer die Rechnung schreibt: Heimatland und Steuerregime, eigene UID, Absender, Nummernkreis. Nicht, wie der Kunde hinfindet — Domain, Sprache und Währung sind Zugangswege. Das Heimatland bleibt deshalb am Shop: Verkauft eine Wiener Firma über `/en/` in Pfund, ist das Marktpaar `(GBP, AT)` (C-1c)
- Mehrfachauswahl **Währungen** an der Shop-Konfiguration, Auswahlfeld **Währung** am Startpunkt. Das Feld am Startpunkt erscheint erst, wenn der Shop mehr als eine Währung annimmt; bei genau einer wird sie beim Speichern gesetzt. Eine Währung, die der Shop nicht führt, wird beim Speichern abgelehnt — die Optionsliste allein genügt nicht, Contao nimmt einen gespeicherten Wert außerhalb der Optionen sonst wieder an (C-1c)
- **Ein gefüllter Warenkorb übersteht den Währungswechsel.** Wechselt der Besucher von der Euro- auf die Franken-Seite, bleiben die Positionen und werden neu gerechnet — für den Warenkorb ist das dasselbe wie ein Sprachwechsel, weil `tl_consho_cart_item` Produkt, Menge und Zeitpunkt kennt, aber keinen Betrag (C-1c)
- **Die Sichtbarkeitsprojektion trägt die Währung im Schlüssel** (`pid, shop, language, currency`), ebenso die drei Listen-Indizes — dort jeweils direkt hinter der Sprache, weil Shop, Sprache und Währung auf Gleichheit verglichen werden und nach Preis sortiert wird. Ohne sie überschrieben zwei deutschsprachige Startpunkte in Euro und Franken einander still: der DACH-Fall, nicht ein Sonderfall (C-1c)
- **Eine Definition, was ein Markt ist** (`MarketCriteria`), statt sieben Stellen, die das Paar aus Währung und Land je selbst aus der Shop-Tabelle ableiteten (C-1c)
- Vier neue Befunde auf der Backend-Startseite: **Startpunkt ohne Währung** und **Startpunkt in einer Währung, die sein Shop nicht mehr annimmt** (beides Warnungen), **Shop ohne Währung an allen Startpunkten**, und als **Hinweis** — er sperrt nichts — dass mehrere Shops sich Mitglieder, Adressen und UIDs teilen. Letzteres setzt einen Verantwortlichen im Sinne der DSGVO voraus; zwei fremde Unternehmen brauchen zwei Installationen (C-1c)
- Eine gewählte Versandpauschale wird jetzt **gegen jede erlaubte Währung des Shops** geprüft statt nur gegen eine; vorher blieb die zweite Währung stillschweigend ungeprüft (C-1c)

### Geändert

- 🔴 **`FilterCountsInterface` hat eine neue Methode `count()` und an `countsFor()` den Parameter `bool $availableOnly = false`.** Eine fremde Implementierung der Andockstelle muss beides nachziehen — ohne den Parameter bricht PHP die Klasse beim Laden ab. „Nur verfügbare" zählt durch die Variante, die die Filter erfüllt, nicht durch das Produkt (Verfügbarkeit, VF-3)
- **Schlüsselvorrat:** Das Feld „Warnen ab" entfällt; die Schwelle ist „Nur noch wenige ab" am Hauptprodukt, und der Befund „Schlüsselvorrat knapp" geht im Befund „Bestand knapp oder leer" auf (G-5)
- **Eine unbekannte Shop-ID nennt die vorhandenen Shops** (`consho:check --shop`, `consho:tax:diagnose`), ein unlesbares Datum die erwartete Form — damit ein Agent nicht IDs durchprobiert. Die Shop-Liste im Backend zeigt die erlaubten Währungen statt der Übergangsspalte `currency` (I7)
- **Der Kaufklick läuft in READ COMMITTED**, damit ein Käufer, der auf den letzten Schlüssel gewartet hat, den Kauf vor ihm sieht (G)
- **Datumsangaben im Backend** — Befunde „Offene Widerrufe" und „Wartende Kündigungen", Widerrufsliste — folgen dem Datumsformat der Contao-Einstellungen statt fest `d.m.Y` (Abo-7)
- **Eine Befundprüfung, die scheitert, nimmt das Backend nicht mehr mit** — etwa zwischen Entpacken und `contao:migrate`; sie wird ins Log geschrieben und übersprungen (Abo-7)
- 🔴 **`FilterCountsInterface::countsFor()` hat einen zusätzlichen Pflichtparameter `string $currency`.** Die Schnittstelle ist die dokumentierte Andockstelle für ein Modul, das die Filterzählung bei großen Katalogen ersetzt — eine fremde Implementierung muss angepasst werden. Die Filterzahlen lesen die Sichtbarkeitsprojektion, und die ist seit C-1c auf die Währung geschlüsselt; ohne den Parameter zählte ein Modul über zwei Währungen hinweg (C-1c)
- `tl_consho_price.currency`, `tl_consho_shipping_price.currency` und `tl_consho_shop.currency` haben **keinen Vorgabewert `EUR`** mehr, sondern einen leeren. Die Backend-Maske belegt die Währung seit C-1b richtig vor, aber das erreichte nur die Maske: Eine Zeile, die daran vorbei entstand — über ein Modell, die Kommandozeile, eine Migration —, wurde still zu einem Europreis, auch in einem Shop, der gar nicht in Euro verkauft (C-1c)
- `symfony/intl` steht jetzt in `composer.json`. Genutzt wird es seit dem 13.09. direkt; dass `contao/core-bundle` es mitbringt, ist keine Zusage, auf die sich ein Bundle stützen darf (C-1c)
