=== Blotato ===
Contributors: blotato
Tags: social media scheduler, social media, auto post, marketing, instagram
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Share each new post to X, LinkedIn, Facebook, Instagram, Threads, Bluesky, Pinterest and more through Blotato, as soon as it's published.

== Description ==

This plugin posts your new articles to your social media accounts the moment they go live, through your [Blotato](https://www.blotato.com/) account.

Connect your Blotato API key once, pick the accounts you want, and every new post is shared automatically, whether you publish it right away or schedule it.

= Features =

* Share to X, LinkedIn (profiles and pages), Facebook pages, Instagram, Threads, Bluesky, Pinterest boards, Slack and Discord channels, and Google Business Profile locations.
* Choose default accounts for each post type, and change them on any post before publishing.
* Write a message template with tags: {title}, {excerpt}, {url}, {site_name}, {author} and {hashtags}. Override it on any post.
* Attach the featured image automatically.
* Text that's too long for a platform, such as X, is shortened and the link is kept.
* Shares each post once, on its first publish. Edits, updates and republishing never share it again.
* A log on each post shows where it was shared, with a link to each social post, or the reason it failed.
* Temporary errors from Blotato, such as rate limits, are retried automatically.

= WooCommerce =

With WooCommerce active, the plugin can also share:

* New products, when they're published.
* Sales and price drops, including scheduled sales.
* Products that are back in stock or running low.
* New 5-star reviews, with the reviewer shown as initials.
* New coupons that anyone can use. Coupons limited to certain emails, single-use, expired or used up are never shared.
* Bestseller milestones, such as 100 sold.

You can also share products yourself: use "Share to social" on one product, or as a bulk action, in the products list. It uses the accounts and message set for Products.

Automatic shares of new products and store events stop at 10 in 24 hours (you can change this), so bulk edits don't flood your accounts. Untick sharing in a product's Blotato box to leave it out.

Each has its own accounts and message, with {name}, {price}, {sale_price}, {url} and the product image. A product with variations is shared once, not once per variation, and isn't shared again for the same reason within 24 hours (you can change this). Products imported from a CSV file and products hidden from the shop aren't shared. All sharing is off until you turn it on.

= Manage your Blotato posts from WordPress =

Under the Blotato menu:

* **Posts**: see what's scheduled in Blotato, from any app connected to your account. Change a post's time or text, move it to the next free posting time, or delete it. Browse recent activity, including failed posts and why they failed, and search published posts with their latest numbers, such as views and likes.
* **Posting times**: set up your weekly posting times and choose which accounts each one is for. Times are shown in your site's time zone.
* **Inbox**: read and answer Instagram and Facebook Page comments and direct messages.
* **DM automations**: send a DM automatically when someone comments on your Instagram or Facebook posts or messages you, with optional buttons, a follow check, an email request and a follow-up. New automations are saved as drafts until you turn them on. See runs, logs and results.
* **Analytics**: see views, likes and comments for posts Blotato published, by platform, your top posts, and each post's numbers over time.
* **Create**: pull the text from a web page, video, PDF or audio file, or research a question, and turn it into a draft post. Make images, carousels and videos from Blotato's templates and add them to your Media Library.
* **Account**: see your plan, how many accounts you've connected, and your credit balance. You can also buy credits.

= Requirements =

* A Blotato account on a paid plan, which includes API access.
* Social accounts connected in Blotato.

The Blotato free trial doesn't include API access. Generating an API key during a trial ends the trial and starts your paid subscription. Blotato asks you to confirm first.

= About Blotato =

Blotato offers social media APIs for AI agents, helping businesses and agencies with scheduling posts, comment-to-DM automations, messaging, comments, and analytics.

This plugin shares your WordPress posts and lets you manage your scheduled posts, posting times, comments, messages, DM automations, analytics, content and credits from WordPress. The other features are in your Blotato account.

= Support =

Email support@blotato.com or see the [help center](https://help.blotato.com).

== External services ==

This plugin connects to the Blotato API (https://backend.blotato.com) to publish your posts to social media. Blotato is a social media publishing service run by Blotato Inc.

It contacts Blotato only after you enter your Blotato API key, and only:

* When you save your API key or click "Refresh accounts": it checks the key and loads the list of your connected social accounts, pages, channels and boards.
* When a post you chose to share is published: it sends the post's message (built from the title, excerpt, link, site name, author name and tags, depending on your template) and the post's link. If the post has a featured image and it's needed, the image file is uploaded to Blotato's file storage (https://database.blotato.io). If the file isn't on your server, Blotato is sent the image's public URL instead. Blotato then publishes the post to the accounts you selected.
* A few minutes after sharing: it asks Blotato for each social post's status, to show it in the post's log.
* When you open a page under the Blotato menu: it loads what that page shows from Blotato, such as your scheduled and published posts, posting times, Instagram and Facebook comments and messages, DM automations and their runs, analytics, plan, usage and credit balance.
* When you change something on those pages, such as a scheduled post, a posting time, a reply, a message or a DM automation: it sends the change to Blotato, which carries it out on your social accounts.
* When you create a source on Blotato > Create: it sends the link or text you entered, and any instructions, to Blotato, which fetches and processes the content.
* When you make a visual: it sends the template, your description and any inputs to Blotato. When you add a visual to the Media Library, the plugin downloads its files from Blotato's file storage (https://database.blotato.io).
* When you buy credits: Blotato creates a checkout link. You pay on Stripe's checkout page, not in WordPress, and nothing is charged until you complete it. Stripe privacy policy: https://stripe.com/privacy

Every request includes your Blotato API key. No data is sent for posts that aren't shared.

* Blotato terms of service: https://www.blotato.com/terms-of-service
* Blotato privacy policy: https://www.blotato.com/privacy-policy

== Installation ==

1. Install and activate the plugin.
2. In Blotato, connect your social accounts, then copy your API key from Settings > API (https://my.blotato.com/settings/api). If you're on a free trial, generating a key ends it and starts your paid subscription.
3. In WordPress, go to Blotato > Settings, paste the key and click Connect.
4. Under "What to share", choose the default accounts and message for each post type, then save.
5. Publish a post. The Blotato box on the post shows the sharing log.

== Frequently Asked Questions ==

= Do I need a Blotato account? =

Yes. The plugin publishes through Blotato, and using Blotato's API needs a paid Blotato plan. API access isn't part of the free trial: generating an API key during a trial ends the trial and starts your paid subscription.

= Will a post be shared again when I update it? =

No. A post is shared once, when it's first published. Editing, updating, or unpublishing and publishing it again never shares it again.

= Why wasn't my sale or restock shared? =

Check that sharing is on for it and that accounts are selected, under Blotato > Settings. The share is sent about a minute after the change. A product shared for the same reason in the last 24 hours isn't shared again.

= Does it work with scheduled posts? =

Yes. A scheduled post is shared when it goes live.

= Are old posts shared when I install the plugin? =

No. Only posts published after the plugin is set up are shared. Posts dated more than 7 days in the past and imported posts are never shared.

= Why isn't TikTok or YouTube listed? =

TikTok and YouTube only accept videos, so a blog post can't be shared there.

= Why does Instagram or Pinterest fail? =

Instagram and Pinterest need an image. Set a featured image on the post. The plugin uploads the image file to Blotato. If your images are stored elsewhere, such as on a CDN, the image's address is sent instead, and it must be publicly reachable on the internet.

= When does sharing happen? =

A few seconds after publishing, in the background, using WordPress's scheduled tasks (WP-Cron). On sites with very little traffic it can take a little longer.

= What's on the Blotato > Posts page? =

Everything in your Blotato account, not only posts shared from WordPress: posts scheduled from other apps or from Blotato itself show up too. Changes you make there change the post in Blotato.

= Why don't I see my comments or messages? =

Blotato supports comments and messages for Instagram and Facebook Pages. It keeps them for 45 days, starting from when the account was connected with permission to read them. If you connected the account earlier, reconnect it in Blotato. Instagram and Facebook only let you reply to a message within 24 hours of the person's last message.

= Which time zone are posting times in? =

They're shown in your site's time zone (Settings > General). Blotato keeps them in UTC, so in a time zone with daylight saving they move by an hour when the clocks change.

= Does anything here cost money? =

Sharing and scheduling don't use credits. Making visuals under Blotato > Create uses Blotato credits, and the plugin asks before it sends the request. Buying credits always goes through a Stripe checkout page, where you confirm the payment.

Turning on a DM automation can add a paid DM slot to your Blotato plan, if all your DM slots are in use. The plugin warns you and shows how many slots you use before you turn one on. New automations are always saved as drafts.

= Can I keep the API key out of the database? =

Yes. Add `define( 'BLOTATO_API_KEY', 'your-key' );` to wp-config.php. The plugin uses it instead of a saved key.

== Screenshots ==

1. Connect your Blotato account and see your connected social accounts.
2. Choose the default accounts and message for each post type.
3. Change the accounts or message on any post before publishing.
4. The sharing log on a published post, with a link to the social post.

== Changelog ==

= 1.0.0 =
* First release.
