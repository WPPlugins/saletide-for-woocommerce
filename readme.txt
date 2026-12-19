=== Saletide for WooCommerce ===
Contributors: nugget11
Tags: woocommerce, sale price, bulk discount, countdown timer, rollback
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.9.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Put your whole WooCommerce store on sale in minutes. Preview every new price first, then undo the whole sale in one click.

== Description ==

Saletide puts a whole catalogue on sale without editing products one by one, and without the usual worry of a bulk edit: nothing is written until you have seen every price it will produce, and everything it writes can be undone exactly.

Use it for Black Friday, seasonal sales, clearance, or any time you need "20% off everything in this category" without opening hundreds of products.

**How a campaign works**

1. Choose the products: the whole store, or a selection by product, category, tag and product type.
2. Choose the change: a percentage or a fixed amount off, written to the sale price (the usual choice, so the storefront shows the struck-through original) or to the regular price.
3. Choose the rounding: none, whole numbers, or prices ending in .99.
4. Preview. Every affected product and variation is listed with its current price, its new price and the effective discount, along with totals, warnings and anything that will be skipped. Exclude any row you do not want touched.
5. Apply. Saletide snapshots every current price, then writes the new ones in the background, so a large catalogue neither times out nor needs the browser tab left open.
6. Roll back at any time from History. Each item returns to the exact price it had before, and items that someone edited by hand since the campaign ran are flagged instead of being silently overwritten.

**Sale countdown bar and product badge (new in 1.8)**

Urgency sells. Saletide can show shoppers how long the sale has left:

* A slim countdown bar at the top of every page ("Sale ends in 2d 04h 12m 09s"), with your own text and an optional link to the sale. It follows the end of the running Saletide campaign automatically, falls back to the soonest product sale end date, or counts down to a fixed date and time you choose.
* A "Sale ends in ..." badge under the price on product pages whose sale has an end date, including variable products.
* Works with classic themes and block themes. The bar can be dismissed, hides itself when the time is up, and is readable by screen readers.
* Lightweight: one tiny script with no dependencies, loaded only on pages that have something to count down. Off until you switch it on under WooCommerce > Saletide > Settings.

**Built to be safe on a live store**

* Preview and apply share one calculation, so what you preview is what gets written.
* Safety limits stop runaway discounts, prices below a minimum and sale prices at or above the regular price.
* Variable products are priced per variation, never on the parent.
* Existing orders are never touched. Grouped, external and subscription products are never modified.
* Background batches are small and self-healing: a batch that dies mid-run is picked up again automatically.
* Full audit history of every campaign, what it changed and what it skipped.
* Compatible with High-Performance Order Storage (HPOS) and the product block editor.
* No tracking and no external requests from the free plugin.

**Multilingual and multi-currency stores**

With WPML and WooCommerce Multilingual, Saletide changes original-language products only and lets WooCommerce Multilingual carry the price to translations, so nothing is discounted twice. With WCML multi-currency, it changes the base currency and leaves custom secondary-currency prices alone.

**Free and Pro**

The free plugin is complete for "X% or X off, with a preview and a rollback", with no limit on products or campaigns.

[Saletide Pro](https://eveningdesk.cloud/saletide/) adds:

* Scheduled sales that start and end on their own.
* Price increases, exact prices and clearing sale prices.
* Individual discounts and rounding for single products and variations, plus bulk quick discounts from the preview table.
* Every rounding rule: .95, .90, .49, nearest 0.05 / 0.10 / 0.50, custom endings and steps, rounding up or down.
* More ways to treat products already on sale: build on the current sale price, or keep whichever price is lower or higher.
* Filters by stock status, sale status, price range, product name, SKU and product ID.
* Edit a campaign after it has run: change its products, discount, rounding or dates, preview exactly what changes, and apply only the differences. Products taken out get back the price they had before.
* Countdown bar in your brand colours, at the top of the page or fixed to the bottom of the window.
* Adjustable safety limits and history retention.
* CSV export of any campaign.

Pro has a [14-day free trial](https://checkout.freemius.com/plugin/40120/plan/69107/?trial=free) and costs 55 EUR per site per year. You can also try the plugin in your browser with the [live demo](https://eveningdesk.cloud/saletide/).

== Installation ==

1. Install and activate WooCommerce 7.0 or newer.
2. Install Saletide from Plugins > Add New, or upload the plugin folder to `/wp-content/plugins/`, and activate it.
3. Open WooCommerce > Saletide and create your first price update.

Saletide runs its background work through Action Scheduler, which ships with WooCommerce. The Diagnostics tab checks that the queue is working.

== Frequently Asked Questions ==

= Does Saletide change anything before I click Apply? =

No. The form and the preview only read prices. Product prices change when you apply the campaign, and not before.

= How does rollback work? =

Before a campaign writes anything, Saletide records every price it is about to change. Rolling back restores those exact values. If a product was edited after the campaign ran, it is reported as a conflict and left as it is, unless you choose to force the rollback.

= What happens to products that are already on sale? =

You choose per campaign: replace the existing sale price with one calculated from the regular price (recommended), or skip those products. The existing sale price is kept in the rollback snapshot either way.

= My store has thousands of products. Will this time out? =

No. The preview loads page by page, and applying a campaign runs in small background batches through Action Scheduler. You can close the page while it runs and follow progress on the Campaigns tab.

= Does it work with variable products? =

Yes. Each variation is priced and shown in the preview on its own, and the parent product's displayed price range is kept in sync.

= Can I put the sale on a schedule, for example Black Friday at midnight? =

Scheduled start and end dates are part of Saletide Pro. With the free version you apply the campaign when you want the sale to begin, and roll it back when it should end.

= Can I show a countdown timer for my sale? =

Yes, since version 1.8. Turn on the countdown bar and/or the product page badge under WooCommerce > Saletide > Settings > Sale countdown. The bar can follow the end of your Saletide campaign automatically or count down to a fixed date and time. The badge appears on products whose sale has an end date. Custom bar colours and a bottom position are part of Saletide Pro.

= Does it work with HPOS and the product block editor? =

Yes. Saletide never reads or writes order data, and it declares compatibility with both.

= Does it work with WPML, WooCommerce Multilingual and multi-currency plugins? =

Yes. See "Multilingual and multi-currency stores" above.

= What happens to my data if I uninstall? =

Campaign history and rollback snapshots are kept unless you tick "Delete all Saletide data when the plugin is uninstalled" in Settings, so reinstalling brings back your history and the ability to roll back.

= Does Saletide send data anywhere? =

No. The free plugin makes no external requests. The "Saletide Pro" links in the admin are ordinary links that only go anywhere if you click them.

= I upgraded to Pro. Do I keep my campaigns? =

Yes. Pro contains everything in the free plugin and uses the same campaigns, history and settings. When both are active, the free plugin steps aside.

== Screenshots ==

1. Describe the campaign: which products, what change, which rounding rule.
2. The preview: every product and variation with its current price, new price and effective discount, before anything is written.
3. A completed campaign: every item before and after, with one-click rollback.
4. History of every campaign and rollback.

== Upgrade Notice ==

= 1.9.0 =
Adds a first-run quick-start checklist, clearer Pro feature previews inside Saletide's screens, a Settings/Pro Trial shortcut on the Plugins page, and a dismissible review prompt after a completed campaign. No database changes.

= 1.8.0 =
New: an optional sale countdown bar and product page "Sale ends in" badge. Off by default; switch it on in Settings. No database changes.

= 1.7.1 =
Adds a clearer Free vs Pro comparison inside the plugin, a free-trial link, and a refreshed readme. Tested with WordPress 7.2 and WooCommerce 11.3. No database changes.

== Changelog ==

= 1.9.0 =
* New: first-run quick-start checklist at the top of Saletide's main screen until your first campaign is created (dismissible).
* New: clearer Pro feature previews inside Saletide's New Price Update and Settings screens (scheduled dates, smart price endings, countdown bar styling) in the free edition.
* New: Settings and Pro Trial shortcuts on the Plugins screen.
* New: dismissible WordPress.org review prompt shown inside Saletide's screens after a completed campaign or rollback.

= 1.8.0 =
* New: sale countdown bar. A slim, dismissible bar at the top of every page shows the time left in the sale. It follows the running Saletide campaign's end date automatically (or the soonest product sale end date), or counts down to a fixed date and time. Custom text and an optional link.
* New: "Sale ends in ..." badge under the price on product pages whose sale has an end date, for simple and variable products.
* Both work with classic and block themes, are off until switched on under Settings > Sale countdown, and load one small dependency-free script only on pages that show a countdown.
* Pro: countdown bar colours and a bottom-of-window position.

= 1.7.1 =
* New: a plain "Free and Pro" comparison on the New Price Update screen, with a link to the 14-day free trial.
* New: short, text-only hints where a Pro feature is relevant (price operations, rounding, scheduling) and a single note after a campaign finishes. None are shown in Saletide Pro and none appear outside Saletide's own screens.
* Links to the Saletide Pro page now go straight to the page (no redirect) and carry a campaign tag; nothing is sent unless the link is clicked.
* Tested with WordPress 7.2 and WooCommerce 11.3.
* Updated readme: clearer description, Free vs Pro section and more answers in the FAQ.

= 1.7.0 =
* The plugin is now called Saletide for WooCommerce (formerly SalePilot). Campaigns, history and settings carry over unchanged.
* Declares WooCommerce as a required plugin, so WordPress asks for it before activation.

= 1.6.0 =
* Pro: Pro features follow the licence. They are on during a trial or an active licence, and a lifetime licence never ends. When a trial, yearly licence or monthly subscription ends without renewal, Saletide works like the free version. Campaigns created with Pro keep running and can still be rolled back.

= 1.5.2 =
* New plugin icon.

= 1.5.1 =
* Passes the WordPress Plugin Check with no errors or warnings.
* Translator notes added to every string with a placeholder.
* Removed a leftover diagnostic that queried the background queue on every clean-up pass.
* The free edition leaves loading its translations to WordPress.

= 1.5.0 =
* Pro: edit a campaign after it has run. Change its products, discount, rounding or dates in the usual form, see in the preview what changes for each product, and apply only the differences. Products taken out get back the price they had before the campaign, and rolling back still restores every price from before it.
* Pro: this replaces the separate "add products" box and "remove selected" button from 1.4.0.
* A draft can be reopened in the form with "Change settings" before it is applied.
* Database updates now also run before background work, not only when an admin page is opened.

= 1.4.0 =
* Pro: add products to a campaign that has already run, or take products out of it. Added products get the campaign's rule and are written right away. Removed products get back the price they had before.
* Fix: recovering a stalled campaign could stop with a PHP error instead of restarting its batches.
* Fix: a failure while preparing a campaign is now caught and handed to the background queue, as intended.

= 1.3.0 =
* First public release.
