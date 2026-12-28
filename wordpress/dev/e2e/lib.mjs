// Helpers for the end-to-end test: headless browser, mock API, WP-CLI, fixtures.
import {execFileSync, spawnSync} from 'node:child_process';
import {mkdirSync, readFileSync, writeFileSync} from 'node:fs';
import {homedir} from 'node:os';
import {dirname, join} from 'node:path';
import {fileURLToPath} from 'node:url';
import {chromium} from 'playwright-core';

export const here = dirname(fileURLToPath(import.meta.url));
export const out = join(here, 'out');
export const shop = 'http://localhost:8105';
export const api = 'http://localhost:8112';
const state = process.env.EARMARK_WP_STATE || join(homedir(), '.cache/earmark-wp');
export const secret = (name) => readFileSync(join(state, name), 'utf8').trim();
mkdirSync(out, {recursive: true});

let failures = 0, passed = 0;
export function check(ok, what) {
  if (ok) { passed++; console.log('  ok   ' + what); } else { failures++; console.log('  FAIL ' + what); }
}
export function finish() {
  console.log(`\n${passed} checks passed, ${failures} failed`);
  process.exitCode = failures ? 1 : 0;
}
export const step = (name) => console.log('\n' + name);

export function wp(...args) {
  const r = spawnSync(join(here, '../wp.sh'), args, {encoding: 'utf8', timeout: 180000, maxBuffer: 2 ** 26});
  if (r.status !== 0) throw new Error(`wp ${args[0]} failed: ${r.stderr.slice(-600)}`);
  return r.stdout.trim();
}
export const php = (code) => wp('eval', code);
export const phpJson = (code) => JSON.parse(php(`echo wp_json_encode(${code});`));

// The WP-CLI calls block this process, and servers close idle connections meanwhile: try once more.
export const request = (url, options) => fetch(url, options).catch(() => fetch(url, options));
export const mock = async (path, body) => (await request(api + '/_mock/' + path, body === undefined ? {}
  : {method: 'POST', body: JSON.stringify(body)})).json();

export async function until(what, seconds, probe) {
  const end = Date.now() + seconds * 1000;
  for (;;) {
    const value = await probe();
    if (value) return value;
    if (Date.now() > end) throw new Error(`Gave up waiting for ${what}`);
    await new Promise((r) => setTimeout(r, 1500));
  }
}

// Something with a visible waveform: chords with a pumping envelope.
export function wav(name, seconds, base) {
  const file = join(out, name);
  const expr = [1, 1.25, 1.5].map((m) => `0.2*sin(2*PI*${base * m}*t)`).join('+');
  execFileSync('ffmpeg', ['-v', 'error', '-y', '-f', 'lavfi', '-i',
    `aevalsrc='(${expr})*(0.35+0.65*abs(sin(PI*t/${seconds})))*(0.3+0.7*exp(-3*mod(t,0.5)))|(${expr})*0.6*(0.4+0.6*exp(-3*mod(t,0.5)))':s=44100:d=${seconds}`, file]);
  return file;
}
// The ID the mock wrote into a file ("earmark:<id>").
export function idIn(bytes, name = 'probe.bin') {
  const file = join(out, name);
  writeFileSync(file, bytes);
  const r = spawnSync('ffprobe', ['-v', 'error', '-show_entries', 'format_tags=comment', '-of', 'csv=p=0', file], {encoding: 'utf8'});
  return (r.stdout.match(/earmark:(\d+)/) || [])[1];
}

export async function open() {
  const browser = await chromium.launch({headless: true});
  const problems = [];
  const context = async (options = {}) => {
    const c = await browser.newContext({viewport: {width: 1280, height: 900}, ...options});
    c.on('weberror', (e) => problems.push(e.error().message));
    return c;
  };
  return {browser, context, problems};
}
export const shot = (page, name, options = {}) => page.screenshot({path: join(out, name + '.png'), fullPage: true, ...options});

export async function login(page) {
  await page.goto(shop + '/wp-login.php');
  await page.fill('#user_login', 'producer');
  await page.fill('#user_pass', secret('admin'));
  await page.click('#wp-submit');
  await page.waitForURL(/wp-admin/);
}

// Orders through the shop's checkout page (block checkout). Returns the page on the thank-you page.
export async function checkout(page, {email, pay = 'Test payment'}) {
  await page.waitForSelector('.wc-block-checkout__form, form.checkout', {timeout: 60000});
  await page.getByLabel('Email address').first().fill(email);
  const fields = {'First name': 'Berta', 'Last name': 'Buyerson', 'Address': 'Secret Lane 5', 'Postal code': '30159', 'City': 'Hannover'};
  for (const [label, value] of Object.entries(fields)) {
    const field = page.getByLabel(label, {exact: true}).first();
    if (await field.count()) await field.fill(value);
  }
  // The page sends the address first and may redraw the payment methods afterwards.
  const method = page.getByRole('radio', {name: pay});
  await page.waitForTimeout(2000);
  if (await method.count()) {
    await method.check();
    await page.waitForTimeout(800);
    await method.check();
  }
  await page.getByRole('button', {name: /place order/i}).click();
}
