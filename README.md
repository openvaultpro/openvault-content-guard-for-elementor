![OpenVault Content Guard for Elementor](.github/assets/banner.png)

# OpenVault Content Guard for Elementor

![Version](https://img.shields.io/badge/version-1.0.0-c8ff3e) ![WordPress](https://img.shields.io/badge/WordPress-5.8%2B-21759b) ![PHP](https://img.shields.io/badge/PHP-7.4%2B-777bb4) ![License](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)

Stops an Elementor save from silently breaking a page: blocks saves that strip the code from HTML widgets and keeps the previous version when a page loses most of its content.

**[Download the free plugin](https://openvault.pro/plugins/openvault-content-guard-for-elementor?utm_source=github&utm_medium=readme&utm_campaign=openvault-content-guard-for-elementor)** · [Plugin page and docs](https://openvault.pro/plugins/openvault-content-guard-for-elementor?utm_source=github&utm_medium=readme&utm_campaign=openvault-content-guard-for-elementor) · [All OpenVault plugins](https://openvault.pro/plugins?utm_source=github&utm_medium=readme&utm_campaign=openvault-content-guard-for-elementor)

## Description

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

## FAQ

### Does it replace backups?

No. It catches the most common silent breakage at the moment it happens. Keep your backups.

### Can I turn it off temporarily?

Allow saves for 15 minutes in Tools > Content Guard, or add
`define( 'OPENVAULT_CONTENT_GUARD', false );` to wp-config.php to disable it.

### Does it work with Elementor 4 atomic elements?

It checks any element whose settings contain scripts, styles or SVGs, plus the HTML widget.

## More from OpenVault

- **[OpenVault Pro](https://openvault.pro/pricing?utm_source=github&utm_medium=readme&utm_campaign=openvault-content-guard-for-elementor)**: every plugin in the catalogue, updated from your WordPress dashboard.
- **[AI Alt Text & Image Renamer](https://openvault.pro/plugins/openvault-ai-image-renamer?utm_source=github&utm_medium=readme&utm_campaign=openvault-content-guard-for-elementor)**: alt text and SEO filenames for your media library, written by a vision model (OpenAI, Anthropic or Gemini). Free + Pro.
- **[AI Translator for WPML](https://openvault.pro/plugins/openvault-ai-translator-for-wpml?utm_source=github&utm_medium=readme&utm_campaign=openvault-content-guard-for-elementor)**: translate your WordPress site with AI through WPML, with translation memory and cost per language.

Also on wordpress.org: [Cloudflare Turnstile for Elementor Forms](https://wordpress.org/plugins/openvault-human-check-for-elementor-forms/), [reCAPTCHA for Elementor Forms](https://wordpress.org/plugins/openvault-spam-shield-with-recaptcha-for-elementor/), [Mega Menu for Elementor](https://wordpress.org/plugins/openvault-mega-menu-for-elementor/), [Icon Button for Elementor](https://wordpress.org/plugins/openvault-icon-button-for-elementor/), [Mobile Carousel for Elementor](https://wordpress.org/plugins/openvault-mobile-carousel-for-elementor/), [Read More](https://wordpress.org/plugins/openvault-read-more/), [Security Guard](https://wordpress.org/plugins/openvault-security-guard/).

All our wordpress.org plugins: [profiles.wordpress.org/openvault](https://profiles.wordpress.org/openvault/).

The changelog is in [readme.txt](readme.txt). Issues and pull requests are welcome.

Made by [OpenVault](https://openvault.pro?utm_source=github&utm_medium=readme&utm_campaign=openvault-content-guard-for-elementor). Not affiliated with WordPress, Elementor or WPML; their names are trademarks of their owners.
