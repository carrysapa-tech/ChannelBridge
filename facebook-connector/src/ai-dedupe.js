'use strict';

function shuffle(arr) {
  const copy = [...arr];
  for (let i = copy.length - 1; i > 0; i -= 1) {
    const j = Math.floor(Math.random() * (i + 1));
    [copy[i], copy[j]] = [copy[j], copy[i]];
  }
  return copy;
}

async function getAiSettings(pool) {
  const [rows] = await pool.query(
    "SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('ai_dedupe_fb_enabled', 'ai_gemini_keys')"
  );
  const map = {};
  for (const r of rows) {
    map[r.setting_key] = r.setting_value;
  }
  const enabled = map.ai_dedupe_fb_enabled === '1';
  const keys = String(map.ai_gemini_keys || '')
    .split(/[\r\n,]+/)
    .map((k) => k.trim())
    .filter(Boolean);
  return { enabled, keys };
}

async function callGemini(apiKey, newText, recentTexts) {
  const list = recentTexts.map((t, i) => `${i + 1}. ${t.slice(0, 300)}`).join('\n');
  const prompt = [
    'Compare the NEW POST against the RECENT POSTS from the last 24 hours.',
    'If the NEW POST reports the exact same news, event, or fact (even with different grammar or wording) as any recent post with >= 90% certainty, reply ONLY: DUPLICATE',
    'If it is a new event, a scoreline update (e.g. 1-0 vs 2-0), or a different story, reply ONLY: NEW',
    '',
    `NEW POST:\n${newText.slice(0, 500)}`,
    '',
    `RECENT POSTS:\n${list}`,
  ].join('\n');

  const url = `https://generativelanguage.googleapis.com/v1beta/models/gemini-2.0-flash:generateContent?key=${encodeURIComponent(apiKey)}`;
  const res = await fetch(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      contents: [{ parts: [{ text: prompt }] }],
      generationConfig: { temperature: 0, maxOutputTokens: 10 },
    }),
    signal: AbortSignal.timeout(8000),
  });

  if (!res.ok) {
    throw new Error(`HTTP ${res.status}`);
  }
  const data = await res.json();
  const reply = String(data?.candidates?.[0]?.content?.parts?.[0]?.text || '').trim().toUpperCase();
  return reply.includes('DUPLICATE');
}

async function isAiDuplicate(pool, newText) {
  if (!newText || !newText.trim()) return false;

  const { enabled, keys } = await getAiSettings(pool);
  if (!enabled || keys.length === 0) return false;

  const [recent] = await pool.query(
    `SELECT content_text
     FROM posts
     WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
       AND content_text IS NOT NULL
       AND content_text <> ''
     ORDER BY id DESC
     LIMIT 30`
  );
  if (recent.length === 0) return false;

  const normNew = newText.toLowerCase().replace(/\s+/g, ' ').trim();
  const recentTexts = [];
  for (const r of recent) {
    const t = String(r.content_text || '');
    if (t.toLowerCase().replace(/\s+/g, ' ').trim() === normNew) {
      return true;
    }
    recentTexts.push(t);
  }

  for (const key of shuffle(keys)) {
    try {
      return await callGemini(key, newText, recentTexts);
    } catch (err) {
      console.warn(`[ai-dedupe] Key failed (${err.message}), trying next key...`);
    }
  }

  return false; // fail-open if all keys fail
}

module.exports = { isAiDuplicate };
