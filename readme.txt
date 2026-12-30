=== MannMade Sales Tax ===
Contributors: musicmannstudios
Tags: sales tax, vat, gst, woocommerce tax, tax rates
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Free sales tax, VAT and GST for WooCommerce, down to the street address, worked out on your own site with no fee per order.

== Description ==

MannMade Sales Tax charges the right sales tax, VAT or GST on every WooCommerce order. It keeps official tax data on your own site and works out each order's tax there, from the customer's address down to the county, city and special district. It is free: no license, no account, no fee per order or per lookup, and nothing is locked.

* **Every address the data covers is taxed.** There is nothing to set up place by place. If there are places you don't want to charge, list them under "Don't charge tax in…".
* **United States:** rates by street address in the 24 Streamlined Sales Tax states, California, Maryland, Massachusetts and the District of Columbia, with product taxability by tax code (clothing, groceries, medicine, software, services and more), state tax holidays and local caps.
* **The UK, 25 EU countries and more:** Australia, New Zealand, Japan, South Korea, Liechtenstein, the Philippines, Colombia, Costa Rica, the Dominican Republic, Peru and Uruguay too. Standard and reduced rates by tax code, schemes for sellers from abroad (EU OSS and IOSS, UK, Australia and others) and import limits. EU VAT numbers are checked at checkout with the European Commission's VIES service.
* **Exemption certificates** for customers who don't pay tax, with their dates and a copy of the certificate kept privately on your site.
* **Returns:** a report per filing period, with a CSV file, and every paid order and refund recorded with the tax charged.
* **Thresholds:** see where your sales cross a state's economic nexus threshold (information only).
* **Tax data updates on its own once you turn it on.** Nothing is downloaded until you say so on the Sales Tax page. From then on, a package for each place you use downloads once a day in the background and is checked against its signature before it is used; a failed update keeps the last good data. The only outside call checkout itself can make is the EU VAT number check, above.

The data comes from official sources (state and national tax authorities and the Streamlined Sales Tax project), and each package names its sources and dates.

MannMade Sales Tax calculates tax. It does not file returns or pay tax for you, and it is not legal or tax advice: check that the result fits your business.

== External services ==

This plugin connects to these services, and to none of them just by being activated. The only one it contacts during checkout is VIES, and only when a customer enters an EU VAT number.

= Tax data server (mannmade.us) =

The plugin downloads its tax data packages (rates, boundaries, tax codes, exchange rates for import limits) from MannMade Solutions' tax data server at https://mannmade.us/wp-json/mmi-tax/v1/. This happens only after you click "Turn on tax data downloads" on the Sales Tax page: then once a day in the background, when you click "Sync now", and when you add a place. You can turn it off again on the same page. Each request sends your site's address, the plugin's version and the places you need data for, so the server can limit how often one site asks. No customer or order data is sent.

Only if you turn on "Address check after an order" (off by default, on the Sales Tax page): when the data on your site could place a paid order's address only by its ZIP code, that order's address (street, city, state, ZIP code and country) is sent to the same server once, after the order, to check the tax against the full street address.

Terms of use: https://opentaxrates.org/terms/
Privacy policy: https://mannmade.us/privacy-policy/#mannmade-sales-tax

= EU VAT number check (VIES) =

Only once you have turned calculation on, and only in a store that charges VAT in EU countries other than its own: when a customer enters a VAT number at checkout, the plugin asks the European Commission's VIES service whether the number is valid, sending the country code and the number only. Answers are kept for a while so the same number isn't asked again.

Service: https://ec.europa.eu/taxation_customs/vies/
Legal notice and privacy: https://commission.europa.eu/legal-notice_en

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. Open WooCommerce → Sales Tax (MannMade → Sales Tax if another MannMade plugin is installed) and click "Turn on tax data downloads". Your store's own place (from WooCommerce's store address) downloads in the background within a minute or two; then add any other place you sell into.
3. Give products that aren't shipped a tax code (for software sold as a download, "Prewritten computer software, delivered electronically").
4. When the data has loaded, turn calculation on under Calculation.

== Frequently Asked Questions ==

= Is it really free? =

Yes. There is no license, no paid version of this plugin and no fee per order. A store downloads signed data packages once a day and does every calculation itself, so serving it costs little.

= Does checkout call an outside service? =

Tax itself is always worked out on your own server, from data already on it. The one exception is the EU VAT number field: if a customer enters a number, checkout asks the European Commission's VIES service to confirm it, since only that confirms whether VAT should be removed. The daily data update, and if you turn it on, the after-order address check, run in the background and never during checkout.

= Which places have data? =

The ones listed above. A place is added once its official sources are confirmed to allow sharing their data, and the Overview shows which of your places have data.

= What happens to places without data? =

In the US, a state without data is charged no tax, and the Overview says so. Outside the US, your own WooCommerce tax rates for a country keep applying until its data has arrived.

= What does uninstalling remove? =

Deleting the plugin removes its settings, its tax data tables and its scheduled jobs. It keeps your records: the table of orders and refunds with the tax charged, the exemption certificates table and the certificate copies, because you may need them for an audit. Delete those tables (prefix `mannmade_tax_transactions`, `mannmade_tax_transaction_jurisdictions`, `mannmade_tax_exemptions`) yourself when you no longer need them.

== Screenshots ==

1. The Overview: whether tax is being calculated, where, and which tax data packages are in use.
2. Check an address: tax on a $100 item worked out exactly as checkout does it, down to the city, placed by street address range.
3. A product's sales tax code, set in the Product data box beside WooCommerce's tax status and class.
4. Tax codes, with the matching Stripe, TaxJar and Avalara codes where there is one.
5. Your sales into each state against its economic nexus threshold, from your own orders (information only).
6. Adding a customer's exemption certificate, with its states, reason, dates and a copy kept on your site.

== Changelog ==

= 1.1.2 =
* Fixed: a product category without a sales tax code of its own now uses its parent category's, as its field says. Before, products in it were taxed as if no category had a code. If you set a code only on a parent category, tax on products in its subcategories can change with this update.

= 1.1.1 =
* Changed: the Transactions and Exemptions lists have their page buttons above and below the table, with a menu for how many rows to show. Turning a page no longer reloads the screen.

= 1.1.0 =
* Changed: the plugin is now called MannMade Sales Tax.
* Changed: nothing is downloaded until you turn on tax data downloads on the Sales Tax page, which says what is sent and where. You can turn them off again there; the data already on your site stays in use.

= 1.0.3 =
* Changed: the Sales Tax page takes its colors and spacing from the same shared values as MannMade's other plugins, so its tables, tiles, badges and buttons match them. Table rows are tinted under the pointer.

= 1.0.2 =
* Changed: on a site that also runs another MannMade plugin, Sales Tax is under the MannMade menu with them instead of under WooCommerce.

= 1.0.1 =
* First public release: free sales tax, VAT and GST for WooCommerce, calculated on your own site from signed official data, with no license, no account and no fee per order.
* Rates by street address in 27 US states and DC, product taxability by tax code, tax holidays and local caps; the UK, 25 EU countries and 11 more with reduced rates, schemes for sellers from abroad and EU VAT number checks.
* Exemption certificates, a Returns report per filing period with CSV, and a threshold monitor.
* The after-order address check for orders placed only by ZIP code is off unless you turn it on.
