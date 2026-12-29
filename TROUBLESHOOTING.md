# ChannelBridge troubleshooting

## Database upgrade or connection errors

1. Back up the `channelbridge` database before changing the schema.
2. Import `database_upgrade.sql` into the existing database. It may be re-run if needed.
3. Check `config.php` database host/name/user/password and confirm XAMPP MariaDB is running.
4. Confirm PHP has `pdo_mysql`, `curl`, `mbstring`, `fileinfo`, and OpenSSL enabled.
5. Do not remove or recreate the database to fix a connector error.

## Connector will not start

- Check `node --version`; Node.js 22.16 or newer is required for SQLite auth storage.
- Copy `.env.example` to `.env`; keep the connector secret identical to `config.php`'s `connector.secret`.
- Set `PUPPETEER_SKIP_DOWNLOAD=true`, then run `npm ci` in `whatsapp-connector`. The reader uses an installed Chrome rather than downloading a second browser.
- Use `check-whatsapp-connector.bat` and inspect `whatsapp-connector\logs\connector.log` and `console-error.log`.
- If port 3080 is already occupied, check which local service owns it before changing configuration. Keep the connector bound to loopback.

## PHP cannot authenticate to the connector

- Confirm Apache/PHP is running and `PHP_API_URL` matches this folder's URL.
- Confirm the secret values match exactly; do not paste them into logs or support requests.
- Make sure the system clock is correct; signed requests older than five minutes are rejected.
- Connector messages are replay-protected. Reusing an old signed request correctly returns HTTP 409.

## QR, login, and session

- Pairing requires an administrator click in **WhatsApp Integration**; it does not send posts.
- Scan promptly from WhatsApp **Linked devices → Link a device**. Refresh the integration page while waiting.
- A QR is not saved or logged. Request a new one if it expires.
- If the phone removed the linked device, reconnect using a new QR. The session database is under `storage\whatsapp-auth`, not a web-downloadable directory.
- For a clean account unlink, use **Disconnect and remove session**. The stop script preserves the saved session.
- The full-resolution image reader has its own QR and linked-device session. Scan it from the same source account; it does not replace Baileys. Disconnecting the reader keeps its session.
- The reader reuses `storage\whatsapp-auth\web-reader\session-channelbridge-reader`, serializes concurrent starts, waits up to 15 seconds for the reader's `ready` state after a detached-page reconnect, retries transient failures with backoff, and ensures its own Chrome process exits before reusing the profile. If it reports `waiting_qr` or `auth_failure`, scan a fresh QR from the source account. If the profile is still reported as already running, stop the connector gracefully before starting another instance; do not delete the reader profile to clear the lock.
- If the reader will not start, verify Chrome exists at `C:\Program Files\Google\Chrome\Application\chrome.exe` or set `CHROME_PATH` in `.env`.

## Source monitoring or media

- A metadata check only confirms that WhatsApp returned channel metadata; it does not prove update access.
- For a destination, click **Check metadata** before sending a test post. Metadata checks do not publish; the approved test post is a real publication.
- Enabling monitoring explicitly authorizes the linked account to follow the source Channel. If following or subscription is refused, check the per-source logs.
- Initial monitoring records a current-time baseline; older history is not imported.
- Live subscriptions can be unavailable. The connector also runs periodic cursor-based fetches, but WhatsApp may restrict that capability for a particular account/channel.
- If source logs report `GraphQL server error: Not Allowed` or repeated query timeouts after metadata verification, the linked account cannot currently read that source's updates. Metadata verification alone cannot fix access restrictions.
- Unsupported message types, unavailable media, MIME mismatches, and oversized downloads are marked skipped and are not published. Adjust the media cap only after considering PHP request-size limits.
- When the Web reader is `ready`, new images with missing media keys first try to match the Channel message by exact ID, then only by a unique timestamp-and-caption match. Check `media_reader` log entries if it cannot retrieve the original. If the reader is unavailable, the connector may use `media_thumbnail`, which is a lower-resolution JPEG preview and not the original. Full-resolution retrieval has not yet been confirmed live for this account.
- The History page refreshes every five seconds while posts are downloading or publishing. Refresh it manually to see the latest status if it was already open.

## Polls and other post types

- Text polls are recreated as new polls with the original question/options, but previous votes are not copied.
- Quiz polls are intentionally skipped because the correct-answer state cannot be safely recreated. Image polls are also skipped.
- Audio, documents, and stickers are not supported and are skipped.

## Destination publishing and retries

- Metadata does not prove administrator rights. A test post is a real Channel publication and must be approved by a channel administrator.
- Automatic reposting stays OFF until the acknowledged test succeeds and content rights are confirmed.
- A missing acknowledgement is an uncertain outcome. Inspect the destination before retrying; a manual retry may duplicate a post WhatsApp accepted without returning its acknowledgement.
- Only explicit HTTP 429 rejections are automatically retried, with exponential backoff and the configured retry limit. Other failures require review.
- For a queue row left in `publishing`, wait for its five-minute lease to expire. It is then marked failed with an uncertain-outcome warning, not blindly resent.

## Privacy and logs

- Never share `.env`, `config.php`, `storage\whatsapp-auth`, QR images, session databases, or raw auth files.
- The connector log omits QR/session values. Scrub personal account identifiers before sharing any diagnostics.
- Connector and media directories are denied by Apache. Keep XAMPP's firewall and Windows account permissions enabled.
