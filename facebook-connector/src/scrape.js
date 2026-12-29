'use strict';

require('dotenv').config();
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const { chromium } = require('playwright');

const STATE_PATH = path.resolve(__dirname, '..', 'fb-state.json');

function buildFallbackPostId(pageUrl, contentText, postUrl) {
  const basis = postUrl || `${pageUrl}|${(contentText || '').slice(0, 200)}`;
  return 'fb_' + crypto.createHash('sha256').update(basis).digest('hex').slice(0, 32);
}

async function fetchPosts() {
  const pageUrl = process.env.FB_PAGE_URL;
  if (!pageUrl) {
    throw new Error('FB_PAGE_URL is not set in .env');
  }
  if (!fs.existsSync(STATE_PATH)) {
    throw new Error(`Missing ${STATE_PATH}. Run "npm run login" first.`);
  }

  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({
    storageState: STATE_PATH,
    viewport: { width: 1280, height: 900 },
  });
  const page = await context.newPage();

  try {
    await page.goto(pageUrl, { waitUntil: 'domcontentloaded', timeout: 45000 });
    await page.waitForTimeout(3000);

    // Scroll slightly to trigger lazy-loaded feed posts
    for (let i = 0; i < 2; i += 1) {
      await page.mouse.wheel(0, 1200);
      await page.waitForTimeout(1500);
    }

    const rawPosts = await page.evaluate(() => {
      let articles = Array.from(document.querySelectorAll('[role="article"]'));
      if (articles.length === 0) {
        articles = Array.from(document.querySelectorAll('div[aria-posinset]'));
      }
      const results = [];

      for (const article of articles) {
        // Extract only post text
        let textBlocks = Array.from(article.querySelectorAll('[data-ad-preview="message"]'))
          .map((el) => el.innerText.trim())
          .filter((t) => t.length > 0);

        if (textBlocks.length === 0) {
          textBlocks = Array.from(article.querySelectorAll('[dir="auto"]'))
            .map((el) => el.innerText.trim())
            .filter((t) => t.length > 0 && t !== 'Facebook');
        }

        const contentText = textBlocks.length > 0 ? [...new Set(textBlocks)].join('\n\n') : '';

        // Extract only post image (pic)
        const imgEl = Array.from(article.querySelectorAll('img')).find((img) => {
          const w = img.naturalWidth || img.width || 0;
          const h = img.naturalHeight || img.height || 0;
          return w >= 120 && h >= 120;
        });
        const imageUrl = imgEl ? imgEl.src : null;

        if (!contentText && !imageUrl) continue;

        results.push({
          author_name: null,
          content_text: contentText,
          post_url: null,
          image_url: imageUrl,
          published_at: null,
        });
      }

      return results;
    });

    const posts = rawPosts.map((item) => {
      let postId = null;
      if (item.post_url) {
        const match = item.post_url.match(/\/posts\/([^/?#]+)|\/permalink\/([^/?#]+)/);
        if (match) {
          postId = match[1] || match[2];
        }
      }
      if (!postId) {
        postId = buildFallbackPostId(pageUrl, item.content_text, item.post_url);
      }

      return {
        post_id: postId,
        page_url: pageUrl,
        author_name: item.author_name,
        content_text: item.content_text,
        post_url: item.post_url,
        image_url: item.image_url,
        published_at: item.published_at,
      };
    });

    return posts;
  } finally {
    await context.close();
    await browser.close();
  }
}

if (require.main === module) {
  fetchPosts()
    .then((posts) => {
      console.log(JSON.stringify(posts, null, 2));
    })
    .catch((err) => {
      console.error('Scrape failed:', err.message);
      process.exit(1);
    });
}

module.exports = { fetchPosts };
