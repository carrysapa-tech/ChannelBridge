# Validation report

## Completed checks

- Implemented a manual Facebook post import for licensed posts: allowlisted HTTPS Facebook links, text attribution, image/video MIME and size validation, duplicate prevention, and queueing to configured verified WhatsApp routes. No Facebook URL is fetched or scraped.
- Exercised manual text and image imports using isolated temporary database tables; confirmed original caption/link attribution, two-destination queueing, duplicate rejection, MIME validation, and cleanup of temporary media.
- Verified Facebook token encryption/decryption, authenticated-encryption tamper rejection, legacy plaintext read compatibility, and bearer-header polling instead of an access-token URL parameter.
- Extended Connections and delivery claiming to support Facebook Page sources while preserving the WhatsApp source checks.
- Serialized concurrent reader starts and added bounded automatic reconnect backoff after transient failures and detached frames; focused tests cover retry and manual disconnect behavior.
- Added explicit many-to-many source/destination routing. The additive migration ran twice against the configured database and preserved the existing route; an isolated temporary-table test exercised the real PHP importer and confirmed one source queues to multiple selected destinations while paused routes and source-self destinations are excluded.
- Added aggregate post status updates for multi-destination deliveries; temporary-table checks cover queued, in-progress, failed, skipped, and fully published outcomes.
- Verified WhatsApp source deletion in a rolled-back database transaction: the source and routes were removed, unpublished queue work was skipped, and post history was retained with its source detached.
- Verified a simulated connector HTTP 400 is surfaced with its specific error text. Added a preflight guard that disables and rejects destination test posts until metadata is verified.
- Added per-WhatsApp-source URL and keyword filtering before media storage and queueing. Seven focused checks cover channel URLs, link posts, case-insensitive phrases, exact-word matching, countdown phrases, and a source-specific opt-out; the additive database upgrade completed and the WhatsApp page rendered the independent controls for each source.
- Added destination-scoped cross-source near-duplicate suppression for a 24-hour window. The PHP regression cases cover the supplied Ronaldo typo example, reordered wording, unrelated events with shared terms, and short generic text.
- Exercised the real importer with isolated temporary InnoDB tables: one source queued normally, the near-duplicate from another source was skipped only at the shared destination, and it remained queued to a second destination.
- Added the Connections manager, dashboard route summary, and responsive shared navigation/styles. Route changes do not backfill or modify existing publishing queue items.
- Rendered the Connections page locally at desktop and mobile widths and the Dashboard at 375 px; confirmed no page-level horizontal overflow.
- Imported the fresh schema in an isolated database and applied the additive upgrade repeatedly without dropping existing data.
- Exercised the database lifecycle: `detected` → `downloading` → `queued`, exact text retention, duplicate prevention, unsupported-item skip, one queue row, and a publishing lease. Test data was removed afterward.
- Verified image MIME validation and storage; removed the test media afterward.
- Ran the connector tests: 21 passed, 0 failed. Coverage includes managed-host port/bind configuration, HTTPS-only remote PHP API URLs, HMAC tampering/replay/stale timestamps, channel content classification, text-poll extraction, quiz/image-poll handling, SQLite auth persistence, safe Channel image matching, bounded image streaming, reader QR/lifecycle/reconnect, delayed-ready waiting and owned-Chrome cleanup, full-resolution-before-thumbnail routing, and one-import behavior.
- Ran `node --check` on all connector JavaScript files and `php -l` on all project PHP files; all passed.
- Ran `npm audit --omit=dev`; zero vulnerabilities were reported.
- Verified the Web reader's installed dependency tree has zero runtime audit findings and Puppeteer is configured not to download a second browser.
- Verified signed PHP-to-connector and connector-to-PHP requests against the running local service.
- Added Hostinger managed-Node configuration and a first-admin installer; verified PHP syntax and built a source-only upload archive. Hostinger execution, persistent storage, and Chrome/Chromium support still require confirmation on the selected plan.
- Checked Apache protections for configuration, connector, and storage paths; those paths return 403. The dashboard requires login.
- Verified poll import, database storage, queue claim, and quiz skipping using temporary tables; no live posts were sent by this test.
- Image MIME/storage tests use temporary media, which was removed afterward.

## Live account results and pending checks

- The account is paired, and the user confirmed that text source posts are automatically published to the destination.
- Multiple live image-with-caption posts were marked skipped with `Cannot derive from empty media key`; none entered the publishing queue.
- The bounded history refetch was tested against new live posts (including a five-message limit), but WhatsApp timed out on each history query. Image transfer is currently not working for this account.
- A consented fallback now uses an embedded JPEG thumbnail when the full image is unavailable. The fallback has been unit-tested, and a 72×72 preview was confirmed published, but it is not the original image.
- The `whatsapp-web.js` reader uses a separate persistent LocalAuth profile under `storage\whatsapp-auth`. On 2026-12-20 a detached reader page left its Chrome process running, so retries failed with a profile-in-use error and post 14940 used a 2,262-byte preview. The process cleanup was added, but on 2026-12-21 the reader's `initialize()` returned while it was still `connecting`; post 21282 used a 782-byte preview two seconds before the reader emitted `ready`. Reconnect now waits up to 15 seconds for `ready` before allowing the preview fallback. The connector was restarted with sessions retained and both publisher and reader are connected/ready; a fresh full-resolution image still needs live verification.
- Native text polls are now supported by the connector code and passed local extraction/import/queue tests, but have not yet been tested live. Votes do not transfer.
- Quiz polls are intentionally skipped because the correct answer cannot be safely recreated. Image polls, audio, documents, and stickers are unsupported.
- Reconnect after the updated real-account process restart succeeded; live full-resolution image publishing after that restart remains unverified.

Automatic reposting is enabled by the user. Avoid sending test or sensitive content unless its destination publication is intended and approved. Do not claim full-resolution image transfer until a new source-only image has been downloaded by the reader and confirmed at the destination.

The Facebook manual importer was validated only with temporary records and media. No Facebook source or post was added, and no new WhatsApp destination publication was sent by these tests. Automatic fetching of third-party Facebook Pages remains subject to Meta approval and permitted-use requirements.
