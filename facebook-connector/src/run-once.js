'use strict';

require('dotenv').config();
const { fetchPosts } = require('./scrape');
const { savePosts, isSeeded, cleanupOldMedia, pool } = require('./db');

async function main() {
  try {
    const seeded = await isSeeded();
    const posts = await fetchPosts();
    const { inserted } = await savePosts(posts, !seeded);
    await cleanupOldMedia();
    console.log(
      `[${new Date().toISOString()}] Scraped ${posts.length} post(s), inserted ${inserted} new (seed=${!seeded})`
    );
  } finally {
    await pool.end();
  }
}

main().catch((err) => {
  console.error('run-once failed:', err.message);
  process.exit(1);
});
