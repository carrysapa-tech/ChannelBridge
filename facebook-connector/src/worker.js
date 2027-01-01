'use strict';

require('dotenv').config();
const fs = require('fs');
const path = require('path');
const { fetchPosts } = require('./scrape');
const { getBaseline, setBaseline, savePosts, cleanupOldMedia, getEnabledFacebookPages, pool } = require('./db');

const PID_FILE = path.resolve(__dirname, '..', 'connector.pid');
const POLL_SECONDS = Math.max(15, Number(process.env.POLL_SECONDS || 120));
const PAGE_URL = (process.env.FB_PAGE_URL || '').replace(/\/$/, '');
const PAGE_ID = process.env.FB_PAGE_ID || PAGE_URL;

let running = true;

function sleep(ms) {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

function cleanupPid() {
  try {
    if (fs.existsSync(PID_FILE)) fs.unlinkSync(PID_FILE);
  } catch (_) {
    // ignore cleanup errors
  }
}

async function shutdown(signal) {
  console.log(`[${new Date().toISOString()}] Received ${signal}, shutting down...`);
  running = false;
  cleanupPid();
  try {
    await pool.end();
  } catch (_) {
    // ignore pool close errors
  }
  process.exit(0);
}

process.on('SIGINT', () => shutdown('SIGINT'));
process.on('SIGTERM', () => shutdown('SIGTERM'));

async function runCycle() {
  let pages = await getEnabledFacebookPages();
  if (pages.length === 0 && PAGE_URL) {
    pages = [{ pageUrl: PAGE_URL }];
  }

  for (const pg of pages) {
    const pageUrl = pg.pageUrl;
    const pageKey = (pageUrl === PAGE_URL && process.env.FB_PAGE_ID) ? process.env.FB_PAGE_ID : pageUrl;
    const posts = await fetchPosts({ pageUrl, pageId: pageKey === pageUrl ? '' : pageKey });
    const baseline = await getBaseline(pageKey);

    if (!baseline) {
      // FIRST RUN for this Page: seed, save nothing, show nothing
      const newest = Math.max(0, ...posts.map((p) => p.creation_time));
      await setBaseline(pageKey, pageUrl, newest);
      console.info('[%s] seeded %d posts, baseline=%d', pageUrl, posts.length, newest);
    } else {
      const fresh = posts.filter((p) => p.creation_time > baseline);
      if (fresh.length) {
        await savePosts(fresh, pageKey);
        await setBaseline(pageKey, pageUrl, Math.max(baseline, ...fresh.map((p) => p.creation_time)));
        for (const p of fresh) {
          console.info('NEW [%s] %s | %s', pageUrl, p.time, (p.text || '').slice(0, 120));
        }
      }
    }
  }
  await cleanupOldMedia();
}

async function main() {
  fs.writeFileSync(PID_FILE, String(process.pid), 'utf8');
  console.log(`[${new Date().toISOString()}] Facebook watcher started (PID ${process.pid}, poll every ${POLL_SECONDS}s)`);

  while (running) {
    try {
      await runCycle();
    } catch (err) {
      console.error(`[${new Date().toISOString()}] Poll error:`, err.message);
    }
    if (!running) break;
    await sleep(POLL_SECONDS * 1000);
  }
}

main().catch((err) => {
  console.error('Worker fatal error:', err);
  cleanupPid();
  process.exit(1);
});
