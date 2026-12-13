=== AI News Auto Poster ===
Contributors: shekhar89009
Tags: news, rss, auto post, ai, scheduler
Requires at least: 5.3
Tested up to: 6.9
Requires PHP: 7.2
Stable tag: 2.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Category-wise scheduled auto-posting of news. Fetches from RSS or NewsData.io, rewrites with your own free Gemini or Groq API key, adds SEO fields, tags and a credited featured image.

== Description ==

AI News Auto Poster publishes news posts on a schedule you control, category by category.

* Per-category weekly schedule: choose the days and the exact time (AM/PM) for each category. An Auto-plan button can spread posts across the week with different times.
* Sources: RSS feeds or the NewsData.io API, chosen per category.
* Rewriting: uses your own Google Gemini or Groq API keys. Multiple keys are rotated, with automatic fallback.
* SEO: focus keyword, English permalink, SEO title, meta description and tags. Fields are written for Rank Math, Yoast SEO and All in One SEO; a basic meta description tag is printed if none of them is active.
* Images: the source article's main image is set as the featured image with an image credit; nothing is inserted into the article body.
* Safety: daily post limit, draft/pending/publish status, duplicate protection and a log.

You are responsible for having the right to use the source content and images. Prefer feeds and APIs whose terms allow republishing, and always review output before publishing.

== External services ==

This plugin connects to third-party services only when you configure and enable them. Data is sent from your server to the service you choose.

**Google Gemini API** (generativelanguage.googleapis.com) – optional. Sends the article headline and text from the source, plus a rewrite prompt, together with your API key. Terms: https://ai.google.dev/gemini-api/terms – Privacy: https://policies.google.com/privacy

**Groq API** (api.groq.com) – optional. Sends the same headline/text/prompt with your API key. Terms: https://groq.com/terms-of-use – Privacy: https://groq.com/privacy-policy

**NewsData.io API** (newsdata.io) – optional. Sends your API key and the category/country/language/keyword you configure to fetch news. See https://newsdata.io for their terms and privacy policy.

**RSS feeds and source websites** – the plugin requests the feed URLs you add and the article page it is about to rewrite, to read the text and main image, and downloads that image to your Media Library.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/` or install the zip from Plugins > Add New.
2. Activate the plugin.
3. Go to Posts > AI News Poster.
4. Add at least one Gemini, Groq (and optionally NewsData.io) API key in the "API Keys" tab.
5. In "Category Schedule", turn on a category, pick days and times, and choose the source.
6. Set your site timezone in Settings > General.

== Frequently Asked Questions ==

= Does it need a paid API? =
No. It works with the free tiers of Gemini, Groq and NewsData.io. Free-tier limits and terms are set by those providers.

= Posts are not appearing on time =
The plugin runs on WP-Cron, which needs site visits. For exact timing, trigger wp-cron.php from a real server cron every 15 minutes.

= Can I review posts before they go live? =
Yes. Set Post status to Draft or Pending in the "Content & Posting" tab.

== Changelog ==

= 2.2.0 =
* One-click 7-category preset: 3 posts/day at 9 AM, 3 PM, 7 PM with no repeated category or time.

= 2.1.0 =
* Responsive redesigned category cards.
* Per-day AM/PM time picker and weekly Auto-plan with distinct times.
* NewsData.io support per category.
* Multiple API keys with rotation and fallback.

== Upgrade Notice ==

= 2.2.0 =
Adds a 7-category preset schedule. Existing schedules are kept.
