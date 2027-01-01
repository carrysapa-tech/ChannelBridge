'use strict';

require('dotenv').config();
const fs = require('fs');
const path = require('path');
const { chromium } = require('playwright');

const STATE_PATH = path.resolve(__dirname, '..', 'fb-state.json');
const PAGE_URL = (process.env.FB_PAGE_URL || '').replace(/\/$/, '');
const PAGE_SLUG = PAGE_URL ? new URL(PAGE_URL).pathname.replace(/\//g, '').toLowerCase() : '';
const PAGE_ID = process.env.FB_PAGE_ID || '';

// Defect 2: reject any post not owned by the configured Page
function ownerId(p) {
  return p?.owner?.id
      || p?.actors?.[0]?.id
      || p?.story?.actors?.[0]?.id
      || null;
}

function permalink(p) {
  return p?.permalink_url || p?.url || '';
}

function belongsToPage(p, pageSlug = PAGE_SLUG, pageId = PAGE_ID) {
  if (pageId && String(ownerId(p) || '') === pageId) return true;
  const link = permalink(p).toLowerCase();
  if (link && ((pageSlug && link.includes(`/${pageSlug}/`)) || (pageId && link.includes(`/${pageId}/`)))) {
    return true;
  }
  return false; // unknown owner -> drop
}

function extractPostId(p) {
  const rawId = String(p.post_id || p.id || '');
  if (rawId.startsWith('pfbid')) return rawId;
  const match = permalink(p).match(/\/(pfbid[A-Za-z0-9]+)/);
  return match ? match[1] : rawId;
}

function isRealPost(p) {
  const id = extractPostId(p);
  return id.startsWith('pfbid') && Boolean(p.creation_time);
}

function collectStoriesFromJson(node, out, seen) {
  if (!node || typeof node !== 'object') return;
  if (Array.isArray(node)) {
    for (const item of node) collectStoriesFromJson(item, out, seen);
    return;
  }
  const id = node.post_id || node.id;
  if (typeof id === 'string' && (node.creation_time || node.permalink_url || node.actors)) {
    if (!seen.has(id)) {
      seen.add(id);
      out.push(node);
    }
  }
  for (const val of Object.values(node)) {
    if (val && typeof val === 'object') collectStoriesFromJson(val, out, seen);
  }
}

function normalizePost(p, targetUrl = PAGE_URL) {
  const id = extractPostId(p);
  const text = p?.message?.text || p?.comet_sections?.content?.story?.message?.text || '';
  const att0 = p?.attachments?.[0]?.styles?.attachment || {};
  const subNodes = att0?.all_subattachments?.nodes || att0?.subattachments?.nodes || [];
  const imageUrls = [];
  const primaryUri = att0?.media?.image?.uri || att0?.media?.photo_image?.uri;
  if (primaryUri) imageUrls.push(primaryUri);
  for (const node of subNodes) {
    const uri = node?.media?.image?.uri || node?.media?.photo_image?.uri;
    if (uri && !imageUrls.includes(uri)) imageUrls.push(uri);
  }
  const imageUrl = imageUrls[0] || null;
  const creationTime = Number(p.creation_time || 0);
  return {
    post_id: id,
    page_url: targetUrl,
    content_text: text,
    post_url: permalink(p) || null,
    image_url: imageUrl,
    image_urls: imageUrls,
    creation_time: creationTime,
    time: creationTime ? new Date(creationTime * 1000).toISOString() : '',
    text,
  };
}

async function fetchPosts(options = {}) {
  const targetUrl = (options.pageUrl || PAGE_URL).replace(/\/$/, '');
  if (!targetUrl) throw new Error('FB_PAGE_URL is not set');
  const targetSlug = new URL(targetUrl).pathname.replace(/\//g, '').toLowerCase();
  const targetId = options.pageId || (targetUrl === PAGE_URL ? PAGE_ID : '');
  if (!fs.existsSync(STATE_PATH)) throw new Error(`Missing ${STATE_PATH}. Run "npm run login" first.`);

  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({
    storageState: STATE_PATH,
    viewport: { width: 1280, height: 900 },
  });
  const page = await context.newPage();

  const raw = [];
  const seen = new Set();

  page.on('response', async (res) => {
    if (!res.url().includes('/api/graphql')) return;
    try {
      const txt = await res.text();
      for (const line of txt.split('\n')) {
        if (!line.trim()) continue;
        collectStoriesFromJson(JSON.parse(line), raw, seen);
      }
    } catch (_) {
      // ignore non-JSON chunks
    }
  });

  try {
    // Defect 1: navigate to the Page /posts/ timeline, not the home feed
    await page.goto(`${targetUrl}/posts/`, { waitUntil: 'domcontentloaded', timeout: 45000 });
    await page.waitForTimeout(4000);

    const scriptJsons = await page.evaluate(() =>
      Array.from(document.querySelectorAll('script[type="application/json"]'))
        .map((s) => s.textContent)
        .filter(Boolean)
    );
    for (const rawJson of scriptJsons) {
      try {
        collectStoriesFromJson(JSON.parse(rawJson), raw, seen);
      } catch (_) {
        // ignore malformed script JSON
      }
    }

    let rejectedLogged = 0;
    const owned = raw.filter((p) => {
      const ok = belongsToPage(p, targetSlug, targetId);
      if (!ok && rejectedLogged < 20) {
        rejectedLogged += 1;
        console.debug(`[reject] id=${p.post_id || p.id || ''} owner=${ownerId(p)} permalink=${permalink(p)}`);
      }
      return ok;
    });

    const mine = owned.filter((p) => {
      const ok = isRealPost(p);
      if (!ok && rejectedLogged < 20) {
        rejectedLogged += 1;
        console.debug(`[reject] id=${p.post_id || p.id || ''} owner=${ownerId(p)} permalink=${permalink(p)}`);
      }
      return ok;
    });

    const posts = mine.map((p) => normalizePost(p, targetUrl));
    if (options.dryRun) {
      return {
        totalRaw: raw.length,
        passedBelongsToPage: owned.length,
        passedIsRealPost: mine.length,
        posts,
      };
    }
    return posts;
  } finally {
    await context.close();
    await browser.close();
  }
}

if (require.main === module) {
  const dryRun = process.argv.includes('--dry-run');
  fetchPosts({ dryRun })
    .then((res) => {
      if (dryRun) {
        console.log(`Total raw posts found: ${res.totalRaw}`);
        console.log(`Passed belongsToPage: ${res.passedBelongsToPage}`);
        console.log(`Passed isRealPost: ${res.passedIsRealPost}`);
        console.log('First 3 surviving posts:', JSON.stringify(res.posts.slice(0, 3), null, 2));
      } else {
        console.log(JSON.stringify(res, null, 2));
      }
    })
    .catch((err) => {
      console.error('Scrape failed:', err.message);
      process.exit(1);
    });
}

module.exports = { fetchPosts, ownerId, permalink, belongsToPage, isRealPost };
