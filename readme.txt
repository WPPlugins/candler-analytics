=== Candler Analytics – Session Replay for WooCommerce ===
Contributors: candleranalytics
Tags: session replay, heatmaps, woocommerce, analytics, funnels
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 7.4
WC requires at least: 7.0
WC tested up to: 11.4
Stable tag: 1.1.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Session replay and heatmaps for WordPress. With WooCommerce, follow carts and paid orders and see where shoppers stop during checkout.

== Description ==

Pick a step in your WooCommerce checkout funnel and open the available session recordings. See where shoppers clicked, how far they scrolled and whether they tried the same button repeatedly. Form inputs are masked in the browser.

Your store sends paid orders from the server. An order can count even when there's no matching recording. [See how WooCommerce tracking works](https://candleranalytics.com/woocommerce/).

You need a Candler account or an existing Candler server. The hosted free plan covers 1,000 recordings and 10,000 tracked visits per month. Recordings stay available for 14 days.

= What you get in Candler =

* Session recordings, with form fields masked.
* Click and scroll heatmaps, plus rage clicks and dead clicks.
* Product and checkout funnels, with links to available recordings for each drop-off.
* Revenue, orders and add to cart rates by product and traffic source.
* Live view of who's on the store right now.
* Visitor profiles with your own notes and follow-ups.

= What the plugin does =

* Adds the Candler tracking script to eligible pages. It loads asynchronously.
* Describes product, cart and checkout pages to the tracker using WooCommerce data, not page scraping.
* Sends add to cart, remove from cart and purchase events from your server, signed with your server key. You can include paid orders without a tracked visit.
* Sends each purchase once, only after payment is confirmed (processing or completed), in the background with automatic retries. Candler also deduplicates by order ID, so refreshing the order confirmation page never counts an order twice.
* Works with the classic and block cart and checkout, and with High-Performance Order Storage.
* Stores only the anonymous visitor and session IDs on the order (meta keys _candler_visitor_id and _candler_session_id), to help match a payment confirmed later.
* Never sends names, emails, addresses, phone numbers, payment details or order notes.

On a WordPress site without WooCommerce, the plugin adds the tracking script only.

= Privacy =

* An opt-out link and Global Privacy Control are respected.
* You can make tracking wait for cookie consent. The WP Consent API is supported, so compatible consent banners work without extra code.
* Logged-in shop managers and admins aren't tracked unless you turn that off.

== External services ==

This plugin connects to Candler, a session replay and analytics service run by Candler Analytics. It's needed to record visits and report sales.

* The tracking script is loaded from your Analytics URL (https://app.candleranalytics.com by default, or your own Candler server). In the shopper's browser it records page views, clicks, scrolling and session recordings, with form fields masked, and sends them to that same address.
* From your server, the plugin sends cart changes and confirmed orders to the same address: products, quantities, prices, totals, coupon codes and the anonymous visitor and session IDs. It never sends the customer's name, email, address, phone number or payment details.
* The Test connection button on the settings page sends your tracking ID and server key to that address to check them.

Nothing is sent until you save a tracking ID.

[Candler terms of service](https://candleranalytics.com/terms/)

[Candler privacy policy](https://candleranalytics.com/privacy/)

== Installation ==

[Watch the plugin setup](https://candleranalytics.com/videos/install-wordpress-plugin/)

1. Install and activate the plugin. Remove any Candler snippet you added by hand to avoid duplicates.
2. [Create a Candler account](https://app.candleranalytics.com/signup?ref=wordpress-plugin) or sign in and add your store as a website.
3. In WordPress, open Settings, Candler. Paste the tracking ID and server key from your Candler dashboard (Settings, Installation), save, then click Test connection.
4. Clear your page cache: a caching plugin first, then any host or CDN cache.
5. If a performance plugin delays or combines scripts, exclude tracker.js.
6. Use a logged-out browser, allow tracking if prompted and interact with a product. Check Live in Candler, then look for a recording after leaving.
7. On a WooCommerce test store, add a product to your cart and complete a test payment. Check Sales for one paid order.

== Frequently Asked Questions ==

= Do I need a Candler account? =

Yes for hosted Candler. A free plan is available. If you already operate a Candler server, you can enter its address in the settings.

= Why is there a paid order without a recording? =

The order is sent from your server when WooCommerce confirms payment, whether or not the shopper was recorded. Check consent, your remaining recording allowance, recording history and whether the order matched a visit.

= Test connection worked. Why can't I see a visit? =

That button verifies the saved tracking ID and server key. Admins and shop managers are excluded by default. Try a logged-out window and check caching and consent settings.

= What does checkout recording cover? =

Supported store pages where tracking is allowed and the script runs. Form inputs are masked. A separate payment page or protected frame can fall outside replay. Test your store's actual checkout.

= Do I need WooCommerce? =

WordPress alone can load the tracking script. The plugin needs WooCommerce for cart changes and paid orders from the server.

= Will it slow my store down? =

The tracking script loads asynchronously. Check page speed on your theme before and after enabling it. Session recording loads separately, after the page is up. Cart and order events are sent from your server in the background, so shoppers don't wait on them.

= Does it work with a caching plugin or CDN? =

Yes. The tracking script is the same on every page, so cached pages are fine. Clear the cache once after you save your settings. Cart and checkout pages aren't cached by WooCommerce.

= Do I need a cookie banner? =

That depends on where you and your shoppers are. If you need consent first, tick "Wait for cookie consent before tracking". Banners that support the WP Consent API work automatically. Others can call candler.consent(true).

= Can I run it next to another analytics tool? =

Yes. Candler uses its own cookies, script name and order metadata. Running two recording tools adds load, so check page speed and consent settings with both on.

= What happens when I delete the plugin? =

Its settings are removed, and any purchase sends still waiting are cancelled. The anonymous visitor and session IDs stay on past orders. Your data in Candler stays until you delete it there.

== Screenshots ==

1. Checkout funnel with links to visits that stopped at each step.
2. A recorded visit with clicks and cart changes on the timeline.
3. The list of visits with purchases, cart activity and repeated clicks.
4. A product page click heatmap in the demo store.
5. The overview with revenue, cart and checkout rates and pages with rage clicks.
6. The plugin settings in WordPress.

== Changelog ==

= 1.1.2 =
* Tested with WordPress 7.2 and WooCommerce 11.4.
* Links the setup video and written steps inside Settings.
* Explains how to check a first visit and WooCommerce test payment separately from the connection test.
* Announces the connection result to screen readers and clarifies the order option.

= 1.1.1 =
* The settings page links to Candler's free signup until a tracking ID is saved.

= 1.1.0 =
* Scripts are printed with WordPress's script functions instead of hand-written tags.
* Settings page text can be translated.
* Declares compatibility with the WooCommerce block cart and checkout.
* Deleting the plugin removes its settings and cancels pending purchase sends.

= 1.0.0 =
* First release as Candler Analytics.

== Upgrade Notice ==

= 1.1.2 =
Updated setup help and listing information. No tracking or settings changes.

= 1.1.1 =
Adds a signup link to the settings page. No settings change.

= 1.1.0 =
Ready for the WordPress.org plugin directory. No settings change.
