// The website against a real dev server and engine: sign in, upload a licence, mark a track with it,
// look a clip of the result up, check a YouTube link. Headless.
//
//   NODE_PATH=<dir with playwright> node ui/e2e/real.mjs <base-url> <server-log> <track.wav> <screenshot dir>
//
// Needs a release build of the UI and ffmpeg. Never prints the login link.
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { join } from 'node:path';
import assert from 'node:assert/strict';

const { chromium } = createRequire(import.meta.url)('playwright');
const [base, log, track, shots] = process.argv.slice(2);
mkdirSync(shots, { recursive: true });
const ok = (what) => console.log('ok    ' + what);

async function loginToken(email) {
  for (let i = 0; i < 50; i += 1) {
    const line = readFileSync(log, 'utf8').split('\n').reverse().find((l) => l.includes(email) && l.includes('/login#'));
    if (line) return line.split('/login#')[1].trim();
    await new Promise((r) => setTimeout(r, 100));
  }
  throw new Error('no login link in the server log');
}

const browser = await chromium.launch({ headless: true });
try {
  const page = await browser.newPage({ viewport: { width: 1100, height: 900 }, colorScheme: 'light' });
  page.setDefaultTimeout(60000);
  const problems = [];
  page.on('console', (m) => { if (m.type() === 'error') problems.push(m.text()); });
  page.on('pageerror', (e) => problems.push(e.message));
  const button = (name) => page.getByRole('button', { name, exact: true });
  const radio = (group, option) => page.getByRole('group', { name: group, exact: true }).getByRole('radio', { name: option, exact: true });

  const email = `web-${Date.now()}@example.invalid`;
  await page.request.post(`${base}/api/auth/request`, { data: { email } });
  const token = await loginToken(email);
  await page.goto(`${base}/login#${token}`);
  await page.waitForFunction(() => location.pathname.endsWith('/works') || [...document.querySelectorAll('button')].some((b) => /sign in|confirm/i.test(b.textContent)));
  if (!page.url().endsWith('/works')) await page.getByRole('button', { name: /sign in|confirm/i }).first().click();
  await page.waitForURL(/\/works$/);
  ok('signed in through the mailed link');

  await page.goto(`${base}/licences`);
  await button('Add your own licence').click();
  await page.getByLabel('Name').fill('Real licence');
  for (const [group, option] of [['Use in YouTube videos', 'Allowed'], ['Use in monetised videos', 'Allowed'], ['Use in advertising', 'Not allowed'], ['Credit', 'Required'], ['Exclusive', /^No/], ['Duration', 'Limited']])
    await radio(group, option).check();
  await page.getByLabel('Number of months').fill('6');
  await page.getByLabel(/^PDF or plain text file/).setInputFiles({ name: 'licence.pdf', mimeType: '', buffer: Buffer.from('%PDF-1.4\n% test') });
  await button('Save licence').click();
  await page.getByRole('status').filter({ hasText: 'Real licence, version 1' }).waitFor();
  ok('PDF licence uploaded');

  await page.goto(`${base}/mark`);
  await page.getByLabel('Artist name').fill('Test Artist');
  await page.getByLabel('Track title').fill('Real Track');
  await page.waitForFunction(() => document.querySelectorAll('select option').length > 5);
  await page.getByLabel('Licence (optional)').selectOption({ label: 'Real licence, version 1' });
  await page.locator('.drop input').setInputFiles(track);
  const download = page.waitForEvent('download');
  await button('Mark and register').click();
  const marked = join(shots, 'marked.flac');
  await (await download).saveAs(marked);
  await page.getByRole('link', { name: 'View public page' }).click();
  await page.getByText('Custom licence, not reviewed by earmark').waitFor();
  await page.getByText('6 months').waitFor();
  await page.screenshot({ path: join(shots, 'work.png'), fullPage: true });
  ok('track marked, public page shows the licence');

  await page.goto(`${base}/licences`);
  await page.locator('.plan', { hasText: /Free plan · 1 of \d+ marked tracks/ }).waitFor();
  ok('plan counts the marked track');
  await button('Delete Real licence').click();
  await button('Delete licence').click();
  await page.getByRole('alert').filter({ hasText: 'used by a track or a sale' }).waitFor();
  assert.equal(problems.length, 1, 'only the refused deletion is logged as an error');
  problems.length = 0;
  ok('licence in use cannot be deleted');

  const clip = join(shots, 'clip.mp3');
  execFileSync('ffmpeg', ['-v', 'error', '-y', '-ss', '30', '-t', '20', '-i', marked, '-b:a', '128k', clip]);
  await page.goto(`${base}/`);
  await page.locator('.drop input').setInputFiles(clip);
  await page.getByText('Real Track').first().waitFor();
  await page.getByText('Real licence').first().waitFor();
  await page.screenshot({ path: join(shots, 'lookup.png'), fullPage: true });
  ok('20 s MP3 clip leads to the track and its licence');

  await page.goto(`${base}/youtube`);
  await page.fill('textarea', 'https://youtu.be/BBBBBBBBBBB');
  await button('Check links').click();
  await page.getByText('This does not mean the music is free to use.').first().waitFor();
  ok('unknown YouTube link is not presented as free to use');

  await page.goto(`${base}/keys`);
  await page.getByRole('heading', { name: 'API keys' }).waitFor();
  assert.deepEqual(problems.map((p) => p.split('#')[0]), [], 'console errors');
  ok('no console errors');
} finally {
  await browser.close();
}
