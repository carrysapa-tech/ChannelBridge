# ChannelBridge

A PHP + MySQL starter application for monitoring Facebook Page posts, storing them in a publishing queue, preventing duplicates, and keeping a publishing history.

## WhatsApp Channel integration
ChannelBridge includes an optional, unofficial Node.js connector using Baileys 7.2.4. Current Baileys documentation describes Channel metadata lookup, update subscriptions and retrieval, supported media, and Channel posting. This uses the WhatsApp Web protocol, not the official WhatsApp Business API, and can break or risk account restrictions. Use a dedicated test account and only channels/content you are authorized to access and reproduce. Live account behavior still requires your own testing.

Publishing permission is not inferred from metadata: an administrator-approved test post must receive a server acknowledgement before automatic reposting can be enabled. Automatic reposting is OFF by default. See [the connector guide](whatsapp-connector/README.md) for setup, operations, and limitations.

Source-to-destination delivery is configured explicitly on the Connections page. A source may be linked to multiple destinations, and a destination may receive posts from multiple sources. Existing active WhatsApp sources are linked to the destination they currently use the first time `database_upgrade.sql` runs; new sources and destinations are not linked automatically. Route changes affect new posts only and do not alter items already in the publishing queue.

WhatsApp source post filters are configured separately for each channel in the source list on the WhatsApp Integration page. By default, posts containing a URL or matching the configured link/join, promo-code, countdown, follow, or giveaway phrases are saved as skipped and never queued. Edit or clear the keyword list, or turn off URL filtering, for each source independently. Filters apply to newly received posts; existing queue items are unchanged.

Cross-source duplicate protection also checks each destination independently: if sufficiently similar text from another source was already queued or attempted for that destination during the previous 24 hours, that destination's delivery is skipped. Fuzzy matching tolerates small typos and word-order changes, but it is not semantic or translation matching and cannot identify every paraphrase.

On the WhatsApp Integration page, **Delete source** removes the ChannelBridge source and its routes, preserves saved posts in History, and skips unpublished queue items. Removal is blocked while one of that source's posts is being published. It does not unfollow the Channel in WhatsApp itself.

## Requirements
- PHP 8.1+ (8.2+ recommended)
- MySQL 5.7+ or MariaDB 10.4+
- PHP extensions: PDO, pdo_mysql, cURL, OpenSSL, JSON, mbstring, fileinfo
- Apache or compatible web server
- HTTPS for any live deployment

## Install a fresh database
1. Extract the application into your web root (for XAMPP, `C:\xampp\htdocs\channelbridge`).
2. Create a MySQL database and select it in phpMyAdmin before importing `database.sql`.
3. Copy `config.example.php` to `config.php` in the project root.
4. Edit `config.php` with the database credentials and a long random `app_key`.
5. Open `/install.php` (use HTTPS on a live site) and create the first administrator. The installer disables account creation as soon as an admin exists.
6. Delete `install.php` after setup as an extra precaution.
7. Open the site and sign in.

## Upgrade an existing database
Back up the database, select it in phpMyAdmin, then import `database_upgrade.sql`. The upgrade adds Channel settings, per-source post-filter settings, connector state, logs, route mappings, and queue tables without dropping existing data. Existing active source routes are initialized once to preserve the current destination; the migration is safe to re-run.

## Start the WhatsApp connector on Windows
1. Install Node.js 22.16 or newer.
2. Copy `whatsapp-connector\.env.example` to `whatsapp-connector\.env`.
3. Configure the same long random `CONNECTOR_SECRET` in `.env` and `connector.secret` in private `config.php`.
4. Run `npm ci` in `whatsapp-connector`.
5. Run `start-whatsapp-connector.bat`, then sign in and open `http://localhost/channelbridge/whatsapp.php`.
6. Pair a dedicated test account with the displayed QR. Add and verify source/destination Channels.
7. Send an administrator-approved test post. Add source-to-destination routes on the Connections page. Enable automatic reposting only after the permission check succeeds and you confirm content rights.

Use `check-whatsapp-connector.bat` and `stop-whatsapp-connector.bat` to manage the Node service. For continuous operation after Windows restarts, configure Windows Task Scheduler to run the start script at user logon. Details and troubleshooting are in [whatsapp-connector/README.md](whatsapp-connector/README.md).

See [TROUBLESHOOTING.md](TROUBLESHOOTING.md) for common local errors and [TESTING.md](TESTING.md) for the implementation validation report.

## Hostinger shared hosting with a Node.js app

The PHP dashboard and MySQL database can run in the Hostinger web account, but the WhatsApp connector must run as an always-on Node.js app. Before uploading, confirm that the selected plan allows:

- a persistent Node.js process using Node.js 22.16 or newer;
- exactly one running connector instance for the linked WhatsApp account;
- durable writable storage across restarts/redeploys for the linked-device sessions;
- outbound HTTPS requests and PHP cURL requests to the Node app's HTTPS URL;
- a compatible Chrome/Chromium binary and the system libraries needed by Puppeteer.

The publishing connector is exposed through the Node app's HTTPS URL and authenticates every command with HMAC signatures. Do not expose it over plain HTTP. For setup details and the required environment variables, see [the connector guide](whatsapp-connector/README.md). If the host cannot run Chrome/Chromium, publishing may work but the optional full-resolution image reader will not; the existing low-resolution preview fallback can still occur.

Upload the PHP entrypoints and `app`, `api`, and `storage` directories to the website root. Keep the Node connector in its own Hostinger Node app root, set its startup command to `npm start`, and install its dependencies with `npm ci`. Create and select the Hostinger database in phpMyAdmin before importing `database.sql`; Hostinger database names usually include an account prefix, so use the exact name and credentials shown in hPanel in `config.php`. Enable HTTPS before pairing WhatsApp.

## Facebook posts with reuse permission

ChannelBridge's no-Meta-review alternative is a **manual licensed-post import**; it does not fetch or scrape a Facebook page. To use it:

1. Add the Facebook Page name in **Sources** (a Page link is optional for manual imports).
2. Link that Page to one or more verified WhatsApp destinations in **Connections**.
3. Open **Facebook import**, paste the original Facebook post link and text, upload one authorized original image or video, and confirm you have permission to reproduce both the text and media.
4. The import checks that the post is a Facebook URL, rejects duplicates, stores supported media locally, appends the Page name and original post link as attribution, then queues it for the Page's enabled, verified routes. Automatic reposting must be enabled.

The link is retained for attribution, not fetched. One media file per import is supported; Facebook albums, reactions, comments, and post formatting are not reconstructed.

For automatic access to a Page you do not manage, Meta's [Page Public Content Access](https://developers.facebook.com/documentation/development/features-reference/page-public-content-access) requires App Review and business verification. Meta documents its allowed use as analyzing or displaying public Page data; do not assume that this approves republishing to WhatsApp. A Page owner's content license does not itself grant Graph API access. Use an owner-authorized feed or the approved API only for a use case Meta permits. Do not scrape logged-in pages or use undocumented endpoints.

Facebook access tokens entered for a future approved Graph API integration are encrypted with `config.php`'s `app_key`. Keep that key stable and private. The existing CLI poller is not the manual importer and does not currently route its API results to WhatsApp; use the **Facebook import** page for this manual workflow.

## Test mode
The dashboard includes a test item generator. Use it to verify database inserts, duplicate protection, queue status, and history without connecting external accounts.

## Security checklist
- Use HTTPS in production.
- Use a strong, unique `APP_KEY` and database password.
- Keep `config.php`, tokens, and backups private.
- Keep `whatsapp-connector\.env` and `storage\whatsapp-auth` private; never include real session data in a backup shared with others.
- Delete `install.php` after setup.
- Restrict dashboard access to trusted admins.
- Back up the database.
- Do not repost content unless you have permission to do so. The unofficial connector may risk WhatsApp account restrictions.
