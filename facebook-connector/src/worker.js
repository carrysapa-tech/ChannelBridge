'use strict';

require('dotenv').config();
const fs = require('fs');
const path = require('path');
const { fetchPosts } = require('./scrape');
const { savePosts, isSeeded, cleanupOldMedia, pool } = require('./db');

const PID_FILE = path.resolve(__dirname, '..', 'connector.pid');
const POLL_SECONDS = Math.max(15, Number(process.env.POLL_SECONDS || 120));

let running = true;

function sleep(ms) {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

function cleanupPid() {
  try {
    if (fs.existsSync(PID_FILE)) {
      fs.unlinkSync(PID_FILE);
    }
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

async function main() {
  fs.writeFileSync(PID_FILE, String(process.pid), 'utf8');
  console.log(`[${new Date().toISOString()}] Facebook watcher started (PID ${process.pid}, poll every ${POLL_SECONDS}s)`);

  while (running) {
    try {
      const seeded = await isSeeded();
      const posts = await fetchPosts();
      const { inserted } = await savePosts(posts, !seeded);
      await cleanupOldMedia();
      console.log(
        `[${new Date().toISOString()}] Scraped ${posts.length} post(s), inserted ${inserted} new (seed=${!seeded})`
      );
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
