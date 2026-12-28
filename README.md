# Zoom Virtual Agent (WordPress plugin)

Lets a trusted WordPress administrator turn on Zoom Virtual Agent by pasting the complete embed snippet from their Zoom tenant. No theme or HTML edits are needed. The plugin sanitizes and validates the snippet, stores its script attributes, and prints an escaped script tag built from them before `</body>` on front-end pages.

Zoom manages the Virtual Agent and its campaigns: URL targeting, placement, appearance, and chatbot language. WooCommerce is not required.

- Plugin source: the repo root (`zoom-virtual-agent.php`, `uninstall.php`, `readme.txt`, `changelog.txt`, `includes/`, `languages/`). Everything else is development tooling and is left out of the ZIP.
- Installable ZIP: build it with `bin/build-zip.sh` (writes `build/zoom-virtual-agent.zip`)

## Requirements

| | Minimum | Targeted |
|---|---|---|
| WordPress | 7.0 | 7.0–7.1 |
| PHP | 7.4 | 7.4 and the newer versions WordPress 7.0–7.1 support |

These match the minimums of WooCommerce 11.3.0-beta.2, but the plugin does not depend on WooCommerce. "Tested up to: 7.1" in `readme.txt` is based on Plugin Check and manual front-end and admin checks on WordPress 7.1.4.

Configuring the plugin requires both the `manage_options` and `unfiltered_html` capabilities.

## Install and configure

1. Build the ZIP with `bin/build-zip.sh`, or use a ZIP you were given.
2. In WordPress, go to Plugins → Add New Plugin → Upload Plugin, upload `zoom-virtual-agent.zip`, and activate it.
3. Go to Settings → Zoom Virtual Agent. The Plugins screen also has a Settings link in the plugin's row.
4. In your Zoom tenant, copy the complete Virtual Agent embed script, including `<script>` and `</script>`.
5. Paste it into **Zoom embed script**, check **Enable Zoom Virtual Agent**, and select **Save Changes**.

The plugin starts disabled with an empty field. If a snippet is rejected, the error explains why, your text stays in the field so you can fix it, and the previously saved settings are not changed.

### Example snippet

This shows the shape of what Zoom generates. `YOUR_API_KEY` is a placeholder: paste the complete snippet from your own Zoom tenant.

```xml
<script type="module" src="https://us01ccistatic.zoom.us/us01cci/web-sdk/zcc-sdk.js" data-apikey="YOUR_API_KEY" data-env="us01"></script>
```

## What is accepted

On save, the pasted text first goes through `wp_kses()` with an allowlist that permits only the `<script>` element and its `src`, `type`, `async`, `defer`, and `data-*` attributes. Other tags and attributes, including event handlers such as `onload`, are removed. Other plugins' `pre_kses` filters are left out of this one call, because they are written for post content and can rewrite the script first (Jetpack's Shortcode Embeds module turns an unrecognized `<script src>` into a link); they are restored right after. The result is accepted only when it is exactly one `<script>` element, with nothing but whitespace around or inside it, and:

- `type` is `module`;
- `src` is an `https://` URL on `zoom.us` or any of its subdomains (for example `us01ccistatic.zoom.us` or `eu01ccistatic.zoom.us`), so any Zoom region works;
- every attribute is `src`, `type`, `async`, `defer`, or a `data-*` attribute whose name uses only lowercase letters, digits, `_`, and `-`;
- no attribute appears twice.

`data-*` values such as `data-apikey` and `data-env` are sanitized with `sanitize_text_field()`, `src` with `esc_url_raw()`, and `async` and `defer` are stored as boolean attributes. The plugin stores these attributes as an array, never the pasted markup. Attribute order, quote style, letter case, and whitespace may vary. Credentials, ports, other hosts, inline JavaScript, comments, and text outside the script are rejected. Validation uses the WordPress HTML API (`WP_HTML_Tag_Processor`) over the whole input, plus a scan of the opening tag that follows the HTML tokenizer's attribute rules to catch duplicates, plus a check that the raw bytes outside the opening tag are only whitespace and a plain `</script>` closing tag.

## Behavior

- **Front end:** when enabled, the saved attributes are checked against the same allowlist and sanitized again on every request, then printed in `wp_footer` with `wp_print_script_tag()`, which escapes every attribute value. This happens at most once per page, for visitors and logged-in users. Invalid or empty settings print nothing. Core's `wp_script_attributes` filter applies, so a Content Security Policy plugin can add a `nonce`.
- **Never printed** in wp-admin or on the login screen. The settings page shows the saved snippet rebuilt from the stored attributes.
- **Disable:** stops output and keeps the snippet. **Deactivate:** stops output and keeps settings. **Delete:** removes both settings (on every site of a Multisite network).

## Known limitations

- Any script on a `zoom.us` host is accepted; the plugin does not check that it is the Contact Center web SDK. If any `zoom.us` host has an open redirect or serves user-uploaded files, a saved snippet could load code from outside Zoom. Zoom for Government hosts (`zoomgov.com`) are not accepted.
- Snippets without `type="module"` are rejected.
- Validation checks the snippet's structure and source host only. It does not verify Zoom credentials, campaign availability, or the JavaScript Zoom serves at runtime. Enabling the plugin trusts Zoom's delivery.
- `data-apikey` is printed on every front-end page, as Zoom's embed requires. Whether that key is meant for public browser delivery is Zoom's design, not something the plugin checks.
- When enabled, every front-end page load sends visitor request data (IP address, user agent, page address) to Zoom, whether or not a campaign shows the chat. The plugin has no consent gate.
- Users without `unfiltered_html` get no settings screen. On single-site installs a `manage_options` user can still write both options, including an attribute array, with a crafted request to the core all-options handler (`wp-admin/options.php`), and anyone with shell access can use WP-CLI. Every stored value is checked and sanitized again before printing, so those paths still print only an allowed module script from `zoom.us` with escaped attributes.
- No translations are bundled.

## Translations

All interface text uses the `zoom-virtual-agent` text domain. WordPress loads translations from `wp-content/languages/plugins/zoom-virtual-agent-{locale}.mo` using each administrator's locale. The snippet itself is never translated, and the chatbot language is set in Zoom.

Regenerate the POT template after changing strings:

```sh
wp i18n make-pot . languages/zoom-virtual-agent.pot --slug=zoom-virtual-agent --domain=zoom-virtual-agent --exclude=languages,build,bin,wp-env,node_modules,tests
```

## Development

Requires Docker and Node.js 22.13 or newer (required by `@wordpress/env` 12.1.0).

```sh
npm install
bin/build-zip.sh

# WordPress 7.1.4 (default PHP) on http://localhost:8888
npx wp-env --config=wp-env/latest/.wp-env.json start
# WordPress 7.0.8 on PHP 7.4 on http://localhost:8890
npx wp-env --config=wp-env/min/.wp-env.json start

# Install the built ZIP (build/ is mounted at wp-content/zva-build)
npx wp-env --config=wp-env/latest/.wp-env.json run cli wp plugin install wp-content/zva-build/zoom-virtual-agent.zip --force --activate

# Plugin Check, static and runtime checks
npx wp-env --config=wp-env/latest/.wp-env.json run cli wp plugin check zoom-virtual-agent --require=./wp-content/plugins/plugin-check/cli.php

# Tests: build, install the ZIP, and run tests/test-snippet.php in WordPress (start the environment first)
npm test          # WordPress 7.1.4
npm run test:min  # WordPress 7.0.8 on PHP 7.4

# Also check a real snippet from your Zoom tenant (not saved anywhere in the repo)
npm test -- '<script type="module" src="https://..." data-apikey="..." data-env="us01"></script>'
```

The tests drive the real settings-form handler and footer output. They cover accepted variants, removed attributes, escaping, rejected snippets, and option values written outside the form. `tests/` is mounted at `wp-content/zva-tests` and is not in the ZIP.

Both environments install the plugin from the built ZIP instead of mounting the repo. That way Plugin Check sees exactly what ships, and WP-CLI commands that delete plugin files can never touch the source. Log in at `/wp-admin` with `admin` / `password`.
