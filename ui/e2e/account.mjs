// Headless browser test of licences and API keys against the mock server, at desktop and phone width.
// Needs a build (npx shadow-cljs release app) and Playwright:
//
//   NODE_PATH=<dir with playwright> node ui/e2e/account.mjs [screenshot dir]
//
// PORT (default 8103) and BASE_PATH are passed on to the mock server.
import { spawn } from 'node:child_process';
import { mkdirSync } from 'node:fs';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const { chromium } = createRequire(import.meta.url)('playwright');
const PORT = process.env.PORT || '8103';
const BASE = process.env.BASE_PATH || '';
const ROOT = `http://localhost:${PORT}${BASE}`;
const SHOTS = process.argv[2] || join(tmpdir(), 'earmark-account-shots');
const MOCK = fileURLToPath(new URL('../dev/mock-server.mjs', import.meta.url));
mkdirSync(SHOTS, { recursive: true });

// Even mock keys never reach the output: Playwright errors can quote page content.
const redact = (text) => String(text).replace(/emk_\w+/g, 'emk_<redacted>');
let failures = 0;
function ok(condition, what) {
  if (!condition) failures += 1;
  console.log(`  ${condition ? 'ok  ' : 'FAIL'} ${redact(what)}`);
}

async function startMock() {
  const child = spawn(process.execPath, [MOCK], { env: { ...process.env, PORT, BASE_PATH: BASE }, stdio: ['ignore', 'pipe', 'inherit'] });
  await new Promise((resolve, reject) => {
    child.stdout.once('data', resolve);
    child.once('exit', () => reject(new Error('mock server did not start')));
    setTimeout(() => reject(new Error('mock server: timeout')), 5000).unref();
  });
  return child;
}

const PDF = Buffer.from('%PDF-1.4\n% not a real document, only the header matters here\n\xff\xfe', 'latin1');
const file = (name, content) => ({ name, mimeType: '', buffer: Buffer.from(content) });

async function run(name, contextOptions) {
  console.log(name);
  const mock = await startMock();
  const browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({ permissions: ['clipboard-read', 'clipboard-write'], ...contextOptions });
  const page = await context.newPage();
  page.setDefaultTimeout(5000);
  const problems = [];
  // The one expected console error: Chromium logs every response with an error status.
  let expectedStatus = null;
  page.on('console', (m) => {
    if (!['error', 'warning'].includes(m.type())) return;
    if (expectedStatus && m.text().includes(`status of ${expectedStatus}`)) return;
    problems.push(m.text());
  });
  page.on('pageerror', (e) => problems.push(e.message));

  const shot = async (label) => {
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth);
    ok(!overflow, `${label}: no sideways scrolling`);
    await page.screenshot({ path: join(SHOTS, `${name}-${label}.png`), fullPage: true, mask: [page.locator('code.secret')] });
  };
  const go = (path) => page.goto(ROOT + path);
  const visible = (locator) => locator.first().waitFor().then(() => true, () => false);
  const text = (t) => page.getByText(t);
  const button = (n) => page.getByRole('button', { name: n, exact: true });
  const radio = (group, option) => page.getByRole('group', { name: group, exact: true }).getByRole('radio', { name: option, exact: true });
  const fillTerms = async () => {
    await radio('Use in YouTube videos', 'Allowed').check();
    await radio('Use in monetised videos', 'Not allowed').check();
    await radio('Use in advertising', 'Not allowed').check();
    await radio('Credit', 'Required').check();
    await page.getByLabel('Credit text (optional)').fill('Sound by {artist}');
    await radio('Exclusive', /^No/).check();
    await radio('Duration', 'Limited').check();
    await page.getByLabel('Number of months').fill('6');
  };

  try {
    await go('/licences');
    ok(await visible(text('These presets are drafts.')), 'visitor sees the presets marked as drafts');
    ok(await page.locator('.badge.draft').count() === 4, 'all four presets carry the draft label');
    ok(await page.getByRole('link', { name: 'Sign in' }).count() > 0 && await button('Add your own licence').count() === 0, 'visitor cannot add a licence');
    await go('/keys');
    ok(await visible(text('Please sign in first.')), 'keys page asks visitors to sign in');

    await go('/login#dev');
    await page.waitForURL(`${ROOT}/works`);
    await visible(text('Old Song'));
    ok(await visible(page.locator('.plan', { hasText: 'Free plan · 3 of 10 marked tracks · purchase IDs not included' })), 'plan and usage are shown');
    await shot('works');

    // Licences page
    await page.getByRole('link', { name: 'Licences', exact: true }).click();
    ok(await visible(text('Custom licence, not reviewed by earmark')), 'own licence is labelled as custom, not reviewed');
    await shot('licences');
    await button('Add your own licence').click();
    ok(await visible(text('The document is public.')) && await visible(text('the document prevails')), 'form shows both notices');
    await page.getByLabel('Name').fill('Film licence');
    await button('Save licence').click();
    ok(await page.locator(':invalid').count() > 0 && await button('Save licence').isEnabled(), 'form needs document and terms');
    await fillTerms();
    const upload = page.getByLabel(/^PDF or plain text file/);
    await upload.setInputFiles(file('contract.docx', Buffer.from([0x50, 0x4b, 3, 4, 0, 0xff, 0xfe])));
    await button('Save licence').click();
    ok(await visible(text('Please choose a PDF or a plain text file.')), 'other file types are refused');
    await upload.setInputFiles(file('big.pdf', Buffer.concat([PDF, Buffer.alloc(5 * 1024 * 1024)])));
    await button('Save licence').click();
    ok(await visible(text('The document is larger than 5 MB.')), 'documents over 5 MB are refused');
    await shot('licence-form');
    await upload.setInputFiles(file('film.pdf', PDF));
    await button('Save licence').click();
    ok(await visible(page.getByRole('status').filter({ hasText: 'Film licence, version 1' })), 'PDF licence saved');
    const film = page.locator('.card', { hasText: 'Film licence' });
    ok(await visible(film.getByText('6 months')) && await visible(film.getByText('Licence document (PDF)')), 'terms and PDF document shown');
    const download = page.waitForEvent('download');
    await film.getByRole('link').click();
    ok((await (await download).path()) !== null, 'document downloads');

    await button('New version of Podcast licence').click();
    const licenceText = page.getByLabel('Licence text');
    await page.waitForFunction(() => document.querySelector('textarea')?.value.length > 0);
    ok((await licenceText.inputValue()) === 'Podcast licence, second text.', 'new version starts from the previous text');
    await licenceText.fill('Podcast licence, third text.');
    await shot('new-version');
    await button('Save new version').click();
    ok(await visible(text('Podcast licence, version 3')), 'next version saved');
    await shot('licences-saved');

    // Deleting: refused while in use, also by an earlier version of a record
    await button('Delete Podcast licence').click();
    expectedStatus = 409;
    await button('Delete licence').click();
    ok(await visible(page.getByRole('alert').filter({ hasText: 'used by a track or a sale' })), 'a licence in use is not deleted');
    await shot('licence-delete');
    await button('Keep it').click();
    ok(await visible(button('Delete Podcast licence')) && await visible(page.getByRole('heading', { name: 'Presets' })), 'keeping it closes the question');
    expectedStatus = null;
    await button('Delete Film licence').click();
    await button('Delete licence').click();
    ok(await visible(page.getByRole('status').filter({ hasText: 'Film licence' })) && await film.count() === 0, 'an unused licence is deleted');

    // Privacy
    await page.getByRole('contentinfo').getByRole('link', { name: 'Privacy' }).click();
    ok(await visible(text('Draft.')) && await page.locator('main mark').count() > 0, 'privacy page is marked as a draft with open points');
    await shot('privacy');

    // Marking with a licence
    await go('/mark');
    const picker = page.getByLabel('Licence (optional)');
    await page.waitForFunction(() => document.querySelectorAll('select option').length > 5);
    await page.getByLabel('Artist name').fill('A$$AP {title}');
    await page.getByLabel('Track title').fill('Fresh Track');
    await picker.selectOption({ label: 'Creator, version 1 (draft)' });
    ok(await visible(text('“Music: A$$AP {title} – Fresh Track”')), 'credit text is filled in literally');
    await page.locator('.drop input').setInputFiles(file('track.flac', 'audio'));
    await shot('mark');
    await button('Mark and register').click();
    await page.getByRole('link', { name: 'View public page' }).click();
    ok(await visible(page.locator('.card .badge.draft')) && await visible(text('Creator')), 'marked work shows the preset with its draft label');
    await shot('work-preset');

    // Editing: old free text, and a licence saved in an outdated version
    await go('/w/1000000000000000001');
    ok(await visible(text('CC BY 4.0, ask before remixing')), 'old free-text licence is shown');
    await shot('work-old');
    await button('Edit record').click();
    const note = page.getByLabel('Usage note (optional, free text)');
    ok((await note.inputValue()).startsWith('CC BY'), 'old free text is editable');
    await note.fill('CC BY 4.0');
    await button('Save').click();
    ok(await visible(page.locator('dd', { hasText: /^CC BY 4\.0$/ })), 'old record saved without picking a licence');

    await go('/w/1000000000000000003');
    ok(await visible(text('version 1')) && await visible(text('12 months')), 'work page shows the version the record refers to');
    await button('Edit record').click();
    await page.waitForFunction(() => document.querySelectorAll('select option').length > 5);
    ok((await picker.locator('option:checked').textContent()) === 'Podcast licence, version 1', 'editing keeps the outdated version selected');
    await shot('edit-outdated');
    await button('Save').click();
    ok(await visible(button('Edit record')) && await visible(text('12 months')), 'saving keeps version 1');
    await button('Edit record').click();
    await page.waitForFunction(() => document.querySelectorAll('select option').length > 5);
    await picker.selectOption({ label: 'Podcast licence, version 3' });
    await button('Save').click();
    ok(await visible(text('24 months')), 'switching to the newest version works');
    await button('Edit record').click();
    await page.waitForFunction(() => document.querySelectorAll('select option').length > 5);
    await picker.selectOption('');
    await button('Save').click();
    ok(await visible(button('Edit record')) && await page.locator('.licence').count() === 0, 'licence can be removed');

    // Licences not reachable: the record stays usable
    await page.route('**/api/licences/presets', (route) => route.abort());
    await go('/mark');
    ok(await visible(text('Some licences could not be loaded')), 'picker reports a failed load');
    await page.unroute('**/api/licences/presets');
    await button('Try again').click();
    ok(await visible(page.locator('option', { hasText: 'Creator' }).first()) || await page.locator('option', { hasText: 'Creator' }).count() === 1, 'retry loads them');
    problems.splice(0, problems.length, ...problems.filter((p) => !p.includes('ERR_FAILED')));

    // Lookup
    const lookUp = async (kind) => {
      await go('/');
      await page.locator('.drop input').setInputFiles(file('clip.mp3', `mock:${kind}`));
      await page.locator('.card').waitFor();
    };
    await lookUp('purchase');
    ok(await visible(text('Its licence has not been revoked.')) && await visible(text('Track offered under')), 'purchase: own licence next to the track licence');
    const widths = await page.locator('.terms dd').evaluateAll((all) => all.map((el) => el.clientWidth));
    ok(Math.min(...widths) > 120, 'the terms have room to be read');
    await shot('lookup-purchase');
    await lookUp('same');
    ok(await page.locator('.licence').count() === 1, 'purchase with the same licence is not shown twice');
    await lookUp('revoked');
    ok(await visible(text('Licence revoked.')) && await visible(text('no longer applies to this copy')), 'revoked purchase is reported');
    await shot('lookup-revoked');
    await lookUp('preset');
    ok(await page.getByText('Individually sold copy').count() === 0, 'plain track shows no purchase');

    // API keys
    await go('/works');
    await page.getByRole('link', { name: 'API keys' }).click();
    ok(await visible(text('No keys yet.')), 'no keys at first');
    await shot('keys-empty');
    await page.getByLabel('Name').fill('My WordPress shop');
    await page.getByLabel(/^Store access/).check();
    await button('Create key').click();
    const secret = page.locator('code.secret');
    await secret.waitFor();
    const key = await secret.textContent();
    ok(/^emk_\w{20,}$/.test(key), 'new key is shown');
    await shot('key-created');
    await button('Copy key').click();
    ok(await visible(text('Copied to the clipboard.')) && (await page.evaluate(() => navigator.clipboard.readText())) === key, 'copy button copies the key');
    const withKey = (method, path) => page.evaluate(async ([url, m, k]) =>
      (await fetch(url, { method: m, headers: { Authorization: `Bearer ${k}` } })).status, [ROOT + path, method, key]);
    ok(await withKey('GET', '/api/me/works') === 200, 'the key works');
    const stored = await page.evaluate(() => JSON.stringify({ ...localStorage, ...sessionStorage }) + location.href);
    ok(!stored.includes(key), 'the key is not kept in storage or the address');
    await button('I have saved it').click();
    await secret.waitFor({ state: 'detached' });
    ok(!(await page.content()).includes(key), 'the key is gone after dismissing');
    await page.reload();
    await visible(text('My WordPress shop'));
    ok(!(await page.content()).includes(key) && await visible(text('last used')), 'after a reload only the list entry is left');

    await page.getByLabel('Name').fill('Statistics');
    await page.getByLabel(/^Read only/).check();
    await button('Create key').click();
    await button('I have saved it').click();
    await button('Revoke My WordPress shop').click();
    await shot('key-revoke');
    await button('Keep it').click();
    await button('Revoke My WordPress shop').waitFor();
    ok(await page.locator('ul.works > li').count() === 2, 'cancelling keeps the key');
    ok(await page.evaluate(() => document.activeElement.getAttribute('aria-label')) === 'Revoke My WordPress shop', 'focus returns to the button');
    // The rest with the keyboard only.
    await page.keyboard.press('Enter');
    await button('Revoke key').waitFor();
    await page.keyboard.press('Enter');
    ok(await visible(text('My WordPress shop no longer works.')) && await page.locator('ul.works > li').count() === 1, 'revoked with the keyboard');
    expectedStatus = 401;
    ok(await withKey('GET', '/api/me/works') === 401, 'the revoked key is refused');
    await shot('keys-list');

    // Expired session
    await page.evaluate(() => localStorage.setItem('wm-session', 'expired'));
    await page.reload();
    await page.waitForURL(`${ROOT}/login`);
    ok(true, 'an expired session leads to the sign-in page');
    expectedStatus = null;

    ok(problems.length === 0, `no console errors${problems.length ? `: ${problems.join(' | ')}` : ''}`);
  } finally {
    await browser.close();
    mock.kill();
    await new Promise((resolve) => { mock.once('exit', resolve); });
  }
}

// The desktop app loads the same UI inside Tauri; a stub is enough to see which pages it offers.
async function runDesktopApp() {
  console.log('desktop-app');
  const mock = await startMock();
  const browser = await chromium.launch({ headless: true });
  try {
    const page = await browser.newPage();
    page.setDefaultTimeout(5000);
    await page.addInitScript(() => {
      window.__TAURI__ = { webview: { getCurrentWebview: () => ({ onDragDropEvent: async () => () => {} }) } };
    });
    await page.goto(`${ROOT}/login#dev`);
    await page.waitForURL(`${ROOT}/works`);
    ok(await page.getByRole('link', { name: 'Licences', exact: true }).count() === 1, 'licences are offered');
    ok(await page.getByRole('link', { name: 'API keys' }).count() === 0, 'API keys are not offered');
    await page.goto(`${ROOT}/mark`);
    await page.locator('option', { hasText: 'Creator' }).waitFor({ state: 'attached' });
    ok(true, 'marking offers the licence picker');
  } finally {
    await browser.close();
    mock.kill();
    await new Promise((resolve) => { mock.once('exit', resolve); });
  }
}

try {
  await run('desktop', { viewport: { width: 1200, height: 850 } });
  await run('phone', { viewport: { width: 375, height: 740 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2 });
  await runDesktopApp();
} catch (e) {
  failures += 1;
  console.log(redact(e.stack));
}
console.log(failures ? `${failures} failed` : 'all passed', `(screenshots: ${SHOTS})`);
process.exit(failures ? 1 : 0);
