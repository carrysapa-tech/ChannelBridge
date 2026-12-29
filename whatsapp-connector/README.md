# ChannelBridge WhatsApp connector

This Node.js service uses Baileys for Channel monitoring and publishing, with an optional `whatsapp-web.js` linked-device reader for full-resolution source images. It communicates with ChannelBridge's PHP API using HMAC-signed requests. Both WhatsApp integrations are unofficial, not Meta/WhatsApp products. Use a dedicated test account and channels you are authorized to access. WhatsApp may restrict accounts using unofficial clients.

## Verified library surface

The connector pins `@whiskeysockets/baileys` 7.2.4. Its current documentation and installed package expose Channel-specific methods for metadata (`newsletterMetadata`), live update subscriptions (`subscribeNewsletterUpdates`), update retrieval (`newsletterFetchMessages`), `@newsletter` message events, media download, and Channel posting with server acknowledgement events. This is different from ordinary chats, groups, or Status.

The optional image reader uses a pinned upstream `whatsapp-web.js` 1.34.8 snapshot (commit `38eb45b`) that includes the current WhatsApp Web socket compatibility change. It reads the QR reference rendered by the page, then uses WhatsApp Web's Channel message list and browser media downloader. It has a separate linked-device session and is used only to read image bytes; Baileys remains responsible for publishing. This is experimental and has not yet been verified with this account's live Channel images.

The library documents that `sendMessage` can return before a Channel post is acknowledged. ChannelBridge therefore marks a publication successful only after it receives WhatsApp's Channel server ID in a status-2 acknowledgement. If an acknowledgement times out, delivery is uncertain and automatic retry is not attempted. Check the Channel before using manual retry.

Metadata lookup does not prove that the linked account can publish. An administrator-approved test post is required before automatic reposting can be enabled. That test is a real Channel post.

Text polls are recreated as new native polls with the same question/options; votes do not transfer. Quiz polls and image polls are skipped because quiz answers and image-option associations are not safely reproduced. Documents and stickers are unsupported.

Live text reposting is confirmed. A 72×72 embedded preview was also published successfully, but it is not the original image. The Web reader now waits for its `ready` event after reconnecting and closes its own lingering Chrome process before reusing the saved profile. A fresh source-only image still needs to reach the destination before full-resolution transfer can be considered verified. WhatsApp can change its protocol at any time. Baileys' SQLite auth and the Web reader's Chrome profile are stored separately under `WHATSAPP_AUTH_DIR`. These sessions are not encrypted by their libraries; keep the directory private and include it only in encrypted backups.

## Requirements

- Node.js 22.16 or newer (`node --version`).
- A PHP 8.1+ ChannelBridge site with PDO MySQL, cURL, and OpenSSL extensions.
- A compatible Chrome/Chromium installation for the optional full-resolution image reader. Set `CHROME_PATH` to its executable; the reader is unavailable when the hosting plan cannot run Chrome.
- A dedicated WhatsApp account and administrator-controlled test source/destination channels.

## Local Windows/XAMPP setup

1. Apply `database_upgrade.sql` to the existing `channelbridge` database. It is safe to re-run and preserves existing application data.
2. Copy `whatsapp-connector\.env.example` to `whatsapp-connector\.env`.
3. Generate one long random secret, then set the exact same value in `config.php` at `connector.secret` and `.env` at `CONNECTOR_SECRET`. Do not reuse the application key, commit either file, or expose the connector to the public network.
4. Confirm `PHP_API_URL` in `.env` points to this installation, for example `http://localhost/ChannelBridge/api/whatsapp/connector.php`.
5. In a terminal, run:

   ```bat
   cd /d C:\xampp\htdocs\ChannelBridge\whatsapp-connector
   set PUPPETEER_SKIP_DOWNLOAD=true
   npm ci
   ```

6. Run `start-whatsapp-connector.bat` from the project root and confirm `check-whatsapp-connector.bat` reports a status.
7. Sign in to ChannelBridge and open **WhatsApp Integration**. Click **Connect / show QR**, then scan it from the dedicated phone using **Linked devices → Link a device**. No post is sent during pairing.
8. In the **Full-resolution image reader** panel, click **Connect / show reader QR** and scan it from the same source account's phone. This adds a separate linked device and does not replace the Baileys connection.
9. Add a source and destination Channel. Check their metadata. Enable source monitoring explicitly; first activation sets a current-time baseline and does not import history.
10. Send an administrator-approved test post to the destination. Publishing permission becomes verified only after the server acknowledgement.
11. Only after confirming content rights and successful live tests, enable **Automatic reposting**. It is OFF by default.

## Windows restarts

Use Task Scheduler to run `start-whatsapp-connector.bat` at user logon, with the same Windows account that paired the device. Configure retry on failure. XAMPP does not start Node.js. The Node process must remain running for live event handling and queue publishing; periodic sync recovers missed updates while the process is connected.

Run `check-whatsapp-connector.bat` for a loopback health check. Run `stop-whatsapp-connector.bat` to stop the service while retaining both linked-device sessions. The reader reconnects automatically on service startup if its profile exists. Its **Disconnect reader** button stops Chrome but retains that session; the Baileys **Disconnect and remove session** button separately removes the Baileys auth database.

## Hostinger shared hosting with a Node.js app

The managed Node app must remain running as one instance, retain its writable session directory across restarts/redeploys, and support the Chrome/Chromium binary and libraries required by Puppeteer. Confirm those capabilities with the plan/provider before moving a live WhatsApp connection. Hostinger plans differ; a Node.js app feature alone does not guarantee Chrome support or durable session storage.

1. Upload the PHP site to the web root, create a MySQL database in hPanel, select that database in phpMyAdmin, then import `database.sql`. Create `config.php` from `config.example.php` and set the hPanel database values.
2. Create a separate Node.js app with `whatsapp-connector` as its application root and `npm start` as its start command. Install with `npm ci`; select Node.js 22.16 or newer.
3. Configure the Node app environment:
   - `CONNECTOR_HOST=0.0.0.0`
   - `PHP_API_URL=https://your-domain.example/api/whatsapp/connector.php`
   - `CONNECTOR_SECRET` to the same long random value as `config.php`'s `connector.secret`
   - `WHATSAPP_AUTH_DIR` to a writable persistent path outside the public web root
   - `CHROME_PATH` to the provider-supported Chrome/Chromium executable
   - `CONNECTOR_LOG_DIR` to a writable path
   
   The connector uses the host-provided `PORT` when available. Do not add a public port to `config.php`; use the HTTPS URL assigned to the Node app.
4. Set `config.php`'s `connector.url` to the Node app's HTTPS base URL. Confirm PHP cURL can reach that URL and the Node app can reach the PHP API over HTTPS.
5. Pair from the signed-in ChannelBridge WhatsApp page. The publisher and full-resolution reader are separate linked devices and may each show a QR code. Pair both if the host supports Chrome.
6. Confirm both connections stay online after closing the dashboard tab and after a managed Node app restart. If the reader cannot start because Chrome is unavailable, do not assume full-resolution images are working.

After both QR codes are paired, the dashboard tab can be closed. The Node app must remain online and its session directory must persist; if WhatsApp logs out either linked device, scan that session's QR again.

Public Node app commands require valid HMAC signatures and replay protection. Keep `CONNECTOR_SECRET` private, use HTTPS only, and do not place WhatsApp session files in the website's public directory.

## Media, history, and retries

Images and videos are limited by `MEDIA_MAX_BYTES`. Baileys downloads images when a usable media key is present. If the key is missing or that download fails, a connected Web reader searches the matching Channel's recent messages, preferring the exact message ID and allowing a timestamp-and-caption fallback only when it is unique. It streams the image in bounded chunks and accepts only JPEG, PNG, WebP, or GIF. If the reader is unavailable or cannot safely match/download the image, the existing embedded JPEG preview is used; it is lower resolution than the original. Full-resolution reader behavior remains unverified until a new source image is tested after pairing. PHP independently checks the detected MIME type and size before storing media under random names in the web-denied `storage\media` directory. Old, unqueued media is deleted after the configurable `media_retention_days` (30 by default); queued and failed items retain their media. Text/captions are not rewritten.

Historical channel content is not imported. Monitoring uses live updates and a timestamp/server-ID cursor for recovery, with database uniqueness preventing duplicates. Queue retries are bounded and exponential only for explicit transient server rejections. An uncertain delivery requires administrator inspection and confirmation before a manual retry.

## Security and operations

- Keep `.env`, `config.php`, both linked-device sessions, media, and logs private.
- Local installs bind to `127.0.0.1`. A managed Node web app may require `CONNECTOR_HOST=0.0.0.0`; enable this only when its assigned HTTPS app URL is protected by HMAC-signed commands and replay checks.
- Connector-to-PHP and PHP-to-connector requests use HMAC-SHA256, five-minute timestamp validation, and replay-nonce rejection.
- The QR is held in memory and returned only to an authenticated ChannelBridge administrator; it is never sent to PHP or written to logs.
- Authentication secrets are not returned by the browser API.
- Use only content you own or have permission to reproduce. Automatic posting may create duplicate or unauthorized content if misconfigured.

## Troubleshooting

- **Connector unavailable:** verify Node.js, environment configuration, `npm ci`, and the service logs. For local Windows installs, `check-whatsapp-connector.bat` checks port 3080.
- **Hostinger connector does not start:** confirm the app uses Node.js 22.16+, starts with `npm start`, has `CONNECTOR_HOST=0.0.0.0`, and is permitted to use the host-provided `PORT`.
- **Hostinger reader cannot start:** verify the plan provides a compatible Chrome/Chromium binary and its required system libraries. Set `CHROME_PATH`; do not treat publisher connectivity as proof that the full-resolution reader is ready.
- **PHP API authentication error:** confirm the exact connector secret matches in PHP config and the Node environment; confirm both HTTPS URLs are correct and reachable.
- **QR does not appear:** click Connect again, reload WhatsApp Integration, and inspect `whatsapp-connector\logs\connector.log` and `console.log`. QR values are intentionally never logged.
- **Reader QR does not appear or Chrome fails:** confirm the separate reader status, verify Chrome is installed at the configured `CHROME_PATH`, then use **Connect / show reader QR**. Pair this second linked device from the same source account; do not remove the Baileys session.
- **Image still uses a small preview:** confirm the reader status is `ready` before sending a new source image. Check the `media_reader` log for matching/download errors. The service never guesses between ambiguous posts; when it cannot identify the exact image safely, it falls back to the preview.
- **Session expired or connection lost:** confirm the phone remains online and linked; use Connect to pair again if status is authentication-expired.
- **Channel metadata fails:** verify the link/JID and that the paired account can access it. Metadata success is not a guarantee of update access.
- **No updates arrive:** enable monitoring, check connector and sync logs, and use manual sync. WhatsApp's live subscription or fetch behavior may be unavailable for an account/channel.
- **Publishing permission unverified:** metadata checks do not prove admin rights. Send a test post that the Channel owner/admin has approved.
- **Publication failed or acknowledgement missing:** inspect the destination before retrying. An acknowledgement timeout is deliberately treated as uncertain, not as confirmed failure.
- **Media not published:** check media size and type. Unsupported formats and failed downloads are marked and are not silently replaced.

## References

- [Baileys Channels documentation](https://baileys.wiki/features/newsletters)
- [Baileys authentication and session management](https://baileys.wiki/authentication/session-management)
- [Baileys media messages](https://baileys.wiki/messaging/media-messages)
- [Baileys events and acknowledgements](https://baileys.wiki/concepts/events)
- [Baileys v7.2.4 release notes](https://baileys.wiki/release-notes/v7-2-4)
