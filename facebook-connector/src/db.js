'use strict';

require('dotenv').config();
const mysql = require('mysql2/promise');

const pool = mysql.createPool({
  host: process.env.DB_HOST || '127.0.0.1',
  user: process.env.DB_USER || 'root',
  password: process.env.DB_PASS || '',
  database: process.env.DB_NAME || 'channelbridge',
  waitForConnections: true,
  connectionLimit: 5,
  charset: 'utf8mb4',
});

async function isSeeded() {
  const [rows] = await pool.query('SELECT COUNT(*) AS cnt FROM fb_posts');
  return Number(rows[0]?.cnt || 0) > 0;
}

function containsLink(text) {
  if (!text) return false;
  return /(https?:\/\/|www\.)\S+/i.test(text);
}

async function ensureFacebookSource(pageUrl) {
  const [rows] = await pool.query(
    "SELECT id, exclude_link_posts FROM sources WHERE source_type = 'facebook_page' AND external_id = ? LIMIT 1",
    [pageUrl]
  );
  if (rows.length > 0) {
    return rows[0];
  }
  const [res] = await pool.execute(
    "INSERT INTO sources (name, source_type, external_id, enabled, monitoring_enabled, exclude_link_posts) VALUES (?, 'facebook_page', ?, 1, 1, 1)",
    ['Facebook Page Watcher', pageUrl]
  );
  return { id: res.insertId, exclude_link_posts: 1 };
}

async function queueForWhatsApp(source, post) {
  if (Number(source.exclude_link_posts ?? 1) === 1 && containsLink(post.content_text)) {
    return;
  }

  const contentType = post.image_url ? 'image' : 'text';
  const [postRes] = await pool.execute(
    `INSERT IGNORE INTO posts
      (source_id, external_post_id, content_text, media_url, content_type, status)
     VALUES (?, ?, ?, ?, ?, 'queued')`,
    [source.id, post.post_id, post.content_text || '', post.image_url || null, contentType]
  );

  let postDbId = postRes.insertId;
  if (!postDbId) {
    const [existing] = await pool.query(
      'SELECT id FROM posts WHERE source_id = ? AND external_post_id = ? LIMIT 1',
      [source.id, post.post_id]
    );
    postDbId = existing[0]?.id;
  }
  if (!postDbId) return;

  await pool.execute(
    `INSERT IGNORE INTO publishing_queue (post_id, destination_id, status)
     SELECT ?, r.destination_id, 'queued'
     FROM source_destination_routes r
     JOIN destinations d ON d.id = r.destination_id
     WHERE r.source_id = ?
       AND r.enabled = 1
       AND d.enabled = 1
       AND d.metadata_verified_at IS NOT NULL
       AND d.permission_verified_at IS NOT NULL`,
    [postDbId, source.id]
  );
}

async function savePosts(posts, isSeed = false) {
  if (!Array.isArray(posts) || posts.length === 0) {
    return { inserted: 0 };
  }

  const sql = `
    INSERT IGNORE INTO fb_posts
      (post_id, page_url, author_name, content_text, post_url, image_url, published_at, is_seed)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
  `;

  let inserted = 0;
  let source = null;

  for (const post of posts) {
    const [result] = await pool.execute(sql, [
      post.post_id,
      post.page_url,
      post.author_name || null,
      post.content_text || null,
      post.post_url || null,
      post.image_url || null,
      post.published_at || null,
      isSeed ? 1 : 0,
    ]);
    if (result.affectedRows > 0) {
      inserted += 1;
      if (!isSeed) {
        if (!source) {
          source = await ensureFacebookSource(post.page_url);
        }
        await queueForWhatsApp(source, post);
      }
    }
  }

  return { inserted };
}

async function cleanupOldMedia() {
  await pool.execute(
    'UPDATE fb_posts SET image_url = NULL WHERE image_url IS NOT NULL AND scraped_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)'
  );
}

module.exports = {
  pool,
  isSeeded,
  savePosts,
  cleanupOldMedia,
};
