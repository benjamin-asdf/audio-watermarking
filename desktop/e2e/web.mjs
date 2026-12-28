// The YouTube page of the website build in headless Chromium against the mock server: shows stored
// results only and points to the desktop app.
// Usage: (cd ui && npx shadow-cljs release app); PLAYWRIGHT=<dir of playwright-core> node desktop/e2e/web.mjs
import { spawn } from 'node:child_process';
import { createRequire } from 'node:module';
import { mkdirSync, readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import assert from 'node:assert/strict';
const { chromium } = createRequire(import.meta.url)(process.env.PLAYWRIGHT || 'playwright-core');
const here = p => fileURLToPath(new URL(p, import.meta.url));
mkdirSync(here('out'), { recursive: true });
const server = spawn(process.execPath, [here('mock-server.mjs')], { env: { ...process.env, PORT: '8104', WEB_ROOT: here('../../server/resources/public') }, stdio: ['ignore', 'pipe', 'inherit'] });
let browser;
try {
  await new Promise((res, rej) => { server.stdout.once('data', res); server.once('exit', () => rej(new Error('mock server ended'))); });
  browser = await chromium.launch({ headless: true });
  const page = await browser.newPage({ viewport: { width: 390, height: 900 }, colorScheme: 'light' });
  const errors = [], calls = [];
  page.on('pageerror', e => errors.push(e.message));
  page.on('request', r => { if (r.url().includes('/api/')) calls.push(new URL(r.url()).pathname); });
  await page.goto('http://localhost:8104/youtube');
  // 151 different links: more than one resolve call.
  const many = Array.from({ length: 147 }, (_, i) => `https://youtu.be/many${String(i).padStart(7, '0')}`);
  await page.fill('textarea', ['https://youtu.be/stored00001', 'https://youtu.be/storedNone1', 'https://youtu.be/unknown0001', 'nonsense', ...many].join('\n'));
  await page.click('text=Check links');
  await page.waitForSelector('[data-video=stored00001]');
  const text = await page.innerText('main');
  for (const part of ['151 videos: 1 with a track, 1 without a mark, 148 not checked, 1 not a video link', 'desktop app', 'Second track',
    'No mark found. This does not mean the music is free to use.', 'Not checked yet. This does not mean the music is free to use.', 'Not a YouTube video link.'])
    assert.ok(text.includes(part), part);
  assert.equal(await page.locator('.youtube li button').count(), 0, 'no check buttons on the website');
  assert.ok(!text.includes('yt-dlp'));
  assert.deepEqual(calls, ['/api/resolve', '/api/resolve']);
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'no sideways scrolling on a phone');
  const [download] = await Promise.all([page.waitForEvent('download'), page.click('text=Export as CSV')]);
  const csv = readFileSync(await download.path(), 'utf8');
  assert.equal(csv.trim().split('\r\n').length, 153);
  assert.ok(csv.includes(`"'=HYPERLINK(`));
  assert.deepEqual(errors, []);
  await page.screenshot({ path: here('out/web-youtube.png') });
  console.log('web page: all passed');
} finally {
  await browser?.close();
  server.kill();
}
