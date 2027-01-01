'use strict';

require('dotenv').config();
const { fetchPosts } = require('./scrape');
const { getBaseline, setBaseline, savePosts, cleanupOldMedia, getEnabledFacebookPages, pool } = require('./db');

const PAGE_URL = (process.env.FB_PAGE_URL || '').replace(/\/$/, '');

async function main() {
  try {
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
  } finally {
    await pool.end();
  }
}

main().catch((err) => {
  console.error('run-once failed:', err.message);
  process.exit(1);
});
