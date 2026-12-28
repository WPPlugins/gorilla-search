=== Gorilla Search ===
Contributors: gorilladevops
Tags: search, typesense, live search, typo tolerance, site search
Requires at least: 6.9
Tested up to: 7.2
Stable tag: 1.0.1
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Visitors find what they look for, even when they misspell it: suggestions as they type, results in your own theme. Free key by email.

== Description ==

Visitors who search and find nothing leave. With Gorilla Search, "recipie" still finds the recipe, the best matches come first, and suggestions open under your theme's own search box while they type.

**Start free:** get a free key by email, paste it, and search is live within minutes, for up to 1,000 posts, pages and custom posts. Past 1,000, search never stops: Overview shows the numbers and lists the items left out.

= What your site gains =

* **Typing mistakes forgiven.** A search server finds the word a visitor meant and ranks the best match first.
* **Answers while they type.** Suggestions grouped by type, with "See all results" at the foot.
* **Fewer dead ends.** On a page not found, the search box is already filled with the words of the missing address.
* **You see what people look for.** Overview shows the searches of the last 7 days and those that found nothing.
* **Nothing to redesign.** Your theme draws the results page, and WordPress's own search takes over when the search server does not answer.

Titles and the excerpts you write yourself are searched at once. One switch in Settings, "Search inside the text of posts and pages", adds their full text.

= Gorilla Search Pro =

Every paid plan at gorillaplugins.com includes Gorilla Search Pro, which adds:

* WooCommerce product search: name, SKU, barcode, attributes and categories.
* Products in the suggestions, with image and price.
* WooCommerce's filters and sorting on the products found.
* Statistics for 12 months, updates and support.

== External services ==

Nothing is sent until you connect a search server on the setup screen. Requests go over HTTPS and, like every WordPress request, carry the WordPress version and your site's address. Every detail: [docs.gorillaplugins.com/search/privacy](https://docs.gorillaplugins.com/search/privacy/)

= Your search server =

A Typesense server answers the searches: the Gorilla Search service, Typesense Cloud or your own server.

* From your site, when you connect, within a minute of a change, when you rebuild and once a day: the title, excerpt, link, type, dates, featured image address and category and tag numbers of published posts, pages and the types you choose; their text only while you switch that on. Never drafts, private or password-protected content, users, customers or comments.
* From your visitors' browsers: the words typed in a search box and, on a page not found, the words of its address (without numbers, long codes or e-mail addresses). The server sees the visitor's IP address, also when a page opens the connection in advance.
* From your site, for the results page: the words searched.
* Gorilla Search service: [terms](https://gorillaplugins.com/terms/), [privacy](https://gorillaplugins.com/privacy/)
* Typesense Cloud: [terms](https://cloud.typesense.org/legal/terms), [privacy](https://cloud.typesense.org/legal/privacy)
* Your own server: under your own terms.

= The Gorilla Search service (search-control.gorillaplugins.com) =

Only with a Gorilla Search key. When you connect or change the key, when a new index is built or takes over, once a day, at most hourly while search fails, and when you disconnect or delete the plugin (repeated for up to 30 days until the service confirms): the key (with the earlier one when you replace it), your site's address, its number and token at the service, the edition, the versions of the plugin, WordPress and WooCommerce, the index's field names and number of items, at a switch the new index's name and the name search uses for it, whether the old one may be deleted, and a fingerprint of its write key. [Terms](https://gorillaplugins.com/terms/), [privacy](https://gorillaplugins.com/privacy/)

= WordPress.org =

Only when you press **Connect and install** or **Install and activate Action Scheduler**: WordPress's own installer fetches the free [Action Scheduler](https://wordpress.org/plugins/action-scheduler/) plugin.

== Installation ==

1. In your WordPress admin, open Plugins > Add Plugin, search for "Gorilla Search", then install and activate it.
2. The setup screen opens (later: Settings > Search, or WooCommerce > Search on a shop). Click **Get a free key**, paste the key from your e-mail and press **Connect and install**, which also installs the free Action Scheduler plugin from WordPress.org (a WooCommerce shop already has it: its button reads **Connect and start**). Or choose Typesense Cloud or your own Typesense server.
3. Gorilla Search builds the search index. Your site keeps WordPress's own search until the index is complete.

== Frequently Asked Questions ==

= Is it really free, and what are the limits? =

Yes: no locked features and no trial. A free key holds up to 1,000 published posts, pages and custom posts for one site; past that, the oldest are left out: visitors can find them only on the results page, and only when nothing in search matches. WordPress's own search then answers, without typo tolerance. Overview shows the numbers and lists the items left out. On Typesense Cloud or your own Typesense server there is no limit from us; you pay that host yourself.

= Why a search server, and what if it is down? =

A search server finds the right words fast, typing mistakes included, and ranks the best match first; WordPress's own search reads the database word for word. When the search server does not answer, WordPress's own search takes over at once.

= Is the text of my posts searched? =

Not on a new site: titles and the excerpts you write yourself are. "Search inside the text of posts and pages" in Settings adds the text, but then anyone can read the text of every published post and page through the search key in your pages, also where a membership plugin hides it. Leave it off when your site has text only members or customers may read.

= Does it search WooCommerce products? =

No, products are Gorilla Search Pro. On a shop, Gorilla Search searches your posts and pages and leaves product searches to WordPress.

= What happens when I delete the plugin? =

Your site's search is WordPress's own again at once. Settings and the connection stay for a reinstall, unless you turn on "Delete all data" in Settings first.

= What can it not do? =

* Languages written without spaces between words (Japanese, Chinese, Thai) are not split into words.
* It detects one language plugin and two membership plugins that hide posts, and leaves those posts to WordPress's own search; posts hidden by a plugin it does not detect can show in search (title and link).
* The search box on page not found is filled only where the theme prints WordPress's search form or the Search block.

Every limit, with what to do instead: [docs.gorillaplugins.com/search/limitations](https://docs.gorillaplugins.com/search/limitations/)

= Where is the documentation, and where do I report a security issue? =

The guide is at [docs.gorillaplugins.com/search](https://docs.gorillaplugins.com/search/), also linked from the plugin's Help tab. Please report a security issue privately, never in a forum or a review: [gorillaplugins.com/security](https://gorillaplugins.com/security/) says how.

== Screenshots ==

1. Suggestions as a visitor types, grouped by type: "recipie" still finds the recipes.
2. The search results page, drawn by your own theme.
3. A page not found: the search box is filled with the words of the missing address and shows what the site has.
4. Overview: what is in search, the searches of the last 7 days, the searches that found nothing and how search is doing.
5. Settings: what to search, the search box on page not found, grouped suggestions and what each suggestion shows.
6. The setup screen: get a free key, paste it and connect, or use your own Typesense.

== Changelog ==

= 1.0.1 =
* The first version on WordPress.org: search that forgives typing mistakes, suggestions while visitors type, a search box that helps on a page not found, and the searches of the last 7 days on Overview.
