=== PurchaseDesk – Purchase Orders, Landed Cost, COGS & Suppliers for WooCommerce ===
Contributors: erenlabs
Tags: purchase order, cost of goods, landed cost, procurement, goods received note
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 1.0.22
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Purchase orders for WooCommerce: suppliers, goods receipt, landed cost and cost of goods (COGS) in one step. Procurement without a spreadsheet.

== Description ==

WooCommerce tracks what you sell. It has never tracked what you **buy** — so the
purchasing side of a store ends up in a spreadsheet, and the cost of goods ends
up out of date.

PurchaseDesk closes that half of the loop: procurement and purchase order
software that lives inside the store you already run. Raise a purchase order for a supplier, send it,
then receive the goods when the box arrives — in full or a few units at a time.
Receiving is the only step you take: stock goes up, the product's cost of goods
(COGS) is updated, and the receipt is logged so you can see exactly who received
what, when, and at what price.

= Purchase orders, goods receipt and COGS in one pass =

Purchasing is three jobs that most stores do in three places. PurchaseDesk does
them in one:

1. **Raise the purchase order.** Pick a supplier, search your catalogue by name,
SKU or barcode, set quantity and unit cost per line, and send it. Track it
through draft → ordered → partially received → received.
2. **Book the goods in.** When the delivery lands, receive against the order —
the whole thing or the eleven units that actually turned up. This is the goods
received note step — stock receiving proper — and it is the only place stock moves.
3. **Let the cost follow.** The unit cost you received at becomes the product's
cost of goods, written where WooCommerce and the established COGS plugins read
it — including WooCommerce core's own Cost of Goods Sold field when that feature
is on.

Because the receipt *is* the stock movement, there is nothing to reconcile
afterwards: no second system, no CSV round-trip, no month-end guess about what
you actually paid. That is the whole point of keeping purchase management inside
WooCommerce rather than beside it.

= Landed cost: freight and duty belong in the product cost =

A product bought at 10 that cost 1 to ship in did not cost 10. Type what the
delivery cost you in freight, duty and other charges, one amount for the whole
order, and PurchaseDesk shares it over the lines by their value as you receive.
On an order worth 200 with 20 of freight, that product is booked at 11, and the
receipt history and every margin you work out start from the real figure. Each
line shows its landed unit cost before you receive anything.

= Supplier management, and the reorder list that uses it =

Supplier management here means real records — contact person, email, phone,
address, lead time and notes — not a text field on an order. Set a default supplier and a
supplier SKU per product, keep reorder points and default order quantities on
the same screen, and stock replenishment becomes a list: what to buy next, with
anything already on its way subtracted so you never order the same thing twice.

= What it does =

* **Suppliers** — real supplier records with contact person, email, phone, address, lead time and notes.
* **Purchase orders** — search your catalogue by name, SKU or barcode and add lines in a click; set quantity and unit cost per line; track the order through draft → ordered → partially received → received. Search, filter and sort the order list.
* **Goods receipt, in full or a few units at a time** — stock is written through WooCommerce's own product API, so every integration, low-stock notice and lookup table stays correct. Receiving the same delivery twice cannot double-count.
* **Add to order** — one click on a reorder row puts the suggested quantity on that supplier's draft order.
* **Landed cost** — freight, duty and other costs of an order, shared over its lines by value and added to each unit cost as goods arrive.
* **Scan to receive** — a barcode scanner is just a fast keyboard. Scan a code and the matching line counts up.
* **Stock adjustments** — record damage, loss, customer returns, goods sent back to a supplier or a plain correction, each with a reason and a note.
* **Product cost the rest of your store can see** — cost is written where WooCommerce and the established cost-of-goods plugins read it, including WooCommerce's built-in Cost of Goods Sold field when you have it enabled.
* **Planning grid** — set reorder points, default order quantities and suppliers for a whole page of products at once, and edit each product's cost and supplier SKU inline on the same screen. Setting them one product at a time is why inventory plugins stay empty.
* **Reorder list** — everything at or below its reorder point, with anything already on its way subtracted so you never buy the same thing twice. Snooze a product for two weeks when you do not want to see it.
* **Undo a receipt** — received 100 when 10 arrived? Reverse it. Stock and the order go back, and the reversal is written into the history rather than hiding the mistake.
* **Email the order to your supplier** — the products, quantities and prices, sent from your own site.
* **Full history** — an audit line for every receipt, reversal and adjustment, with the quantity and the stock level before and after; receipts also record the unit cost, adjustments the reason. Deleting an order never destroys it.
* **Duplicate an order** — next week's order is usually last week's order. Copy any purchase order into a fresh draft: same supplier, same lines, same costs, nothing received.
* **Bulk actions on the order list** — mark a whole page of orders as ordered, move them back to draft, cancel or delete them in one go, with status tabs that carry a count.
* **Export your own records** — purchase orders, goods received and every stock movement, as CSV, whenever you want. Your records are yours; nothing is held back to sell you an upgrade.
* **CSV import with a dry run** — bring cost, supplier, supplier SKU, reorder point and default order quantity in from a spreadsheet. You see exactly what will change — row by row, with the numbers already read the way they will be written — before anything is saved.
* **Settings** — order numbering, whether receiving updates cost, who is allowed to change stock, and how many orders a page shows.

= Works with the rest of your stack =

Cost is not stored in a private field. PurchaseDesk reads and writes the keys
the WooCommerce ecosystem already uses, and prefers WooCommerce core's own Cost
of Goods Sold value when that feature is switched on. If you already have costs
from another inventory or cost-of-goods plugin, PurchaseDesk reads them on day
one — nothing to migrate.

= PurchaseDesk Pro =

A separate paid version is available from the plugin's home page and adds:

* Weighted-average costing (instead of last-cost) as stock arrives
* Turn the reorder list into draft purchase orders in one click, grouped by supplier
* A purchasing dashboard: stock value at cost, spend versus the previous period, and a receipts trend chart
* Purchase reports over a period you pick (7, 30, 90, 180 or 365 days): spend by supplier with each supplier's share, receipts over time, and the value still on order
* A full inbound table: everything outstanding per product across every open order on one screen (the free reorder list already subtracts what is on its way, and the free dashboard totals it)
* A printable purchase order to send your supplier (print or save as PDF from your browser)
* Export the spend REPORT as CSV for the period you are looking at (your own records export free, above)
* A purchasing dashboard trend chart and stock value at cost
* Scan barcodes with a phone camera while receiving, where the browser provides the Barcode Detection API: Chrome or Edge on Android, and Chrome on macOS (Windows, Linux and iOS browsers do not offer it today; a USB or Bluetooth scanner works everywhere and is free)
* Email support answered on weekdays by the developer

= Documentation and links =

* [Documentation](https://erenlabs.net/purchasedesk-for-woocommerce/docs/): purchase orders, receiving, costs, the reorder list and the CSV import, step by step
* [Plugin home page, free and Pro compared](https://erenlabs.net/plugins/purchasedesk/)

== Installation ==

1. Upload the `purchasedesk-for-woocommerce` folder to `/wp-content/plugins/`.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Open **PurchaseDesk → Suppliers** and add your first supplier.

WooCommerce must be installed and active.

== Frequently Asked Questions ==

= Is this a goods received note (GRN)? =

That is exactly what the receiving step is. When a delivery arrives you receive
against the purchase order — in full or line by line — and PurchaseDesk records
the quantity, the unit cost, who received it and when, then moves the stock. The
history keeps every receipt, so the goods received note is a record you can go
back to rather than a slip of paper in a drawer.

= Does PurchaseDesk calculate landed cost? =

Yes, since 1.0.21, in the free version. Under the order lines there is one field
for freight, duty and other costs. Enter the amount before you receive: it is
shared over the lines by their value and added to each unit cost, so the
product's cost of goods is its landed cost. Received in full, the receipts of an
order add up to the goods plus the freight. If the amount or a price changes
after goods have been received, those goods keep their cost and the order screen
tells you how much is missing or too much. The price on your next order is still what the
supplier charges, and the supplier never sees the freight amount.

= Can I use it for vendor management, not just purchasing? =

Yes, within reason. Suppliers are first-class records with contact details, lead
time and notes, and every order, receipt and adjustment is filed against the
vendor it belongs to — so you can see what you buy from whom, how often, and at
what price. It is purchasing-side vendor management; it is not a contracts,
onboarding or compliance system.

= Does this change how WooCommerce stores stock? =

No. Stock is written through WooCommerce's own product API, exactly the way the
product screen does it, so anything that listens for stock changes keeps working.

= Where is the product cost stored? =

If WooCommerce's Cost of Goods Sold feature is enabled (WooCommerce → Settings →
Advanced → Features), that is the value PurchaseDesk writes. It also mirrors the
cost to the meta keys that established cost-of-goods plugins read, so reports
elsewhere in your store agree with it.

= Can I receive part of an order? =

Yes. Receive line by line and in any quantity; the order moves to "partially
received" until every line is complete. Receiving the same delivery twice cannot
double-count, because each line records how much has already been posted.

= Does it work with variable products? =

Yes. Add the specific variation rather than the parent, because a variable
product does not hold stock of its own — PurchaseDesk asks you for the variation
if you pick a parent by mistake. Receipts, adjustments and history record both
the parent product and the variation, so your records line up either way.

= I already track cost with another plugin. Do I have to migrate? =

No. PurchaseDesk reads the cost keys the WooCommerce ecosystem already uses, and
prefers WooCommerce core’s own Cost of Goods Sold value when that feature is
switched on. Existing costs show up on day one; there is nothing to import.

= Can I bring suppliers, costs and reorder points in from a spreadsheet? =

Yes. The CSV import covers cost, supplier, supplier SKU, reorder point and
default order quantity, and it runs a dry run first: you see row by row exactly
what will change, with the numbers already read the way they will be written,
before anything is saved.

= I received the wrong quantity. Can I undo it? =

Yes. Reverse the receipt and both the stock level and the order go back to where
they were. The reversal is written into the history as its own line rather than
quietly editing the original, so the audit trail still shows what happened.

= Does my shop manager need to be an administrator to use it? =

No. PurchaseDesk checks the standard WooCommerce capability, so any Shop Manager
can work with orders and receipts. A separate setting controls who is allowed to
change stock, if you want receiving to be narrower than that.

= Can I send the purchase order to my supplier? =

Yes. The order — products, quantities and prices — can be emailed to the supplier
from your own site. Pro also adds a printable version you can save as a PDF from
your browser.

= What happens to my data if I delete the plugin? =

Deleting PurchaseDesk removes what it created: its tables, its settings and its
supplier records. Export first if you want to keep the history — purchase orders,
goods received and every stock movement export as CSV for free, at any time. If
you have both the free and the paid build on disk, removing one leaves the
other’s data alone.

= Is this what we call goods inwards? =

Yes. Goods inwards, goods receipt, a goods received note (GRN), booking in a
delivery — the same job under different names. You raise a purchase order for a
supplier, and when the boxes turn up you receive against that order, in full or
a few units at a time. Stock goes up, the product cost is updated where the rest
of your store can read it, and the receipt is logged with who booked it in, when,
and at what price.


== Screenshots ==

1. The dashboard: open purchase orders, late deliveries, what arrives in the next seven days, what needs reordering and which suppliers you are waiting on.
2. A purchase order: pick the supplier, search your catalogue by name, SKU or barcode, set quantity and unit cost per line, add freight and duty to see the landed value, then email the order to your supplier from your own site.
3. Receive the delivery on the order itself, in full or a few units at a time — type the quantities or scan with a USB or Bluetooth barcode scanner. Stock goes up and the product cost follows.
4. The planning grid: set reorder points, order quantities and suppliers for the ticked rows at once, with cost and supplier SKU edited inline — or import them from CSV with a dry run.
5. The reorder list, with anything already on its way subtracted: a product your open orders already cover is not listed, so you never buy the same thing twice.
6. Every receipt is logged with the unit cost and the stock level before and after. Reverse one and a reversal row is added to the history instead of erasing the original.
7. Free forever for the whole purchasing workflow — Pro adds weighted-average costing, draft orders from the reorder list, purchase reports and phone-camera receiving.

== External services ==

This plugin can connect to Freemius (freemius.com) to power the optional Pro upgrade: licence activation, automatic updates for the paid version, and the checkout/upgrade screens. **Nothing is sent unless you opt in.** If you click "Allow & Continue" during the optional opt-in, non-sensitive environment data (site URL, WordPress and PHP versions, active theme/plugins and your admin email) is sent to Freemius to enable licensing and updates; if you skip it, no data is transmitted. Freemius is only contacted for these upgrade/licensing actions.

* Freemius Terms of Use: https://freemius.com/terms/
* Freemius Privacy Policy: https://freemius.com/privacy/

== Changelog ==


= 1.0.22 =
* Fixed: every button on the purchase order now saves what you typed first. A quantity is no longer lost, and your supplier always gets the one on your screen.
* Fixed: costs and quantities such as "3,75" and "1.000" are read the way your shop writes numbers. Anything unclear is refused, not guessed.
* Fixed: a customer return always adds to stock, and a return to a supplier, a damaged or a lost item always takes away. Reasons that can go either way ask you which.
* Fixed: going back in the browser and pressing Receive again no longer books the same goods twice.
* Fixed: if a colleague removes a line while you are typing on it, you are told which one, and nothing is received.
* Fixed: very long orders are saved, received and emailed in full, or refused with a reason.
* Fixed: a fraction is no longer cut off in shops that count whole units.
* Fixed: a cancelled order can no longer be emailed or received.
* Fixed: a product without a cost shows a dash to the supplier instead of zero.
* Improved: order lines and the receipt history are readable on a phone.
= 1.0.21 =
* New: landed cost. One field under the order lines takes the freight, duty and other costs of a delivery. The amount is shared over the lines by their value and added to each unit cost as goods arrive, so the product's cost of goods is what it really cost to get it on the shelf. Each line shows its landed unit cost beforehand, and your next order still starts from the supplier's price. Free, and also in the CSV export of orders.
* New: "Add to order" on every row of the reorder list puts the suggested quantity on that supplier's draft order, or starts one.
* New: a placed order gets its expected date from the supplier's lead time (a date you type is kept), so late deliveries show up without extra typing.
* New: the three-step guide stays on the dashboard until your first delivery is booked in, with finished steps ticked. An "Open" link on the Plugins page.
* Fixed: a sale made in the same moment as a receipt, an undo or a stock adjustment could be overwritten, and the sold units came back into stock. Stock is now changed by the difference, the way WooCommerce books a sale.
* Fixed: a product standing exactly at its reorder point was missing from the reorder list, although the list promises "at or below". Options of a product you have taken off sale are no longer on it.
* Fixed: typing the name of a product with variations in the order picker found nothing. It now offers its variations, also by option ("tee blue"). Variations that share one stock show what is already on its way for it.
* Fixed: a CSV saved by Excel in a Windows code page lost every name with an accented or non-Latin letter, on rows reported as updated. Such files, and Excel's "Unicode text", are now read correctly.
* Fixed: "Received" and "Partially received" could be chosen for an order by hand and silently went back to "Ordered". They follow from the goods you book in and are no longer offered; the screen says how to close an order whose rest is not coming.
* Fixed: set-up gaps counted variations that follow their product's reorder point, and the late deliveries tile stopped at 20.
* Tested with WordPress 7.2 and WooCommerce 11.4.

= 1.0.20 =
* Fixed: the translations that ship with the plugin, free and Pro, did not load on WordPress 6.4, so its screens stayed in English there. They now load on every supported WordPress version. Nothing else changes in this release.

= 1.0.19 =
* For developers: a new filter, purchasedesk_can_set_receive_cap, lets a plugin that embeds PurchaseDesk name who may change "Who can receive stock" (an administrator by default). The settings screen and the save both follow it. Nothing changes on a standalone site.

= 1.0.18 =
* Fixed: a quantity that was not a number of zero or more ("12abc", "-5", "1e5") was quietly turned into one: "12abc" received 12 units into stock, and "-5" was saved as an ordered quantity. Order lines, receiving, adding a product, stock adjustments and (Pro) the reorder list now refuse such a value, keep the old one, move no stock and say why.
* Fixed: with WooCommerce's own Cost of Goods Sold switched on, a typo in its cost field ("12abc", "-5", "abc") was saved as 12, -5 or no cost. The stored cost is now kept, on products and variations, with a message saying why.
* Fixed: a supplier's lead time, and the order-number digits and rows-per-page settings, turned "-5" into 5 and "12abc" into 12 without a word. Such a value now keeps the previous one, and the screen says so.

= 1.0.17 =
* Fixed: a shop manager could lift an "Administrators only" receiving restriction by saving the settings, and then receive. Only an administrator can now change who may receive stock; anyone else sees the choice greyed out.
* Fixed: a unit cost typed with letters or a minus sign ("abc", "-5") was saved as a cost of 0 and received at that cost, which also rewrote the product's cost. Such a value is now refused and the old one kept, with a message saying why: on the order lines (nothing is received until it is corrected), the planning grid, and the product and variation screens. Reorder points and default order quantities are checked the same way.
* Fixed: when every line of a receipt was refused (for example the same form sent twice), the notice still said some lines were received. It now says nothing was received, with the reason on each line.

= 1.0.16 =
* Fixed (Pro): on the reorder list, a product that a draft order covers only in part stays ticked for what is still missing; only a draft that covers all of it leaves the row unticked. The list says how many are still to order.
* Fixed: the reorder list kept offering products that were already on a draft purchase order. The row now says how many are on a draft. In Pro, a second press of "Create draft purchase orders" made a second draft of the same goods: a row a draft covers is no longer ticked, and the same list sent twice makes one draft.
* Fixed: a part delivery could be received twice by pressing "Receive entered quantities" twice, or from a page left open while somebody else received the same boxes. A line that has been received against since the page was opened is now refused, and says so.
* Fixed: reversing a receipt for a product that did not track stock left it tracking stock at zero and out of stock. It now goes back to not tracking stock, with the stock status it had, when that receipt is all that has happened to it.
* Fixed (Pro): a variable product that holds one stock figure for all its variations produced an empty draft order from the reorder list. Its row no longer has a box to tick; add the variations you are buying to an order yourself.
* Fixed: with WooCommerce's Cost of Goods Sold switched off, saving a product wrote the cost a variation takes from its product (or a cost read from another cost plugin) into the variation itself, so it stopped following later changes.
* Fixed: CSV exports wrote negative quantities as text, so a spreadsheet total left out every reversal and every loss.
* Fixed: a receipt that was undone counted as two deliveries on the dashboard, in the delete confirmation and, in Pro, in the reports. The movement list called the undo "Received on PO-…".
* Fixed (Pro): a notice from another plugin could appear inside the printed purchase order.
* Fixed: with a WordPress.org language pack installed, texts the pack did not have (newer ones and, in Pro, the Pro ones) stayed in English. The translations bundled with the plugin now fill those in.
* Improved: the menu marks the screen you are on, and the browser tab is named after it. In Pro, the cost history shows the blended cost in the store's price decimals.
* New: reversing a receipt now puts the product cost back as well as the stock, when that receipt is what set the cost and nothing has changed since: no later delivery of the product, no edit of its cost, no stock movement. In every other case the cost is left alone and the screen says so.
* Fixed: a variation with a reorder point of its own appeared twice on the reorder list, which doubled the dashboard count and, in Pro, the quantity of a replenishment order. A variation that shares its product's stock is no longer listed beside the product.
* Fixed: with WooCommerce's Cost of Goods Sold switched on, a variation that takes its product's cost read as having no cost, and a variation whose figure adds to its product's cost was valued at the difference alone. Clearing a variation's cost no longer records it as zero in WooCommerce's own reports.
* Fixed: a receipt whose history row could not be written is now undone completely. It used to leave the stock and the product cost changed with no receipt to show for it or to reverse.
* Fixed: an import whose supplier names were typed in Turkish capitals ("IŞIK TEKSTİL") created a second copy of the supplier "Işık Tekstil".
* Fixed: CSV export and import no longer treat a backslash as an escape character. A name or note containing a backslash before a quote could end its cell early and shift the rest of the row.
* Fixed: a delivery can no longer be received against a variable product whose variations all keep their own stock, where it landed on a figure nothing is sold from.
* Improved: a barcode scanner that leaves out an EAN's check digit, or sends a UPC with a 0 in front, now finds the product, as long as exactly one product can be meant.
* Improved: a unit cost that cannot be booked is refused before the stock is changed, not after.
* Improved: the supplier list shows the phone number.
* Improved: the plugin no longer writes to the options table on every page view.
* Improved: the purchase-order texts added in 1.0.15 are translated in all seven bundled languages.
* Improved: the free plugin no longer carries leftovers of Pro features: cost code only Pro used, the arithmetic line under a blended cost in the cost history (a Pro line, which the free version also drew for receipts made while Pro was installed), an empty form around the reorder list, and wording that described what only Pro does. The Supplier and Default order quantity tooltips on a product now say what the reorder list does with them.
* For developers: filters and actions to run a receipt or its reversal inside your own transaction, to add a landed cost at receiving, to send the undo to a screen of your own and to add your own settings rows. A product that bundles this plugin as a module defines PURCHASEDESK_EMBEDDED.

= 1.0.15 =
* New: your company details on every purchase order. Settings → "Your company details" takes your company name, address and VAT or business ID, one line each. Left empty, the store name and the WooCommerce store address are used.
* New: your customer number with each supplier, shown on every order to that supplier.
* New: the supplier's own product code. Orders now show "Supplier SKU" next to your SKU. A variation without its own code uses its parent's. The code is recorded when the line is added, so changing it later does not alter orders already sent.
* New: standing instructions per supplier (delivery times, payment terms, references they ask for), shown in their own box on every order to that supplier. The supplier's private notes stay private.
* New: hide prices from suppliers. Turn prices off for every supplier in Settings, or for one supplier on its screen, even when the lines have costs. An order without costs never shows a column of zeroes.
* Fixed (Pro): the printed order showed the order's internal notes, including the "Emailed … to …" send log. Internal notes now never reach the supplier, and the field says so.
* Improved: the email subject names your company rather than the WordPress site title, and the supplier screen separates what the supplier sees from what only you see. On the Pro printed order, product codes no longer break across lines.

= 1.0.14 =
* Fixed: the running total on a purchase order read a quantity of 1.5 as 15 on stores whose thousands separator is a dot (Turkish, German and others), and could disagree with the saved total while costs were being typed. It now reads numbers exactly the way saving does.
* Improved: the free stylesheet no longer includes Pro chart styling.

= 1.0.13 =
* Security: the bundled Freemius SDK is updated to 2.13.5, a security release that closes a stored cross-site scripting issue in its admin notices and two lower-severity issues. Update recommended.
* Fixed: saving a variable product after opening its Variations tab cleared the parent product's cost, supplier SKU, reorder point and default order quantity. The variation fields now post under their own names, so both levels keep their values.
* Tested with WooCommerce 11.2.

= 1.0.12 =
* New: a Help & FAQ screen - 33 answers across seven sections, from "what is the shortest path to a useful setup" to what happens to your data if you delete the plugin, plus a support snapshot you can paste straight into a forum post. It contains no site address, no e-mail and no customer or supplier data.
* New: the dashboard now reads your purchase orders FORWARDS, not only backwards. Alongside what is late, it shows what is arriving in the next seven days, the purchase orders still sitting in draft that nobody has sent, which suppliers you are waiting on and how many units they owe you, and a pipeline bar for draft, ordered and part-received. A set-up panel names the products with no reorder point or no supplier and links straight to the grid that fixes them.
* Fixed: typing a variable product's own SKU on a purchase order reported "Product added to the order." and added nothing. It now says to pick a variation, which is what it always meant.
* Fixed: the "no supplier" count treated every variation of a supplied variable product as unsupplied, because the supplier is set on the parent. On a catalogue of variable products the figure was the whole catalogue and could never fall.
* Fixed: the supplier panel's row for orders raised without a supplier opened every open order instead of those two.
* Fixed: the "days late" badge could be a day out, and "4 hours ago" was up to 45 minutes wrong in half-hour and quarter-hour time zones.
* Fixed: opening the dashboard scanned the catalogue for reorder candidates twice instead of once.
* Changed: in the free version the direct-contact page is no longer offered - free support is the WordPress.org forum, which the new Help screen links to. Paid licences keep the in-admin contact form.
* Translations: all seven bundled languages updated for the new screens.

= 1.0.11 =
* New: the upgrade screen carries a full Store Suite section - a sample screen per plugin, what it is for, five capabilities, who it suits, its own price and a button to its product page, with the bundle arithmetic beside the purchase box.
* New: PurchaseDesk's own upgrade page gains a purchasing-dashboard preview, a three-step "Upgrading takes a minute" block, and four more questions - including what happens to weighted-average cost if the licence lapses.
* Translations: all seven bundled languages updated for the whole upgrade screen, plus strings that had been English since earlier releases - the review request, the automatic-reordering notices, the reorder-list shortfall line and the "receipt already reversed" message.
= 1.0.10 =
* New: Eren Labs Store Suite — the upgrade screen now shows the six-plugin suite and its single-licence bundle.
* New: the plugin accepts a Store Suite bundle licence; one key activates every Eren Labs plugin installed on the site.

= 1.0.9 =
* Compatibility: tested up to WooCommerce 11.1.
* Translations: the free package now bundles the Arabic, German, Spanish, French, Italian, Brazilian Portuguese and Turkish catalogs, so the admin screens follow your site language without waiting for translate.wordpress.org.

= 1.0.8 =
* New: Pro licensing through Freemius — licence activation, automatic updates for the paid version and the in-admin checkout. The free version bundles the Freemius SDK (opt-in only; see External services) and works exactly as before.

= 1.0.7 =
* Fixed: with WooCommerce's Cost of Goods Sold feature on, the product screen showed two cost boxes and saving could wipe or overwrite the cost typed in WooCommerce's own box. PurchaseDesk now defers to the core field and only draws its own when core's is off.

= 1.0.6 =
* Now installs on PHP 7.4 and 8.0 (was 8.1 or later); verified with PHPCompatibilityWP.
* Listing: summary and tags now say purchase desk and supplier.
* New: ships in seven languages — Arabic, German, Spanish, French, Italian, Brazilian Portuguese and Turkish.
* Fixed: the CSV import confirms the file was read before you start; the supplier select lists every supplier, not the first 200.
* Improved: the Free vs Pro table meets WCAG AA contrast.

= 1.0.5 =
* Fixed: a purchase order was emailed in the language of whoever pressed Send,
  not the shop's. Two buyers with different profile languages sent the same
  supplier the same order in two languages. The email now always goes in the
  shop's language; the messages on screen stay in the buyer's.
* The free and Pro builds can now be installed at the same time without one
  overwriting the other's constants at file load.
* Declared the WooCommerce versions this plugin is built and tested against, so
  WooCommerce can tell a merchant whether it fits their install.

= 1.0.4 =
* The plugin's home link now opens the PurchaseDesk page instead of the Eren
  Labs home page.


= 1.0.3 =
* Fixed: the stock-movements CSV export produced an empty file. It queried a column the table does not have, so the download contained only its header row.
* Corrected the description of the planning grid, the audit trail, the Pro report period and the phone-camera browser support to match exactly what the plugin does.

= 1.0.2 =
* Read only the settings keys the screen owns, one per line, each sanitized with a core WordPress function instead of a helper of our own.

= 1.0.1 =
* Sanitize every request value the moment it is read, arrays included, rather than at the point of use.
* Drop load_plugin_textdomain(); WordPress has loaded directory-hosted translations automatically since 4.6.

= 1.0.0 =
* First public release: suppliers, purchase orders with catalogue search, bulk actions and one-click duplication, goods receipt in full or a few units at a time, scan-to-receive, receipt reversal, stock adjustments, the planning grid, the reorder list, CSV import with a dry run, cost history, email to supplier, and a dashboard.
