=== OpenVault Content Guard for Elementor ===
Contributors: openvault
Tags: elementor, backup, content, html widget, security
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Stops an Elementor save from silently breaking a page: blocks saves that strip the code from HTML widgets and keeps the previous version when a page loses most of its content.

== Description ==

When a user without the `unfiltered_html` capability saves a page in Elementor, Elementor
filters the HTML of the page before saving it. Scripts, styles and inline SVGs vanish from
HTML widgets and `&&` in JavaScript becomes `&amp;&amp;`. The save looks normal, but the page
can end up showing its own CSS and JavaScript as text. The same happens when an editor role,
a REST client or an AI tool connected to WordPress writes Elementor data with limited
permissions.

Content Guard watches every write of Elementor data, whatever the route (the editor, the
REST API, WP-CLI, AI tools or other plugins), and compares it with what was saved before:

* If the save would strip every script, style or SVG of an HTML widget, it is **blocked**
  and the editor shows why, including whether it is a permissions issue.
* If a widget loses only part of its code, or the page suddenly loses most of its
  elements, the save goes through (it may be on purpose) but the **previous version is
  kept** and can be restored in one click from Tools > Content Guard.
* The site admin gets **one email** with what happened, who saved and through which route.

If you really want to remove code from an HTML widget, allow it for 15 minutes from the
same screen. A failure inside the guard never stops a save.

The plugin adds no front-end code and makes no external requests.

== Frequently Asked Questions ==

= Does it replace backups? =

No. It catches the most common silent breakage at the moment it happens. Keep your backups.

= Can I turn it off temporarily? =

Allow saves for 15 minutes in Tools > Content Guard, or add
`define( 'OPENVAULT_CONTENT_GUARD', false );` to wp-config.php to disable it.

= Does it work with Elementor 4 atomic elements? =

It checks any element whose settings contain scripts, styles or SVGs, plus the HTML widget.

== Changelog ==

= 1.0.0 =
* First release.
