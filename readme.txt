=== Varly ===
Contributors: varly
Tags: a/b testing, heatmaps, session recording, woocommerce, conversion
Requires at least: 6.3
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.4.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Heatmaps, recordings, surveys and A/B tests from Varly on your WordPress site. With WooCommerce, orders are linked to the visit that led to them.

== Description ==

[Varly](https://varly.ai) shows how visitors use your site, with heatmaps, session recordings and surveys, and runs A/B tests to find out which version of a page works better. This plugin connects your WordPress site to Varly. It works on any WordPress site, with or without WooCommerce.

You need a Varly account. Varly is a paid service; see [varly.ai/pricing](https://varly.ai/pricing).

= What the plugin does =

* **Connect to Varly in one click.** Click Connect to Varly, pick your site in Varly, and you're done. There's nothing to copy. You can also paste your site key yourself.
* **Adds the Varly snippet** to the top of every page, so A/B tests show without flicker. It skips the admin, the customizer, feeds, REST requests, post previews and page builder editors. Optionally, it leaves out visits by logged-in administrators (and shop managers).
* **Works with caching and speed plugins.** It keeps WP Rocket, LiteSpeed Cache, W3 Total Cache, Autoptimize, SiteGround Speed Optimizer, Perfmatters, Hummingbird, WP-Optimize, WP Fastest Cache, Jetpack Boost and Cloudflare Rocket Loader from delaying, deferring or combining the snippet.
* **Follows your cookie banner.** Varly never shows its own banner. It reads the choice from Cookiebot, Complianz, CookieYes, Borlabs Cookie and other banners, directly or through Google Consent Mode, and supports the WP Consent API. What Varly does before a visitor accepts follows your consent settings in Varly.
* **Shows the connection status:** whether Varly receives visits, and whether orders arrive.

= With WooCommerce =

* **Sends each order to Varly once it is paid**, linked to the visit that led to it, so A/B test results and click impact can count revenue. Orders are sent from your server in the background, so checking out never gets slower. An order that is never paid is not sent on its own. After an order was sent, a refund, a cancellation, a failed payment, a change to the order, or moving it to the trash or deleting it updates that order in Varly.
* **Sends your order list once a day**, so Varly can compare its revenue with your shop. This list holds all orders, paid or not, with their status.
* **Sends add-to-cart events**, which you can pick as a goal for A/B tests and funnels.
* **Runs on the cart and checkout too**, so you can test, record and survey there. What visitors type in your site's fields is never recorded or sent, checkout recordings hide all text, and payment fields are never recorded. You can leave the checkout out with one setting; your cart and the order confirmation page keep the snippet. See the FAQ "What happens on the cart and checkout?".
* Compatible with the block checkout and the classic checkout, and with High-Performance Order Storage (HPOS).

= What Varly receives about orders =

* **Per order:** the order number, the total (minus refunds, or 0 when it is canceled, refunded or its payment failed), the currency, the number of items, the order time, where the order was made (web shop, admin, point of sale or subscription renewal), whether it was canceled or refunded, and the visitor and session ID of the visit, if the visitor accepted cookies.
* **In the daily order list:** per order the number, time, total, tax, shipping, refunded amount, currency, status (paid, unpaid, canceled or refunded) and where it was made.

Never names, addresses, email addresses, products or payment details. The section External services below says when each of these is sent.

= For developers =

* `varly_print_snippet` (filter, bool): add the snippet to this page or not. Use it to leave out other pages than the checkout.
* `varly_exclude_current_user` (filter, bool): leave out the current user's visits. The snippet still loads, so Varly's visual editor and previews keep working. This needs pages not to be cached for logged-in users.
* `VARLY_APP_URL` and `VARLY_CDN_URL` (constants in wp-config.php): other Varly addresses, for example for a test setup.
* In the browser, `window.Varly` offers `track(name, props)`, `ids()` and `consent(granted)`. See [the Varly help](https://varly.ai/help).

== Installation ==

1. In WordPress, go to Plugins → Add New, search for "Varly", and click Install Now, then Activate. Or upload the plugin zip under Plugins → Add New → Upload Plugin.
2. Go to Settings → Varly and click **Connect to Varly**.
3. Log in to Varly if you aren't already, pick your site and click Connect. With WooCommerce, an owner in Varly can also choose to send orders.
4. You're back in WordPress. In Varly, turn tracking on under Install, then open your site in a private window and accept cookies. Settings → Varly shows when the first visit arrives.

If you use a caching plugin, clear its cache once after connecting.

== Frequently Asked Questions ==

= Do I need a Varly account? =

Yes. Create one at [varly.ai](https://varly.ai) and add your site. Then click Connect to Varly in Settings → Varly.

= Does it work without WooCommerce? =

Yes. On any WordPress site, the plugin adds the snippet, so you get heatmaps, recordings, surveys and A/B tests. The order features switch on by themselves when WooCommerce is active.

= Connect to Varly says my site isn't listed =

Varly only lists sites whose domains include your WordPress address, so a site can't be connected to the wrong place. In Varly, add the domain under Settings → Tracking & privacy → Domains, then click Check again on the Connect page.

= Does Varly set cookies before a visitor accepts? =

No. Varly waits for consent in your cookie banner. Until then it sets no cookies and sends nothing, unless you turned on one of the optional settings in Varly for visitors without consent (privacy mode, tests before consent, anonymous heatmaps); see [Cookie consent](https://varly.ai/help/consent). When Varly does nothing at all before consent on your site, the snippet is marked so that cookie banners with automatic blocking, such as Cookiebot and Complianz, don't block it; blocking it would only cause flicker. If your Varly settings let it do something before consent (no consent needed, or an option for visitors without consent), the banner keeps blocking it as before.

= Which cookie banners work? =

Cookiebot, CookieScript, OneTrust, Usercentrics and TrustArc directly, and every banner that sends Google Consent Mode.

For banners that are WordPress plugins, this plugin reads the visitor's stored choice itself and passes it on to Varly. A returning visitor is then recognized right away, without waiting for the banner's script, and Varly's cookies are removed when a visitor declines:

* **Complianz**: the category Statistics. Nothing to switch on.
* **CookieYes**: the category Analytics. Nothing to switch on.
* **Borlabs Cookie**: add a service with the ID `varly` in Borlabs Cookie; visitors who accept that service are measured.
* **WP Consent API**: any banner that works with the WP Consent API plugin, the category Statistics.

In Varly, leave Settings → Tracking & privacy → Consent banner on Detect automatically. If you picked Google Consent Mode there, Varly only follows Consent Mode: switch on Consent Mode in your banner as well, or change the setting to Detect automatically.

= I use a caching or speed plugin =

The plugin tells WP Rocket, LiteSpeed Cache, W3 Total Cache, Autoptimize, SiteGround Speed Optimizer, Perfmatters, FlyingPress, Hummingbird, WP-Optimize, Breeze, NitroPack, WP Fastest Cache, Jetpack Boost and Cloudflare Rocket Loader to leave the snippet alone: it adds attributes to the script tag that these plugins read (`data-cfasync="false"`, `data-no-optimize`, `data-no-defer`, `data-noptimize`, `data-no-minify`, `data-no-delay-js`, `nitro-exclude`, `nowprocket`, `data-jetpack-boost="ignore"`) and adds Varly to their exclusion lists through their own filters. Clear the cache once after connecting. If you use another speed plugin, exclude scripts from `cdn.varly.ai` from options like Delay JavaScript and Combine JavaScript.

= Why isn't there a separate anti-flicker script? =

The snippet loads at the top of the page and prevents flicker itself: until a test's change is made, it hides only the parts of the page that test changes, for a moment at most, never the whole page. A separate script that hides the whole page would slow every page down.

= What happens on the cart and checkout? =

From version 1.4.0 the plugin adds the snippet to the cart and the checkout too, whatever their address, so you can run A/B tests, recordings, heatmaps and surveys there. You decide what runs on these pages, and you are responsible for it.

Varly is careful there by default. What visitors type in your site's fields, such as their name, address or email, is never recorded or sent, on any page. On the checkout, session recordings also hide all text on the page, such as a name or address shown back to the visitor. Payment fields from your payment provider sit in a frame of that provider, and Varly never records frames. Forms with card fields are not measured at all.

To leave the checkout out, go to Settings → Varly and tick "Leave the checkout out". The snippet is then not added to the checkout at all. Your cart and the order confirmation page keep it, and orders still reach Varly from your server. On the checkout, a small script of the plugin hands the visit over with the order either way; see the next question.

Is your payment form on your own checkout page, for example with card fields of your payment provider? Then PCI DSS, the card industry's security standard, asks you to keep a list of every script on that page and check it for changes. Add the Varly snippet to that list, or leave the checkout out.

= Are orders of visitors who declined cookies linked to a visit? =

No. With a cookie banner the plugin can read (Complianz, CookieYes, Borlabs Cookie or one that works through the WP Consent API), an order is linked to the visit only when the visitor's stored choice is yes, also when they change their choice on the checkout itself.

The one exception is privacy mode, a setting of your site in Varly (off by default). With privacy mode, visitors who haven't accepted cookies take part in your A/B tests anonymously, with a random ID in the browser's local storage and no cookie. On the checkout, the plugin puts that ID in the checkout form itself, so the order counts in the test. It sets no cookie for this, and never does it when the browser sends Do Not Track or Global Privacy Control. Varly only keeps the ID when privacy mode is on. See [Cookie consent](https://varly.ai/help/consent).

= Orders don't show up in Varly =

An order is sent once it is paid (status Processing or Completed, or another status your shop counts as paid). Orders that are not paid yet, such as Pending payment or On hold, are not sent on their own; they only appear, with their status, in the daily order list. WordPress runs background tasks when someone visits your site, so an order can take a minute or two. Settings → Varly shows the last order sent or the last error, and each order that failed has a note from Varly.

= How do I keep Safari visitors in the same test version? =

Safari deletes cookies and storage written by scripts after 7 days. A visitor who comes back later is a new visitor to Varly and can see the other version of a running test. From version 1.3.0 your own site can keep a copy of Varly's visitor ID in a cookie it sets itself, `_varly_keep` (one year). Cookies set by a site's own server are not deleted after 7 days.

It is off until you turn it on: in Varly, open Settings → A/B testing and tick "Recognize returning Safari visitors for longer than 7 days". It sets one more cookie after consent, so add `_varly_keep` to your cookie list first. The copy is only made for visitors who accepted cookies, and removed when they decline. The Varly snippet asks your site for it only in Safari and only while the copy is missing, at an address of its own (`/wp-json/varly/v1/keep`) that is never served from a page cache. Settings → Varly in WordPress shows whether it is on.

= What does "hide before the page is drawn" do? =

It is a choice in Varly, under Settings → A/B testing, and off by default. Normally Varly loads beside your page and hides the parts a test changes once it is there. On a slow connection it can arrive after the page is drawn, and the visitor sees the original for a moment. With this choice, the plugin puts a short list and a small script in the page head: the parts that a running test changes stay invisible from the first moment, only on the pages where the test runs, until Varly has loaded. At most 1.5 seconds, also when Varly never loads. The rest of the page shows as fast as before. When the list changes, the plugin empties your page cache.

= What happens when I delete the plugin? =

It removes its settings, its cached status, its background tasks and the Varly fields it saved with orders, and Varly stops the order API key. Your orders stay as they are. Your data in Varly stays in your Varly account. Deactivating the plugin also removes its background tasks.

== External services ==

This plugin connects your site to Varly (https://varly.ai), the service it is made for. It sends data to Varly only as described here.

* **The Varly snippet** loads in your visitors' browsers from https://cdn.varly.ai on every page, including the cart and checkout unless you leave the checkout out (see the FAQ). In the browser, it waits for the visitor's consent in your cookie banner, as set in your Varly account, and then sends Varly what visitors do on your site: page views, clicks, scroll depth, session recordings (with text masking; never what visitors type in your site's fields), survey answers, A/B test views and, with WooCommerce, add-to-cart events. Without consent it sends nothing, unless you turned on an option for visitors without consent in Varly.
* **Connecting** (when an administrator clicks Connect to Varly): the browser opens https://varly.ai with your site's address and name, whether WooCommerce is active, and the plugin version. Your server then sends a one-time code and, with WooCommerce, the address of your order received page to https://varly.ai/api/wordpress/connect and receives your site key and, if you chose to, an order API key.
* **Status** (once a day in the background, and when an administrator opens Settings → Varly, at most every two minutes): your server asks https://varly.ai/api/wordpress/status whether Varly receives visits for your site key, whether the snippet waits for consent, on which domain the snippet sets its cookies, and whether the order API key works. It sends along the address on your site that can keep the visitor ID for Safari (see the FAQ), and hears whether you turned that on in Varly.
* **The list of parts to hide** (every five minutes in the background, while connected): your server asks https://cdn.varly.ai/p/ for the parts of your pages that running A/B tests change. The answer is empty unless you chose "hide before the page is drawn" in Varly. Nothing about your site or visitors is sent, only your site key.
* **Disconnecting** (when an administrator clicks Disconnect, and when the plugin is deleted): your server asks https://varly.ai/api/wordpress/disconnect to stop the order API key. Never from a copy of your site, such as a staging site: your live shop still uses that key.
* **Orders** (WooCommerce, when an order is paid; after that, for an order that was sent, when it is refunded, canceled, edited, moved to the trash or deleted, when a refund is deleted, or when a later payment fails): your server sends https://varly.ai/api/orders the order number, total, currency, number of items, the order time, where the order was made (web shop, admin, point of sale or subscription renewal), whether it was canceled or refunded, and the visitor and session ID of the visit, if the visitor accepted cookies. With privacy mode on in Varly, it sends the anonymous ID from the checkout form instead (see the FAQ). An order that is never paid is not sent this way. No names, addresses, email addresses, products or payment details.
* **Order list** (WooCommerce, once a day in the background, and when an administrator clicks Send order list to Varly now): your server sends https://varly.ai/api/orders the orders of the last 90 days, the first time, and after that the orders that changed. The list holds all orders, paid or not, except checkouts that were never finished: per order the number, time, total, tax, shipping, refunded amount, currency, status (paid, unpaid, canceled or refunded) and where it was made. Varly compares this with the orders it received and shows where its revenue differs from your shop. No names, addresses, email addresses, products or payment details. A copy of your site on another address than the one you connected, such as a staging site, sends no orders and no order list.

Varly is provided by Joba Holding B.V. in the Netherlands, with data stored in the EU. [Privacy policy](https://varly.ai/legal/privacy), [data processing agreement](https://varly.ai/legal/dpa), [subprocessors](https://varly.ai/legal/subprocessors).

== Screenshots ==

1. Settings → Varly before connecting: one button.
2. Connect to Varly: pick the site in Varly.
3. Settings → Varly after connecting: whether visits and orders arrive.

== Changelog ==

= 1.4.1 =
* Settings → Varly now says so when your site has no cookie banner the plugin can find: Varly only measures visitors who accept cookies, so without a banner nothing is measured.

= 1.4.0 =
* Changed: the snippet now also runs on the cart and checkout, so you can test, record and survey there. What visitors type in your site's fields is never recorded or sent, checkout recordings hide all text, and payment fields are never recorded.
* New: "Leave the checkout out" under Settings → Varly. With it on, the snippet is not added to the checkout; your cart and the order confirmation page keep it.
* The add-to-cart events and order linking now also work from the cart page.

= 1.3.1 =
* The readme now says the same everywhere about which orders are sent, when, and with which fields.
* Fixed: on a shop in more than one language with TranslatePress (or another plugin that puts the language in the address), orders placed on the pages of another language were not sent to Varly.
* Fixed: a refund that is deleted again, an order edited after payment (an item added or removed) and an order paid into a status of another plugin now update the order in Varly. So does an order deleted for good outside WooCommerce.
* Fixed: after Connect to Varly with another site, a refund or status change of an order sent to the old site no longer arrives in the new site as a new order. Settings → Varly no longer shows the old site's last order, and the new site gets its order list right away.
* Fixed: with Complianz, CookieYes, Borlabs Cookie or the WP Consent API, an order is linked to the visit only when the visitor's stored choice is yes, also when they say no on the checkout itself.
* Fixed: Disconnect on a staging copy of your shop no longer stops the order API key that your live shop uses.
* Changed: deleting the plugin also stops its order API key in Varly, and deactivating it removes its background tasks.

= 1.3.0 =
* New: with "Hide only the parts a test changes, before the page is drawn" chosen in Varly (Settings → A/B testing, off by default), the plugin puts a short list and a small script in the page head. The parts of a page that a running A/B test changes then stay invisible from the first moment until Varly has loaded, for at most 1.5 seconds. Never the whole page, unless you choose that in Varly.
* New: returning visitors in Safari can be recognized for longer than 7 days. Turn it on in Varly (Settings → A/B testing; off by default). Your site then keeps a copy of Varly's visitor ID in a cookie it sets itself (`_varly_keep`, one year), only for visitors who accepted cookies.
* The cookie list for the WP Consent API also names `_varly_keep`.

= 1.2.1 =
* Fixed: a copy of your site on another address, such as a staging site, no longer sends its orders or its order list to Varly. Settings → Varly says so on the copy. Did your shop move to a new address? Click Connect to Varly again.
* Fixed: an order moved to the trash or deleted no longer counts as an order in Varly, and the revenue check sees orders in the trash.
* Fixed: orders made by hand in the WordPress admin, by a point of sale or as a subscription renewal are sent as such, so Varly counts only web shop orders as conversions.
* Fixed: a survey on the order received page now also works when that page has another address than /checkout/order-received: Connect to Varly tells Varly the address your shop uses. Click Connect to Varly again once to switch it on.
* Fixed: when sending the daily order list fails, the next list also holds the changes of the days that failed.
* Fixed: the older banner of CookieYes (before version 3) is read too.
* Changed: once a day the plugin asks Varly whether the snippet waits for consent on your site, and empties the page cache when that changed.

= 1.2.0 =
* New: revenue check. Once a day the plugin sends your order list (number, time, amounts and status per order) so Varly can compare its revenue with your shop and name the cause of every difference. Settings → Varly shows when the list was last sent, with Send order list to Varly now.
* New: the plugin reads the visitor's choice from Complianz, CookieYes and Borlabs Cookie itself, also without Google Consent Mode. A returning visitor is recognized right away, and Varly's cookies are removed when a visitor declines.
* New: with privacy mode on in Varly, orders of visitors who haven't accepted cookies count in your A/B tests. Their anonymous ID travels in the checkout form, without a cookie, and never with Do Not Track or Global Privacy Control.
* New: the order received page has a place for a Varly survey (`#varly-survey-thank-you`) and passes the order total and number of items to survey rules. Nothing is sent by this.
* Fixed: when a visitor accepts cookies and goes straight to the checkout, the order is linked to the visit.
* Fixed: an order made by copying an earlier order, such as a subscription renewal, is no longer linked to the visit of the first order.
* Fixed: when the payment of an order fails after the order was sent, it no longer counts as an order in Varly.
* More speed plugins leave the snippet alone: FlyingPress, Breeze, NitroPack, and Delay JavaScript in WP-Optimize.
* The cookie list for the WP Consent API also names the visit cookie `_varly_s`.

= 1.1.0 =
* New: Connect to Varly. Pick your site in Varly instead of copying keys.
* New: the settings page shows whether Varly receives visits and orders, with Check again.
* New: works on any WordPress site, with or without WooCommerce.
* New: add-to-cart events for A/B test goals and funnels (WooCommerce).
* New: option to leave out visits by logged-in administrators and shop managers.
* New: WP Consent API support.
* New: more caching and speed plugins leave the snippet alone: W3 Total Cache, SiteGround Speed Optimizer, Perfmatters, Hummingbird, WP-Optimize, WP Fastest Cache.
* Changed: the snippet is no longer added to the cart and checkout, also when they have another address.
* Changed: an order that can't be sent is tried again automatically, up to 5 times.
* Changed: deleting the plugin also removes the Varly fields on orders and pending background tasks.
* Changed: Disconnect also stops the order API key in Varly.
* Cookie banners with automatic blocking (Cookiebot, Complianz) leave the snippet alone only when Varly does nothing before consent on your site; otherwise they keep blocking it, as with 1.0.

= 1.0.1 =
* After a visitor declines or withdraws cookie consent, new orders are no longer linked to their earlier visit.
* Tested with the block checkout and the classic checkout.
* Caching and speed plugins (WP Rocket, LiteSpeed Cache, Autoptimize, Cloudflare Rocket Loader, Jetpack Boost) no longer delay or combine the Varly snippet.

= 1.0.0 =
* First version.

== Upgrade Notice ==

= 1.4.1 =
Settings → Varly now tells you when it finds no cookie banner on your site, the most common reason Varly measures nothing.

= 1.4.0 =
Varly now also runs on your cart and checkout, with what visitors type always hidden. Want to keep the checkout out? Tick "Leave the checkout out" under Settings → Varly.

= 1.3.1 =
Orders placed in another language of a multilingual shop reach Varly again, and refunds deleted again, orders edited after payment and connecting another site no longer leave wrong revenue in Varly.

= 1.3.0 =
Two optional settings in Varly, both off until you turn them on: hide the parts a test changes before the page is drawn, and keep Safari visitors in the same version of an A/B test for longer than 7 days (new cookie `_varly_keep`: add it to your cookie list first).

= 1.2.1 =
A staging copy of your shop no longer sends orders to Varly, orders in the trash stop counting, and admin, point-of-sale and renewal orders are told apart from web shop orders.

= 1.2.0 =
Works with Complianz and CookieYes without Google Consent Mode, links orders to visits more reliably, counts orders of visitors in privacy mode, and lets Varly compare its revenue with your shop’s own order list.

= 1.1.0 =
Connect to Varly in one click, see whether visits and orders arrive, and use the plugin on any WordPress site.
