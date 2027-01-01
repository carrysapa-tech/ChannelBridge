'use strict';

require('dotenv').config();
const { pool } = require('./db');

const PAGE_URL = (process.env.FB_PAGE_URL || '').replace(/\/$/, '');
const PAGE_SLUG = PAGE_URL ? new URL(PAGE_URL).pathname.replace(/\//g, '').toLowerCase() : '';
const PAGE_ID = process.env.FB_PAGE_ID || '';

async function main() {
  const apply = process.argv.includes('--apply');
  const dryRun = !apply;

  const [rows] = await pool.query('SELECT id, post_id, post_url FROM fb_posts');
  const toDelete = [];

  for (const row of rows) {
    const id = String(row.post_id || '');
    const link = String(row.post_url || '').toLowerCase();
    const validId = id.startsWith('pfbid');
    const validLink = Boolean(
      link && ((PAGE_SLUG && link.includes(`/${PAGE_SLUG}/`)) || (PAGE_ID && link.includes(`/${PAGE_ID}/`)))
    );
    if (!validId || !validLink) {
      toDelete.push(row.id);
    }
  }

  if (dryRun) {
    console.log(`[dry-run] Would delete ${toDelete.length} row(s); ${rows.length - toDelete.length} would remain.`);
  } else {
    let deleted = 0;
    if (toDelete.length > 0) {
      const placeholders = toDelete.map(() => '?').join(',');
      const [res] = await pool.execute(`DELETE FROM fb_posts WHERE id IN (${placeholders})`, toDelete);
      deleted = res.affectedRows;
    }
    console.log(`[apply] Deleted ${deleted} row(s); ${rows.length - deleted} remain.`);
  }

  await pool.end();
}

main().catch((err) => {
  console.error('Cleanup failed:', err.message);
  process.exit(1);
});
