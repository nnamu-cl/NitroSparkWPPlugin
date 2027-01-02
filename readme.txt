=== NitroSpark ===
Contributors: namusanga
Tags: seo, ai, content, automation, woocommerce
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Rank higher in Google and AI search on autopilot. NitroSpark AI writes SEO content, adds internal links and publishes it to your site.

== Description ==

**Do the work of a content agency without hiring one.** NitroSpark AI researches topics for your niche, writes SEO-optimised articles with images, links them into the rest of your site and publishes them to WordPress on the schedule you choose. Set it up once and your site keeps growing while you get on with running your business.

This plugin is the bridge between your WordPress or WooCommerce site and your [NitroSpark AI](https://nitrospark.ai/) account. Install it, click **Connect**, and NitroSpark can publish straight to your site with no copy-pasting.

= How it works =

1. **Connect** your site from the NitroSpark menu in your WordPress dashboard. It takes about a minute.
2. **Plan** your content in NitroSpark: pick your topics and keywords, train it on your brand voice and set a publishing schedule.
3. **Grow** on autopilot. Articles, images and internal links arrive on your site live or as drafts for you to approve.

= What the plugin does on your site =

* **Publishes content automatically:** blog posts and pages arrive from NitroSpark and go live straight away, or wait as drafts for your sign-off.
* **AutoGrowth scheduling:** fresh articles appear daily, weekly or on the exact days and times you set, without you logging in.
* **Internal Link Injector:** NitroSpark finds linking opportunities across your existing posts and adds relevant internal links, helping visitors and search engines explore your site.
* **Image delivery:** AI-generated and royalty-free images go straight into your Media Library, ready to use.
* **WooCommerce product insights:** NitroSpark reads your product catalogue so it can write content that sells what you actually stock.
* **Elementor friendly:** published content works with Elementor-built themes and layouts.
* **Visitor activity:** see which articles people open, how long they read, what they click and where they came from, so NitroSpark can measure and improve your content. No cookies. Single page views and clicks are sent to NitroSpark, then deleted from your site.
* **Shop sales:** NitroSpark reads WooCommerce revenue, order counts and top products, and which pages and sources lead to orders, without any customer details.

Visitor activity and sales are on when you connect, unless you switch them off. Press **Customize** on the approval screen, or use the switches in the NitroSpark menu at any time. On sites that were connected before version 1.3.0, the new parts start by themselves 7 days after you were told. See **External services** below.

= Also in your NitroSpark account =

* E-E-A-T-focused, human-sounding content trained on your own knowledge base, FAQs and tone of voice
* Custom rules for every site, plus multi-site control from one dashboard
* Social media posts for Facebook, Instagram, LinkedIn and X, and email campaigns repurposed from your articles
* Organic position tracking for your keywords
* High-authority backlinks on eligible plans

See [plans and pricing](https://nitrospark.ai/pricing/).

= Built to be safe =

Connecting creates a dedicated "NitroSpark" user with a limited **NitroSpark Publisher** role that can only write posts and upload media. It cannot touch plugins, themes, users or settings, and it cannot log in. NitroSpark does all its work as this user. Your visitors see your own name on new articles, or the author you choose. The plugin never shares your WordPress password, and you can disconnect at any time.

= Requirements =

* A [NitroSpark AI](https://nitrospark.ai/) account
* WooCommerce (optional, for product insights)
* Elementor (optional)

== External services ==

This plugin connects to the NitroSpark AI platform, a third-party service operated by NitroSpark. The platform is required for every feature: content generation, scheduling and AI processing happen on NitroSpark's servers, not on your site.

The plugin sends nothing to NitroSpark until a site administrator connects the site.

* **When you click Connect:** your browser is sent to the NitroSpark app (`app.nitrospark.ai/wordpress-connect`) with your site URL, site name, the plugin's callback URL, a one-time state token and whether each data choice below starts on or off (on, unless you switched it off before). That screen lists what NitroSpark will be able to do. After you approve it, NitroSpark sends a site-specific secret key and your choices back to your site, which the plugin stores.
* **When you connect from the NitroSpark app instead:** NitroSpark sends that key to your site, signed in with an administrator's application password you gave it, along with your data choices. You can revoke that password in your WordPress profile.
* **When the NitroSpark admin page loads (once connected):** the page requests your NitroSpark account details and content library from the NitroSpark app (`app.nitrospark.ai`), authenticated with the stored key.
* **While connected:** the NitroSpark platform calls this plugin's REST endpoints (authenticated with the stored key) to read, publish and update posts, upload media to your library, read categories and pages, and, if WooCommerce is active, read your products and product categories. New articles and their images get the WordPress user who connected the site as their author, or the author you choose in the NitroSpark menu.

* **While connected, twice a day:** your site sends its data settings, its plugin version, its time zone, whether it has a shop and, if they are switched on, its visitor events to NitroSpark (`backendserver.nitrospark.ai/site-events/receive`). The request is signed with the stored key. The key itself is not sent. The next section lists what the events contain.

= Visitor activity and sales: on unless you switch them off =

Nothing below is collected or shared until a site administrator connects the site. From then on, all four choices are on unless you switch them off (the two sales choices only if you have a shop, also one you add later). NitroSpark uses this data to measure and improve your content.

**Sites that were connected before version 1.3.0.** Choices 2 and 4 are new or used to start off. They are not switched on by the update itself. First you are told, by a notice in your WordPress dashboard or by an email from NitroSpark. The notice says what is collected, where it goes and the day it starts, and has a button that switches it off. **Unless you switch it off, it starts by itself 7 days after you were told.** This also applies to choices 1 and 3 if an older version left them off without asking you. Anything you switched off yourself stays off.

**Changing your mind.** An administrator can change each choice at any time on the NitroSpark admin page or over the WordPress REST API. If you switch something off in the NitroSpark app or with the link in an email, your site does it the next time it contacts NitroSpark, normally within 12 hours, and NitroSpark stops using the data at once. NitroSpark's own key can never switch anything on.

**New features.** Each of the two groups (visitor activity, sales) has a switch for later features of the same kind. While it is on, such a feature starts 7 days after you were told. While it is off, it stays off until you switch it on. Anything outside these two groups needs a new choice.

**1. Count article views.** A small script on your public pages sends requests to **your own site** (`/wp-json/nitrospark/v1/insights/hit`). On its own, without choice 2, your site stores for each page view: date and time, page address without its query string, post ID, the domain the visitor came from, `utm_source`, `utm_medium` and `utm_campaign`, device type, a country code if your host, CDN or WooCommerce already knows it, and a code that tells visitors apart within one day. NitroSpark can read totals only. Single page views are deleted after 30 days (you can change this).

**2. Record visitor events.** Replaces the totals of choice 1. Your site stores these events and **sends them to NitroSpark**:

* Page opened: time, page address without its query string, post ID and type, the domain the visitor came from (the page, if it was on your own site), `utm_source`, `utm_medium` and `utm_campaign`, the advertising platform if the visitor came from an ad (never the click ID), device type, browser and operating system by name, language, time zone, size class of the window, a country code if already known, and a **shortened IP address** (the last part is removed).
* Page left: how long it was visible and how far it was scrolled.
* Link clicked: the address it leads to, without its query string.
* With a shop, if choice 3 is on: product added to the basket, and order placed with its total, currency, product IDs and quantities. Never names, emails, addresses or order numbers.
* A random visit number, so the order of pages within one visit is known. A new visit, after 30 minutes without activity, gets a new number. To recognise the next page of a visit, your site keeps a code made from the shortened IP address, the browser and a secret that changes every day. That code is deleted after the visit and is never sent.
* If you counted article views before: the daily totals your site already has, once.

No cookies are set and nothing is saved in the visitor's browser. Full IP addresses, browser identification strings, names, emails and accounts are never stored or sent.

Not recorded: visitors who send Do Not Track or Global Privacy Control, visitors who press the button of the `[nitrospark_visitor_choice]` shortcode (for the rest of that day), signed-in editors and administrators, and known bots.

How long it stays: your site deletes each event as soon as NitroSpark confirms that it was stored, normally within 12 hours. If NitroSpark cannot be reached, events wait on your site, up to 100,000 events or 30 MB, and then the oldest are deleted. NitroSpark turns the shortened IP address into a country, region and city when the event arrives and does not store the address. It deletes single events after 30 days and keeps totals per day for 2 years. When you remove the site from your NitroSpark account, NitroSpark deletes both, normally within two days. Deleting only the plugin stops the sending, but does not remove the site from your account.

**3. Share shop sales totals (WooCommerce).** NitroSpark can read revenue, refunds, tax, shipping, order counts, items sold, and top products and categories. Never customer names, emails, addresses, order numbers or order notes.

**4. Link orders to visits.** Needs choices 1 and 3. Your site stores the order number with the page, referring domain and UTM tags that visit started with. NitroSpark receives totals per page, referring domain and UTM source. With choice 2, the order event also carries the visit number.

Deleting the plugin deletes all of this data from your site. You are responsible for the privacy rules that apply to your site. WordPress shows a text you can use under **Settings > Privacy > Policy Guide**, with the shortcode that lets visitors object.

= Disconnecting and policies =

Deleting the plugin removes the stored key and the NitroSpark user; that user's posts are reassigned to the administrator who connected the site, or to another administrator if that one can no longer write posts. Articles that show another author keep it. You can also revoke the connection from your NitroSpark account, after which the key stops working.

* NitroSpark AI Terms of Service: https://nitrospark.ai/terms-and-conditions/
* NitroSpark AI Privacy Policy: https://nitrospark.ai/privacy-policy/

== Installation ==

1. In your WordPress dashboard go to **Plugins → Add New**, search for **NitroSpark**, then click **Install Now** and **Activate**.
2. Open the new **NitroSpark** menu and click **Connect NitroSpark account**.
3. Sign in to NitroSpark (or create an account), check what it will be able to do and press **Allow and connect**.
4. That's it. Manage your content, schedule and AutoGrowth settings from your [NitroSpark dashboard](https://nitrospark.ai/).

== Frequently Asked Questions ==

= Do I need a NitroSpark AI account? =

Yes. The plugin connects your site to the NitroSpark AI platform, where your content is created and scheduled. See [plans and pricing](https://nitrospark.ai/pricing/).

= Can I review content before it goes live? =

Yes. Choose whether NitroSpark publishes straight to live or sends everything to drafts so you can edit and approve it first.

= Does this plugin require WooCommerce? =

No. Publishing, internal linking, images and AutoGrowth all work on any WordPress site. WooCommerce is only needed for product insights.

= Does NitroSpark work with Elementor? =

Yes. Published content is compatible with Elementor themes and layouts.

= Where is the content generated? =

On NitroSpark's servers, so it adds no AI processing load to your hosting.

= Whose name is on the articles? =

The name of the user who connected the site. To change it, open the NitroSpark menu and pick another user who can write posts, or NitroSpark, under **Author of new articles**. Articles that already exist keep their author. If that user is deleted or can no longer write posts, new articles show NitroSpark until you pick someone else.

As with any article in WordPress, the author's name and author page are public, and WordPress can email the author about new comments. The address of the author page can contain their username.

= Is my site safe? What can NitroSpark access? =

Every request made with your site's secret NitroSpark key runs as a dedicated "NitroSpark" user, never as an administrator, whoever is shown as the author. Its role can create, edit and publish posts and upload media, with read-only access to WooCommerce products and categories. It cannot manage plugins, themes, users or settings, cannot post unfiltered HTML, and cannot sign in or use application passwords. The plugin never sends your WordPress username or password to NitroSpark. Only if you give the NitroSpark app an administrator's application password can it act as that administrator, until you revoke it.

= How do I turn visitor activity or sales on or off? =

Open the NitroSpark menu in your WordPress dashboard and use the switches under **What NitroSpark can read**. If you use a page cache, clear it once after a change.

= Does it use cookies, or follow people from visit to visit? =

No. Nothing is saved in the visitor's browser, and a person who comes back later looks like a new visitor. Within one visit, the pages are linked by a random number. Two people on the same network with the same browser can look like one visit.

= I updated from an older version. Does anything start without me? =

Yes, but not before you were told. Visitor events (and order links, if you have a shop) start 7 days after the notice in your dashboard, or after an email from NitroSpark, unless you switch them off. What you switched off yourself stays off.

= How do I disconnect? =

Revoke the site from your NitroSpark account, or deactivate and delete the plugin. Deleting the plugin removes the stored key and the NitroSpark user, and deletes all visitor and sales data the plugin stored.

= Where is the source code? =

The admin screen is a React app bundled with Vite. The compiled files ship in `assets/admin/dist/`, and the human-readable source code, including build instructions, is on GitHub: https://github.com/nnamu-cl/NitroSparkWPPlugin

To build it yourself, run `npm install && npm run build`, then `composer install --no-dev`.

= Where can I get help? =

Post in the [support forum](https://wordpress.org/support/plugin/nitrospark/), contact the team at [nitrospark.ai/contact-us](https://nitrospark.ai/contact-us/) or email info@nitrospark.ai.

== Changelog ==

= 1.3.0 =
* New: visitor events. Your site records page views, time on page, scroll depth, link clicks and shop events without cookies, sends them to NitroSpark twice a day and then deletes its own copy. External services lists every field.
* **Changed for sites that are already connected:** visitor events and order links start by themselves 7 days after you were told, by a notice in WordPress or an email, unless you switch them off. The same goes for article views and sales totals if an older version left them off without asking you. What you switched off stays off.
* New: the choices are in two groups, visitor activity and sales, each with one switch for later features of that kind.
* New: the `[nitrospark_visitor_choice]` shortcode tells visitors what is recorded and lets them object. Suggested text is in the WordPress privacy policy guide.

= 1.2.1 =
* Changed: article view counting and shop sales totals now start on for every newly connected site, however it is connected. Switch them off on the approval screen or in the NitroSpark menu.
* Sites that are already connected keep their current settings. What was off stays off.

= 1.2.0 =
* New: new articles and their images show the user who connected the site as the author, instead of NitroSpark. Choose another author, or NitroSpark, in the NitroSpark menu. Existing articles do not change.
* NitroSpark still works through its own restricted user. Only the author shown is different.
* Fixed: on phones, the NitroSpark page no longer runs off the right edge of the screen.

= 1.1.1 =
* Changed: article view counting and shop sales totals are now part of what you approve when you connect a site, on unless you switch them off there. Sites that are already connected keep their current settings.
* Changed: the connect request stays valid for 30 minutes instead of 10.

= 1.1.0 =
* New: optional article view counting, without cookies. Off until an administrator turns it on.
* New: optional WooCommerce sales totals for NitroSpark. Off until an administrator turns it on. No customer details leave your site.
* New: optional link between orders and the article that brought the buyer. Off until an administrator turns it on.
* New: administrators can connect the site and change these choices over the REST API with an application password.
* New: declares compatibility with WooCommerce High-Performance Order Storage (HPOS).

= 1.0.3 =
* Fix: sites connected before 1.0.1 no longer need to reconnect. The NitroSpark publisher account is created on the first authenticated request if it is missing.

= 1.0.2 =
* Tweak: the plugin author now shows as NitroSpark AI, linked to nitrospark.ai, on the Plugins screen.

= 1.0.1 =
* New: NitroSpark branding in the WordPress admin, with the brand colours, logo and a rocket menu icon.
* Improved: clearer plugin description, installation steps and FAQ.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.3.0 =
Adds visitor events, sent to NitroSpark without cookies. On connected sites they start 7 days after a notice in your dashboard unless you switch them off there. What you switched off stays off.

= 1.2.1 =
Nothing changes on sites that are already connected. New connections start with article views and shop sales totals on, unless you switch them off.

= 1.2.0 =
New articles now show the name of the user who connected the site, not NitroSpark. Existing articles do not change. Pick another author, or NitroSpark, in the NitroSpark menu.

= 1.1.1 =
Nothing changes on sites that are already connected. New connections approve article views and shop sales totals along with the rest.

= 1.1.0 =
Adds optional article view counting and shop sales totals. Both are off after updating and stay off until you turn them on. No need to reconnect.

= 1.0.3 =
Fixes publishing for sites connected before 1.0.1. No need to reconnect.
