=== OpenHag ===
Contributors: junoix
Tags: woocommerce, make an offer, negotiation, haggle, best offer
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 2.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Open to haggle. Add a Make an offer button: shoppers agree a price in a quick chat, by text or voice. You set how low it may go.

== Description ==

OpenHag adds a "Make an offer" button to your product pages, and on paid plans your cart page too. Shoppers who like a product but not the price can ask for a better one, by typing or just talking. They agree a price you are happy with, and it goes straight into their cart.

* **More sales.** Win shoppers who would have left over price.
* **Your lowest price is never crossed**, however a shopper asks, and shoppers never see it.
* **Rules at every level:** the whole store, categories, single products and each size or option.
* **A safety cap:** never more than a set % off, whatever any rule says.
* **Whole-cart offers** on the cart page (Starter plan and up), with each product's lowest price still respected.
* **Text or voice:** shoppers can type, or talk hands-free on Growth and Scale.
* **Multilingual and multi-currency:** English, Hindi and Hinglish today, with prices in rupees, dollars, euros, pounds or yen. More languages are on the way.
* **Test mode:** only store managers see the button until you are ready.

= How rules are chosen =

For each product, the most specific rule wins:

1. A lowest price set on the variation (size or option).
2. The product's own rule (Negotiation tab), or "off".
3. A category rule. Sub-categories use their parent's rule unless they have their own. If a product is in several categories with rules, the strictest one applies, and "off" in any of them turns negotiation off.
4. The store-wide rule.

The safety cap, sale-item setting, minimum stock and "who can negotiate" always apply. The settings page previews the rule and lowest price for each product.

= Haggling has a natural end =

Chats are short. After a while the price stops moving, so stalling never earns a better deal, and the shopper can still take the standing price. Voice chats can carry on by typing. A visitor can start only a few chats per product each hour.

= Plans =

Chats run on the OpenHag service, so each plan's limits (chats a month, voice and the cart page) are applied by the service. Every store starts on the Free plan, and the plugin shows where you stand (WooCommerce → OpenHag).

* **Free:** 30 chats a month, product pages, typed chat.
* **Starter ($19 a month):** 300 chats a month, product pages, cart page or both.
* **Growth ($49 a month):** 800 chats a month, including 200 voice chats.
* **Scale ($149 a month):** 3,000 chats a month, including 750 voice chats.

A chat counts when the shopper sends their first message; opening the chat is free. Counts reset on the 1st of each month (UTC). When a month's chats are used up, the service hides the button until the next month, so there is never a surprise bill. Plans and prices: https://openhag.vercel.app/pricing

The chat window shows "Powered by OpenHag" only if you tick that option on the settings page. It is off by default.

== External services ==

OpenHag needs the OpenHag service to run the chat and the voice. Nothing is sent until you click "Connect to OpenHag" on the settings page.

* **When you connect:** your browser goes to the OpenHag website with your site address, the address of the OpenHag settings page and a one-time code, so you can sign in to your OpenHag account (or create a free one) and approve this site. Back on your site, the plugin sends the approval, your site address and a second one-time code to the service, which reads that code back from your site to confirm you control it. Your OpenHag account details are entered on the OpenHag website, never in WordPress.
* **When a shopper views a product or cart page with the button:** their browser loads the chat window from the service, sending your site address and the kind of page (product or cart). The service sends an empty script instead when your plan cannot run a chat there.
* **When a shopper opens the chat:** the product name, its price, the quantity and your pricing rule for that product (or for the items in the cart) are sent to the service. The rule is sealed so that only the service can read it; shoppers never see it.
* **While they chat:** the shopper's messages, and their voice recordings if they use the microphone, are sent to the service. Replies and speech are produced with OpenAI's API, which receives the messages, the recordings and the reply text, but never your lowest prices.
* **When a deal is agreed:** your site checks the deal with the service before it creates the coupon.
* **Your plan:** when you open the settings page, your site asks the service for its plan and how many chats it used this month, authenticated with your store's key.
* **Plans and billing:** the "Manage plan on OpenHag" link opens your OpenHag dashboard in a new tab, where you choose, pay for, change or cancel a plan. Payments are taken by Stripe on the OpenHag website; the plugin sends nothing for this.

The plugin sends no names, email addresses, postal addresses, order details or payment details. The service sees the shopper's IP address, which it uses only for rate limits. It keeps a short log of offers, deals and refused requests for fraud checks; the log never holds the shopper's words or your lowest prices.

* OpenHag service: https://openhag.vercel.app
* OpenHag terms of service: https://openhag.vercel.app/terms
* OpenHag privacy policy: https://openhag.vercel.app/privacy
* OpenAI terms of use: https://openai.com/policies/terms-of-use/
* OpenAI privacy policy: https://openai.com/policies/privacy-policy/
* Stripe services agreement: https://stripe.com/legal/ssa
* Stripe privacy policy: https://stripe.com/privacy

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. Go to WooCommerce → OpenHag and click "Connect to OpenHag". Sign in to your OpenHag account, or create a free one, and approve your site. You come straight back, connected.
3. Set the store-wide rule and the safety cap. Add category or product rules if you need them.
4. Tick "Price chat: On". With test mode on, only you (logged in as a store manager) see it.
5. Try it on a product page. When you are happy, untick test mode.

Step-by-step guides: https://openhag.vercel.app/docs

== Frequently Asked Questions ==

= Do I need an OpenHag account? =

Yes, a free one. It is where you choose and manage your plan, for this site and any others you connect. Each website has its own plan. There is no licence key to copy: connecting links the site to your account.

= Who runs OpenHag? =

OpenHag is run by Junoix Labs. For help, post in this plugin's support forum or email info@junoix.com.

= Can the chat give away a price I did not allow? =

No. Every price comes from your rules, and every reply is checked before the shopper sees it. Your lowest price is never crossed.

= Will shoppers know it is not a person? =

Yes. The chat tells shoppers it is an assistant and that your store sets the prices. It never invents urgency or stock levels.

= Does it work with page caching? =

Yes. There is no need to exclude product pages from your cache.

= Does it work with the Cart block? =

Yes. On the cart page the button sits under "Proceed to checkout", in both the classic cart and the Cart block.

= What does the shopper get? =

A coupon for the agreed price, for the agreed quantity, valid once and for the time you set. It cannot be combined with other coupons.

= Can I turn it off for some products? =

Yes. Select them in the Products list and choose "Negotiation: turn off" from Bulk actions, or set "off" on a whole category.

== Screenshots ==

1. The "Make an offer" button under Add to cart.
2. Haggling in the chat, typed or spoken.
3. A price agreed: one tap adds it to the cart.

== Changelog ==

= 2.0.2 =
* "Powered by OpenHag" in the chat window is now off unless you tick it on the settings page.
* Where the button can appear for your plan is decided by the OpenHag service; the plugin no longer checks the plan itself.
* Data from the OpenHag service is cleaned before it is stored, and the connect and "Refresh plan" links are protected with WordPress nonces.

= 2.0.1 =
* The plan box shows scheduled changes, for example "Scale until 17 January 2027, then Growth", and cancellations, in the same words as your OpenHag dashboard.

= 2.0.0 =
* Connect with your OpenHag account: click "Connect to OpenHag", sign in or create a free account, approve the site and you come straight back. No key to copy.
* Plans and billing move to your OpenHag dashboard: see every plan (monthly or yearly), pay, change plan, download invoices or cancel there. The settings page shows your plan, this month's use and one "Manage plan on OpenHag" link.
* Stores connected with an earlier version keep working; click "Link to my OpenHag account" once to manage their plan.

= 1.2.0 =
* Upgrade from the settings page: choose a plan and pay on Stripe's secure checkout page.
* The settings page shows when your plan renews or ends.

= 1.1.0 =
* Plans: Free (30 chats a month, product pages), Starter, Growth and Scale. The settings page shows your plan and this month's use.
* The cart-page option needs Starter or above; on Free the button stays on product pages.
* The button stops loading once the month's chats are used up.

= 1.0.0 =
* New name: OpenHag. Settings, rules and the store connection carry over from the pilot version.
* Chats now have a natural end, and the price stops moving near it.
* The button uses OpenHag's deep orange and turns black on hover.
* Declares compatibility with the Cart and Checkout blocks.

= 0.2.0 =
* New setting "Show the button on": product pages, the cart page, or both.
* Cart page: shoppers agree one price for the whole cart. Each product's lowest price still applies.
* The button matches the size of the theme's own buttons and gently animates once it appears.

= 0.1.1 =
* Shorter product names in the chat.
* Faster chat opening.

= 0.1.0 =
* Pilot release.

== Upgrade Notice ==

= 2.0.2 =
"Powered by OpenHag" is now off unless you choose to show it, plus security hardening.

= 2.0.1 =
Shows scheduled plan changes and cancellations on the settings page.

= 2.0.0 =
Plans and billing now live in your OpenHag account. After updating, click "Link to my OpenHag account" once.

= 1.2.0 =
Adds paid plans and upgrades from the settings page.

= 1.1.0 =
Adds plans and this month's use on the settings page.

= 1.0.0 =
The pilot plugin is now OpenHag. Your settings and rules carry over.
