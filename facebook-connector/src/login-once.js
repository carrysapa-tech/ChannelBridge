'use strict';

require('dotenv').config();
const path = require('path');
const readline = require('readline');
const { chromium } = require('playwright');

const STATE_PATH = path.resolve(__dirname, '..', 'fb-state.json');

async function main() {
  const browser = await chromium.launch({ headless: false });
  const context = await browser.newContext({
    viewport: { width: 1280, height: 800 },
  });
  const page = await context.newPage();

  await page.goto('https://www.facebook.com/', { waitUntil: 'domcontentloaded' });

  console.log('');
  console.log('1. Log in to Facebook manually in the opened browser window.');
  console.log('2. Complete any 2FA or checkpoint prompts.');
  console.log('3. Once your feed/profile is loaded, press ENTER here to save the session.');
  console.log('');

  const rl = readline.createInterface({
    input: process.stdin,
    output: process.stdout,
  });

  await new Promise((resolve) => {
    rl.question('Press ENTER after logging in... ', () => {
      rl.close();
      resolve();
    });
  });

  await context.storageState({ path: STATE_PATH });
  console.log(`Saved Facebook session state to ${STATE_PATH}`);

  await browser.close();
}

main().catch((err) => {
  console.error('Login helper failed:', err);
  process.exit(1);
});
