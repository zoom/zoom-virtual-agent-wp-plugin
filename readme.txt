=== Zoom Virtual Agent ===
Contributors: kevinzhangzoom
Tags: zoom, chat, virtual agent, chatbot, contact center
Requires at least: 7.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Add the Zoom Virtual Agent embed script from your Zoom tenant to your site without editing your theme.

== Description ==

Zoom Virtual Agent lets a site administrator turn on their Zoom Virtual Agent by pasting the complete embed snippet that their Zoom tenant generates. No theme or HTML edits are needed.

The plugin only sanitizes, validates, stores, and outputs that snippet. Zoom manages the Virtual Agent and its campaigns, including URL targeting, placement, appearance, and chatbot language.

Before saving, the plugin removes any HTML other than the script element and any attribute other than `src`, `type`, `async`, `defer`, and `data-*`. It then checks that the snippet is exactly one empty `type="module"` script element whose `src` is an `https://` URL on `zoom.us`, and saves its sanitized attributes. It does not check your Zoom credentials or whether a campaign is active.

When enabled, a script tag built from those attributes, with every value escaped, is printed before the closing body tag on front-end pages, for visitors and logged-in users. It is never printed in wp-admin or on the login screen.

WooCommerce is not required.

== External services ==

This plugin loads the Zoom Contact Center web SDK, a service provided by Zoom Communications, Inc., so that your Zoom Virtual Agent can run on your site.

When the integration is enabled, every front-end page includes the script you pasted. Each visitor's browser then downloads the SDK from Zoom (for example from `us01ccistatic.zoom.us`) and sends Zoom standard request data such as IP address, user agent, and the page address, along with the API key and environment from your snippet. This happens on every front-end page load, whether or not a Zoom campaign shows the chat. The plugin does not ask visitors for consent first; your privacy policy and any consent tooling should account for it.

Zoom terms of service: https://www.zoom.com/en/trust/terms/
Zoom privacy statement: https://www.zoom.com/en/trust/privacy/

== Installation ==

1. Upload the plugin ZIP from Plugins → Add New Plugin → Upload Plugin, then activate it.
2. Go to Settings → Zoom Virtual Agent.
3. In your Zoom tenant, copy the complete Virtual Agent embed script, including the `<script>` and `</script>` tags.
4. Paste it into "Zoom embed script", check "Enable Zoom Virtual Agent", and select Save Changes.

You need both the `manage_options` and `unfiltered_html` capabilities to see the settings page. On Multisite, only super admins have `unfiltered_html` by default.

== Frequently Asked Questions ==

= Why was my snippet rejected? =

The error message names the problem. Common causes are extra text or HTML around the script, a missing `src` or `type="module"`, inline JavaScript, or a script URL that is not on `zoom.us`.

= Which Zoom regions are supported? =

Any region. The plugin accepts any `https://` script URL on `zoom.us` or its subdomains, for example `us01ccistatic.zoom.us` or `eu01ccistatic.zoom.us`. Only `us01` is confirmed in Zoom-owned material.

= Where do I change the chatbot language or where the chat appears? =

In Zoom. The plugin does not change Zoom campaign settings.

== Changelog ==

= 1.0.0 =
* Initial release.
