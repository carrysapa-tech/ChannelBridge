# Facebook Connector

Playwright-based watcher that scrapes posts from a public Facebook Page and stores them in MySQL (`fb_posts`) for ChannelBridge.

## Setup

1. Apply the database upgrade:
   Import `database_upgrade.sql` into your ChannelBridge MySQL database (e.g. via phpMyAdmin).

2. Install dependencies and Playwright Chromium:
   ```powershell
   cd facebook-connector
   npm install
   npx playwright install chromium
   ```

3. Configure environment:
   Copy `.env.example` to `.env` and fill in:
   - `FB_PAGE_URL` — full URL of the public Facebook Page to watch
   - `POLL_SECONDS` — polling interval in seconds (minimum 15, recommended 120+)
   - `DB_HOST`, `DB_USER`, `DB_PASS`, `DB_NAME` — MySQL credentials matching `config.php`

## Run Order

1. **Log in manually once** (saves `facebook-connector/fb-state.json`):
   ```powershell
   npm run login
   ```
   Log in by hand in the visible browser window, complete any 2FA/checkpoint, and press `ENTER` in the terminal.

2. **Test a single scrape** (optional):
   ```powershell
   npm run scrape
   ```

3. **Start the background worker**:
   Run `start-facebook-connector.bat` from the project root (or `npm run worker` inside `facebook-connector`).

4. **Stop the background worker**:
   Run `stop-facebook-connector.bat` from the project root.

## Refreshing a Dead Session

If Facebook invalidates your session cookies or challenges the account:
1. Run `stop-facebook-connector.bat`.
2. Run `npm run login` inside `facebook-connector` and log in again.
3. Run `start-facebook-connector.bat`.

## Known Limits

- **DOM changes**: Facebook's markup changes periodically; if posts stop appearing, inspect `facebook-connector/src/scrape.js` selectors.
- **Rate limits**: Polling too frequently (e.g. under 60 seconds) increases the chance of session challenges.
- **No Graph API**: This connector uses browser automation only and does not require a Facebook App or Graph API token.

## Why only new posts are stored

On the first run for a Page, `worker.js` records the newest `creation_time` in `fb_pages.baseline_time` without saving any posts. On every subsequent poll, only posts with `creation_time > baseline_time` (strictly greater, never `>=`) are saved to `fb_posts`, and `baseline_time` is advanced to the newest saved post's timestamp. This ensures old posts and previously seen posts are never re-saved.

## If the filter rejects everything

`scrape.js` logs up to 20 rejected posts per run at debug level with:
`[reject] id=<post_id> owner=<owner_id> permalink=<permalink_url>`

If all posts are rejected:
1. Check `FB_PAGE_ID` in `facebook-connector/.env` — set it to the numeric Page ID shown in `owner=...` or in your Page's URL.
2. Confirm `FB_PAGE_URL` matches the Page slug/ID in `permalink=...`.
3. Only `pfbid...` posts with a `creation_time` pass `isRealPost()`.
