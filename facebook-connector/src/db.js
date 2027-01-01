'use strict';

require('dotenv').config();
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const mysql = require('mysql2/promise');
const { isAiDuplicate } = require('./ai-dedupe');

const STORAGE_MEDIA_DIR = path.resolve(__dirname, '..', '..', 'storage', 'media');

const pool = mysql.createPool({
  host: process.env.DB_HOST || '127.0.0.1',
  user: process.env.DB_USER || 'root',
  password: process.env.DB_PASS || '',
  database: process.env.DB_NAME || 'channelbridge',
  waitForConnections: true,
  connectionLimit: 5,
  charset: 'utf8mb4',
});

// Defect 3: per-Page timestamp baseline ("new posts only")
async function getBaseline(pageId) {
  const [rows] = await pool.query(
    'SELECT baseline_time FROM fb_pages WHERE page_id = ? LIMIT 1',
    [String(pageId)]
  );
  return rows.length > 0 ? Number(rows[0].baseline_time || 0) : 0;
}

async function setBaseline(pageId, url, time) {
  await pool.execute(
    `INSERT INTO fb_pages (page_id, page_url, baseline_time, seeded_at)
     VALUES (?, ?, ?, NOW())
     ON DUPLICATE KEY UPDATE page_url = VALUES(page_url), baseline_time = VALUES(baseline_time)`,
    [String(pageId), String(url), Number(time)]
  );
}

async function downloadImageToStorage(imageUrl) {
  if (!imageUrl) return null;
  try {
    const res = await fetch(imageUrl, { redirect: 'follow' });
    if (!res.ok) return null;
    const contentType = (res.headers.get('content-type') || '').toLowerCase();
    let ext = 'jpg';
    if (contentType.includes('png')) ext = 'png';
    else if (contentType.includes('webp')) ext = 'webp';
    else if (contentType.includes('gif')) ext = 'gif';

    fs.mkdirSync(STORAGE_MEDIA_DIR, { recursive: true });
    const filename = `${crypto.randomBytes(16).toString('hex')}.${ext}`;
    fs.writeFileSync(path.join(STORAGE_MEDIA_DIR, filename), Buffer.from(await res.arrayBuffer()));
    return `storage/media/${filename}`;
  } catch (_) {
    return null;
  }
}

async function queueForWhatsApp(pageUrl, post) {
  if (/(https?:\/\/|www\.)\S+/i.test(post.content_text || '')) return;
  if (await isAiDuplicate(pool, post.content_text || '')) return;

  const [srcRows] = await pool.query(
    "SELECT id FROM sources WHERE source_type = 'facebook_page' AND external_id = ? LIMIT 1",
    [pageUrl]
  );
  if (srcRows.length === 0) return;
  const sourceId = srcRows[0].id;

  const urls = Array.isArray(post.image_urls) && post.image_urls.length > 0
    ? post.image_urls
    : (post.image_url ? [post.image_url] : []);

  const items = [];
  if (urls.length === 0) {
    items.push({ extId: post.post_id, text: post.content_text || '', mediaPath: null, type: 'text', data: null });
  } else if (urls.length === 1) {
    const localMediaPath = await downloadImageToStorage(urls[0]);
    items.push({
      extId: post.post_id,
      text: post.content_text || '',
      mediaPath: localMediaPath,
      type: localMediaPath ? 'image' : 'text',
      data: null,
    });
  } else {
    const mediaPaths = [];
    for (const url of urls.slice(0, 10)) {
      const localMediaPath = await downloadImageToStorage(url);
      if (localMediaPath) mediaPaths.push(localMediaPath);
    }
    if (mediaPaths.length > 1) {
      items.push({
        extId: post.post_id,
        text: post.content_text || '',
        mediaPath: null,
        type: 'album',
        data: JSON.stringify(mediaPaths),
      });
    } else if (mediaPaths.length === 1) {
      items.push({
        extId: post.post_id,
        text: post.content_text || '',
        mediaPath: mediaPaths[0],
        type: 'image',
        data: null,
      });
    } else {
      items.push({ extId: post.post_id, text: post.content_text || '', mediaPath: null, type: 'text', data: null });
    }
  }

  for (const item of items) {
    const [postRes] = await pool.execute(
      `INSERT IGNORE INTO posts
        (source_id, external_post_id, content_text, content_data, media_url, content_type, status)
       VALUES (?, ?, ?, ?, ?, ?, 'queued')`,
      [sourceId, item.extId, item.text, item.data, item.mediaPath, item.type]
    );
    const postDbId = postRes.insertId;
    if (!postDbId) continue;

    await pool.execute(
      `INSERT IGNORE INTO publishing_queue (post_id, destination_id, status)
       SELECT ?, r.destination_id, 'queued'
       FROM source_destination_routes r
       JOIN destinations d ON d.id = r.destination_id
       WHERE r.source_id = ? AND r.enabled = 1 AND d.enabled = 1
         AND d.metadata_verified_at IS NOT NULL AND d.permission_verified_at IS NOT NULL`,
      [postDbId, sourceId]
    );
  }
}

async function savePosts(posts, pageId) {
  if (!Array.isArray(posts) || posts.length === 0) return { inserted: 0 };

  const sql = `
    INSERT IGNORE INTO fb_posts
      (post_id, page_url, content_text, post_url, image_url, published_at, is_seed)
    VALUES (?, ?, ?, ?, ?, ?, 0)
  `;

  let inserted = 0;
  for (const post of posts) {
    const [result] = await pool.execute(sql, [
      post.post_id,
      post.page_url || String(pageId),
      post.content_text || null,
      post.post_url || null,
      post.image_url || null,
      post.creation_time ? String(post.creation_time) : null,
    ]);
    if (result.affectedRows > 0) {
      inserted += 1;
      await queueForWhatsApp(post.page_url || String(pageId), post);
    }
  }
  return { inserted };
}

async function cleanupOldMedia() {
  await pool.execute(
    'UPDATE fb_posts SET image_url = NULL WHERE image_url IS NOT NULL AND scraped_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)'
  );
}

async function getEnabledFacebookPages() {
  const [rows] = await pool.query(
    "SELECT id, name, external_id FROM sources WHERE source_type = 'facebook_page' AND enabled = 1 ORDER BY id ASC"
  );
  return rows.map((r) => ({
    sourceId: r.id,
    name: r.name,
    pageUrl: String(r.external_id || '').replace(/\/$/, ''),
  })).filter((r) => r.pageUrl !== '');
}

module.exports = {
  pool,
  getBaseline,
  setBaseline,
  savePosts,
  cleanupOldMedia,
  getEnabledFacebookPages,
};
