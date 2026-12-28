// End-to-end test against ./up.sh: a producer sets up the shop, adds tracks, buyers buy, download,
// get refunded; exclusive licence; private files stay private. Screenshots go to out/.
//   npm install && node run.mjs
import {createHash} from 'node:crypto';
import {readFileSync, writeFileSync} from 'node:fs';
import {join} from 'node:path';
import {api, check, checkout, finish, idIn, login, mock, open, out, php, phpJson, secret, shop, shot, step, until, wav, wp} from './lib.mjs';

const run = Date.now().toString(36);
const title = `Night Drive ${run}`, second = `Paper Boats ${run}`;
const {browser, context, problems} = await open();
const admin = await (await context()).newPage();
admin.on('dialog', (d) => d.accept());
// WooCommerce celebrates the first order with a full-screen animation.
await admin.addLocatorHandler(admin.getByText("Don't show again"), (button) => button.click());

// Orders of a product page or player start at the buy link of a licence.
const buyLink = (page, licence) => page.locator('.earmark-card', {hasText: licence}).locator('.earmark-buy').first();
const trackRow = (id) => phpJson(`Earmark_Store\\Track::get(${id})`);
const salesOf = (order) => phpJson(`array_values(Earmark_Store\\Sales::of_order(${order}))`);

async function setUpShop() {
  step('Setup page');
  await mock('rules', {rules: []});
  await mock('slow', {ms: 300});
  await mock('first-versions', {});
  await mock('plan', {});
  php("Earmark_Store\\Modules::set('purchase_ids', false);"); // Left on by integration.sh.
  await login(admin);
  await admin.goto(shop + '/wp-admin/admin.php?page=earmark-store');
  await admin.fill('#earmark-key', 'emk_wrong_key_0000000000');
  await admin.getByRole('button', {name: 'Save and test connection'}).click();
  check(await admin.getByText('does not accept the API key').count() === 1, 'a wrong key is reported');
  await admin.fill('#earmark-key', secret('api/read'));
  await admin.getByRole('button', {name: 'Save and test connection'}).click();
  check(await admin.getByText('may only read').count() === 1, 'a read-only key is reported');
  await admin.fill('#earmark-key', secret('api/store'));
  await admin.fill('#earmark-artist', 'Lena Fuchs');
  const row = (name) => admin.locator('.earmark-licence-table tbody tr', {has: admin.locator('strong', {hasText: name})});
  for (const [name, price] of [['Creator', '19'], ['Commercial', '79,50'], ['Podcast', '12'], ['Exclusive', '490']]) {
    await row(name).getByRole('checkbox').first().check();
    await row(name).getByRole('textbox').fill(price);
  }
  await admin.getByRole('button', {name: 'Save and test connection'}).click();
  check(await admin.getByText('The connection to earmark works').count() === 1, 'the store key works');
  check(await admin.locator('.earmark-badge', {hasText: 'Connected'}).count() === 1, 'the page says connected');
  check(await admin.locator('.earmark-badge', {hasText: 'Protected'}).count() === 1, 'the private folder passed its test');
  const html = await admin.content();
  check(!html.includes(secret('api/store')), 'the key is not in the page');
  check(html.includes('not reviewed by earmark') && html.includes('not yet checked by a lawyer'), 'review state of licences is shown');
  await admin.goto(shop + '/wp-admin/options.php');
  check(!(await admin.content()).includes(secret('api/store')), 'the key is not on the options screen');
  await admin.goto(shop + '/wp-admin/admin.php?page=earmark-store');
  await shot(admin, '01-setup');
}

async function addTrack(name, file, publish = true, before = async () => {}) {
  await admin.goto(shop + '/wp-admin/post-new.php?post_type=product&earmark_track=1');
  await admin.fill('#title', name);
  await admin.setInputFiles('#earmark-file', file);
  await admin.getByText('is uploaded').waitFor({timeout: 120000});
  await before();
  await admin.waitForTimeout(500);
  await admin.click(publish ? '#publish' : '#save-post');
  await admin.waitForURL(/post\.php\?post=\d+/, {timeout: 60000});
  return Number(new URL(admin.url()).searchParams.get('post'));
}
const ready = (id) => until('the track to be marked', 180, async () => {
  await fetch(shop + '/?tick=' + Date.now()); // Visitors keep WP-Cron going.
  const t = trackRow(id);
  if (t.status === 'failed') throw new Error('Track failed: ' + t.error);
  return t.status === 'ready' && t;
});

async function addTracks() {
  step('Add a track');
  const fake = join(out, 'fake.wav');
  writeFileSync(fake, '<?php echo "hello, I am not audio"; ?>'.repeat(20));
  await admin.goto(shop + '/wp-admin/post-new.php?post_type=product&earmark_track=1');
  await admin.setInputFiles('#earmark-file', fake);
  await admin.getByText('whatever its name says').waitFor();
  check(true, 'a renamed non-audio file is refused');

  const master = wav('master.wav', 75, 220);
  const id = await addTrack(title, master, true, () => shot(admin, '02-track-new'));
  await shot(admin, '03-track-marking');
  const track = await ready(id);
  await admin.getByText('Marked and ready for sale').waitFor({timeout: 30000});
  check(true, 'the open editor shows "ready" without reloading');
  await admin.reload();
  await shot(admin, '04-track-ready');
  const state = await mock('state');
  const work = state.works.find((w) => w.id === track.work_id);
  check(work?.record.title === title && work.record.artist === 'Lena Fuchs', 'earmark has the record');
  const upload = state.requests.filter((r) => /\/jobs$/.test(r.path)).at(-1);
  check(upload.sha256 === createHash('sha256').update(readFileSync(master)).digest('hex'),
    `the master arrived unchanged (${(upload.bytes / 1e6).toFixed(1)} MB in pieces below nginx's 1 MB limit)`);
  check(state.jobs.length === 0, 'the remote job was deleted');
  check(!state.requests.some((r) => JSON.stringify(r.headers).includes('8105')), 'requests do not name the shop in their headers');
  const variations = phpJson(`array_map(function($v){return array($v->get_regular_price(),$v->is_purchasable());}, Earmark_Store\\Track::variations(${id}))`);
  check(Object.keys(variations).length === 4 && variations.commercial[0] === '79.50' && variations.creator[1], 'one variation per licence, purchasable');
  const id2 = await addTrack(second, wav('second.wav', 40, 330));
  await ready(id2);
  return [id, id2];
}

async function privateFiles(id) {
  step('Direct access to private files');
  const files = phpJson(`(function(){ $t = Earmark_Store\\Track::get(${id}); $f = Earmark_Store\\Storage::folder(); return array('dir'=>$f,'master'=>$t['master'],'marked'=>$t['marked'],'preview'=>Earmark_Store\\Storage::preview_url($t['preview'])); })()`);
  check(files.dir.startsWith('/var/www/html/'), 'the folder is inside the web root here, the hard case');
  const base = shop + files.dir.replace('/var/www/html', '');
  for (const name of ['master', 'marked']) {
    const r = await fetch(`${base}/${files[name]}`);
    const body = Buffer.from(await r.arrayBuffer());
    check(r.status === 403 && body.length === 0, `${name}: HTTP ${r.status}, ${body.length} bytes`);
  }
  check((await fetch(base + '/masters/')).status === 403, 'no directory listing');
  const ranged = await fetch(`${base}/${files.master}`, {headers: {Range: 'bytes=60-5000'}});
  check((await ranged.arrayBuffer()).byteLength === 0, 'nor with a range request');
  const preview = await fetch(files.preview);
  check(preview.ok && idIn(Buffer.from(await preview.arrayBuffer())) === trackRow(id).work_id, 'the public preview is the marked one');
  for (const url of ['/?earmark_file=audio&sale=1&key=0000', '/?earmark_file=audio&sale=999&key=']) {
    check((await fetch(shop + url)).status === 403, `forged download link: 403`);
  }
  for (const [method, path] of [['GET', 'status'], ['POST', 'upload'], ['POST', 'retry']]) {
    check((await fetch(`${shop}/wp-json/earmark-store/v1/tracks/${id}/${path}`, {method})).status === 401, `editor route ${path} needs a login`);
  }
}

let playlistUrl, singleUrl;
async function player([id, id2]) {
  step('Player');
  const make = (name, content) => {
    const post = wp('post', 'create', '--post_type=page', '--post_status=publish', `--post_title=${name}`, `--post_content=${content}`, '--porcelain');
    return wp('post', 'list', `--post__in=${post}`, '--post_type=page', '--field=url');
  };
  playlistUrl = make(`Music ${run}`, `<!-- wp:earmark-store/player {"ids":[${id},${id2}]} /-->`);
  singleUrl = make(`Single ${run}`, `[earmark_player ids="${id}"]`);
  const page = await (await context()).newPage();
  const foreign = [];
  page.on('request', (r) => { if (!r.url().startsWith(shop) && !/^(data|blob):/.test(r.url())) foreign.push(r.url()); });
  await page.goto(playlistUrl);
  check(await page.locator('.earmark-playlist .earmark-track').count() === 2, 'the block shows the playlist');
  await shot(page, '05-playlist');
  // Keyboard only: focus the first play button, start, seek.
  const first = page.locator('.earmark-track').first();
  await first.locator('.earmark-play').focus();
  await page.keyboard.press('Enter');
  await until('playback', 15, () => page.locator('.earmark-bar audio').evaluate((a) => !a.paused && a.currentTime > 0.3));
  check(await first.locator('.earmark-play').getAttribute('aria-label') === `Pause ${title}`, 'Enter plays; the button now says "Pause"');
  await page.keyboard.press('Tab');
  let label = await page.evaluate(() => document.activeElement.className);
  if (!label.includes('earmark-wave')) { await page.keyboard.press('Tab'); label = await page.evaluate(() => document.activeElement.className); }
  check(label.includes('earmark-wave'), 'Tab reaches the waveform');
  await page.keyboard.press('PageUp');
  check(await page.locator('.earmark-bar audio').evaluate((a) => a.currentTime > 29), 'Page Up jumps 30 s');
  check(/^0:3\d of 1:15$/.test(await first.locator('.earmark-wave').getAttribute('aria-valuetext')), 'the position is announced');
  await shot(page, '06-playlist-playing');
  await page.locator('.earmark-bar audio').evaluate((a) => { a.currentTime = a.duration - 0.3; });
  await until('the next track', 15, () => page.locator('.earmark-track').nth(1).evaluate((row) => row.classList.contains('is-playing')));
  check(true, 'the playlist goes on with the next track');
  await page.goto(singleUrl);
  check(await page.locator('.earmark-card').count() === 4, 'the shortcode shows one track with four licences');
  await shot(page, '07-single');
  await page.setViewportSize({width: 390, height: 844});
  await shot(page, '08-single-mobile');
  await page.goto(playlistUrl);
  await page.locator('.earmark-licences summary').first().click();
  await shot(page, '09-playlist-mobile');
  await page.setViewportSize({width: 1280, height: 900});
  await page.goto(phpJson(`get_permalink(${id})`));
  await shot(page, '10-product');
  check(await page.locator('.earmark-single .earmark-wave').count() === 1, 'the product page has the player');
  check(foreign.length === 0, 'no requests to other servers' + (foreign.length ? ': ' + foreign[0] : ''));
}

async function buy(licence, options = {}) {
  const page = await (await context()).newPage();
  await page.goto(options.url || singleUrl);
  await buyLink(page, licence).click();
  await checkout(page, {email: `berta.${run}@example.test`, ...options});
  await page.waitForURL(/order-received/, {timeout: 60000});
  const order = Number(page.url().match(/order-received\/(\d+)/)[1]);
  return {page, order};
}
async function download(page, link) {
  const response = await page.request.get(await link.getAttribute('href'));
  return {status: response.status(), name: response.headers()['content-disposition'], body: await response.body()};
}
async function mails(to) {
  return phpJson('get_option("earmark_dev_mail", array())').filter((m) => String(m.to).includes(to));
}

async function buyShared(id) {
  step('Purchase without purchase IDs');
  const before = (await mock('state')).requests.length;
  const {page, order} = await buy('Creator');
  await page.locator('.earmark-order').waitFor();
  await page.waitForTimeout(1200); // The theme fades between pages.
  await shot(page, '11-thankyou-shared');
  const audio = page.getByRole('link', {name: 'Download track (WAV)'}), licence = page.getByRole('link', {name: 'Download licence'});
  const got = await download(page, audio);
  const track = trackRow(id);
  check(got.status === 200 && idIn(got.body) === track.work_id, 'the buyer gets the marked file with the track ID right away');
  check(got.name.includes(`Lena Fuchs - ${title}.wav`), 'with a readable file name');
  const part = await page.request.get(await audio.getAttribute('href'), {headers: {Range: 'bytes=100-199'}});
  check(part.status() === 206 && (await part.body()).equals(got.body.subarray(100, 200)), 'interrupted downloads can be resumed');
  const text = await download(page, licence);
  check(text.body.toString().includes('Monetised videos with credit.'), 'the licence document is the one of version 1');
  check((await page.locator('.earmark-credit').textContent()).includes(`Music: Lena Fuchs – ${title}`), 'the credit line is filled in');
  check((await mock('state')).requests.length === before, 'nothing was sent to earmark');
  check(phpJson(`wc_get_order(${order})->get_status()`) === 'completed', 'the order is complete');
  const mail = (await mails('berta.' + run)).at(-1);
  check(mail?.message.includes('earmark_file=audio'), 'the order mail has the download link');

  await mock('new-version', {id: 'creator'});
  wp('eval', 'Earmark_Store\\Licences::all(true);');
  await admin.goto(`${shop}/wp-admin/post.php?post=${id}&action=edit`);
  await admin.getByText('Use version 2 for future sales').click();
  await shot(admin, '12-new-licence-version');
  await admin.click('#publish');
  await admin.waitForLoadState();
  const again = await download(page, licence);
  check(again.body.equals(text.body), 'after a new licence version the old buyer keeps version 1');
  const next = await buy('Creator');
  const v2 = await download(next.page, next.page.getByRole('link', {name: 'Download licence'}));
  check(v2.body.toString().includes('Version 2.'), 'the next buyer gets version 2');
  return {page, order, audio};
}

async function cashOnDelivery() {
  step('Cash on delivery');
  const {page, order} = await buy('Podcast', {pay: 'Cash on delivery'});
  await page.getByText('as soon as the seller has confirmed your payment').waitFor({timeout: 15000});
  const download = page.getByRole('link', {name: /^Download track/});
  check(phpJson(`wc_get_order(${order})->get_status()`) === 'processing' && salesOf(order).length === 0 && await download.count() === 0,
    'nothing is delivered before the money is there, and the buyer sees why');
  check((await mails('berta.' + run)).at(-1)?.message.includes('confirmed your payment'), 'so does the order mail');
  await admin.goto(shop + `/wp-admin/admin.php?page=wc-orders&action=edit&id=${order}`);
  check(await admin.locator('.earmark-admin-sale', {hasText: 'Waiting for payment, nothing has been delivered'}).count() === 1, 'the producer sees at the item that the order waits');
  check((await mails('producer@')).filter((m) => /needs your attention/.test(m.subject) && m.message.includes('Waiting for payment')).length === 1, 'and has got one mail about it');
  await shot(admin, '13-order-cod');
  await admin.selectOption('#order_status', 'wc-completed');
  await admin.locator('button.save_order').first().click();
  await until('the delivery', 30, () => salesOf(order)[0]?.status === 'ready');
  await page.reload();
  check(await download.count() === 1, 'after the producer has completed the order the buyer gets the track');
}

async function refund({page, order, audio}) {
  step('Refund without purchase IDs');
  await admin.goto(shop + `/wp-admin/admin.php?page=wc-orders&action=edit&id=${order}`);
  await shot(admin, '13-order-admin');
  await admin.click('button.refund-items');
  await admin.locator('input.refund_order_item_qty').first().fill('1');
  await admin.locator('input.refund_order_item_qty').first().dispatchEvent('change');
  await admin.locator('button.do-manual-refund').click();
  await until('the refund', 30, () => phpJson(`array_values(Earmark_Store\\Sales::of_order(${order}))[0]['status']`) === 'revoked');
  check((await download(page, audio)).status === 403, 'the download is closed');
  await page.reload();
  check(await page.getByText('This purchase was refunded').count() === 1, 'the buyer sees why');
}

async function buyPersonal(id) {
  step('Purchase with purchase IDs');
  php("Earmark_Store\\Modules::set('purchase_ids', true); Earmark_Store\\Settings::save(array('personal' => false));");
  await admin.goto(`${shop}/wp-admin/post.php?post=${id}&action=edit`);
  await admin.selectOption('#earmark-personal', 'yes');
  await admin.click('#publish');
  await admin.waitForLoadState();
  await mock('slow', {ms: 3000});
  await mock('rules', {rules: [{method: 'POST', path: '/purchases$', status: 503, times: 1}]});
  const {page, order} = await buy('Commercial');
  await page.waitForTimeout(1200);
  check(await page.getByText('Your personal copy is being prepared').count() === 1, 'the buyer sees that the copy is being prepared');
  await shot(page, '14-thankyou-preparing');
  await until('the first failure', 90, () => Number(salesOf(order)[0].attempts) === 1);
  check(salesOf(order)[0].status === 'preparing', 'after an outage of earmark it stays queued for a retry');
  await admin.goto(shop + `/wp-admin/admin.php?page=wc-orders&action=edit&id=${order}`);
  check(await admin.getByText('earmark is busy').count() === 1, 'the producer sees the reason');
  const link = page.getByRole('link', {name: 'Download track (WAV)'});
  await link.waitFor({timeout: 240000});
  check(true, 'the download appears on the open page after the automatic retry');
  await shot(page, '15-thankyou-personal');
  const sale = salesOf(order)[0], state = await mock('state');
  const got = await download(page, link);
  check(idIn(got.body) === sale.purchase_id && sale.purchase_id !== sale.work_id, 'the file carries the purchase ID, not the track ID');
  const purchase = state.purchases.find((p) => p.id === sale.purchase_id);
  check(purchase['buyer-id'] === sale.buyer_id && /^[0-9a-f]{32}$/.test(sale.buyer_id), 'earmark knows a random buyer ID');
  const sent = JSON.stringify(state.requests);
  check(!['Berta', 'Buyerson', 'Secret Lane', 'example.test'].some((s) => sent.includes(s)), 'no request ever contained name, address or email');
  check(state.jobs.length === 0, 'the remote job was deleted');
  const mail = (await mails('berta.' + run)).at(-1);
  check(/is ready/.test(mail.subject) && mail.message.includes(sale.token), 'the buyer got a mail when it was ready');

  step('Refund with purchase IDs');
  await admin.goto(shop + `/wp-admin/admin.php?page=wc-orders&action=edit&id=${order}`);
  await shot(admin, '16-order-personal');
  await admin.selectOption('#order_status', 'wc-refunded');
  await admin.locator('button.save_order').first().click();
  await until('the revocation at earmark', 120, async () => {
    await fetch(shop + '/?tick=' + Date.now());
    return (await mock('state')).purchases.find((p) => p.id === sale.purchase_id).revoked;
  });
  check(true, 'the purchase is revoked at earmark');
  check((await download(page, link)).status === 403, 'the download is closed');
  check(!phpJson(`Earmark_Store\\Storage::exists('${sale.file}')`), "the buyer's own copy is deleted");

  step('Final failure and manual retry');
  await mock('rules', {rules: [{method: 'POST', path: '/purchases$', status: 400, times: 1}]});
  const bad = await buy('Podcast');
  await until('the failure', 90, () => salesOf(bad.order)[0].status === 'failed');
  await bad.page.getByText('The seller has been told').waitFor({timeout: 30000});
  await shot(bad.page, '17-thankyou-failed');
  await admin.goto(shop + '/wp-admin/admin.php?page=earmark-store');
  await shot(admin, '18-setup-attention');
  check((await mails('producer@')).some((m) => /needs your attention/.test(m.subject) && m.message.includes('Not delivered')), 'the producer got a mail');
  await admin.getByRole('link', {name: 'Try again'}).first().click();
  await bad.page.getByRole('link', {name: 'Download track (WAV)'}).waitFor({timeout: 150000});
  check(true, 'after "Try again" the buyer gets the file');
  const pdf = await download(bad.page, bad.page.getByRole('link', {name: 'Download licence'}));
  check(pdf.body.toString().startsWith('%PDF-') && pdf.name.includes('.pdf'), 'a custom licence arrives as PDF');
  await mock('slow', {ms: 300});
}

async function exclusive([id, id2], earlier) {
  step('Exclusive licence');
  const other = await (await context()).newPage();
  await other.goto(playlistUrl);
  await other.locator('.earmark-licences summary').first().click();
  await buyLink(other, 'Creator').click();
  await other.waitForSelector('.wc-block-checkout__form', {timeout: 60000}); // In the cart, not ordered yet.
  const summary = other.locator('.wc-block-components-order-summary', {hasText: title}).first();
  await summary.waitFor({timeout: 30000});
  const place = other.getByRole('button', {name: /place order/i});
  check(await place.isEnabled(), 'another buyer has the track in the cart and could order it now');
  // Two buyers order the exclusive licence at the same moment.
  const pages = [];
  for (let i = 0; i < 2; i++) {
    const page = await (await context()).newPage();
    await page.goto(singleUrl);
    await buyLink(page, 'Exclusive').click();
    pages.push(page);
  }
  await Promise.all(pages.map((p, i) => checkout(p, {email: `excl${i}.${run}@example.test`})));
  await Promise.all(pages.map((p) => Promise.race([
    p.waitForURL(/order-received/, {timeout: 60000}).catch(() => {}),
    p.getByText(/Someone else is buying|sold exclusively|no longer available|cannot be purchased/).first().waitFor({timeout: 60000}).catch(() => {})])));
  const won = pages.filter((p) => /order-received/.test(p.url()));
  check(won.length === 1, `of two buyers at the same moment exactly one got it (${won.length})`);
  await shot(pages.find((p) => !won.includes(p)), '19-exclusive-refused');
  await shot(won[0], '20-exclusive-bought');
  const status = phpJson(`get_post_status(${id})`);
  check(status === 'private', 'the track has left the store');
  await other.goto(playlistUrl);
  check(await other.locator('.earmark-track').count() === 1, 'the player no longer shows it');
  const response = await other.goto(phpJson('wc_get_checkout_url()'));
  await other.getByText(new RegExp(`${title}.* has been removed from your cart because it can no longer be purchased`)).first().waitFor({timeout: 30000});
  check(response.status() === 200 && await other.getByText('Your cart is empty').count() === 1 && await place.count() === 0, 'a cart that still holds the track cannot be ordered');
  await shot(other, '21-stale-cart');
  await other.goto(playlistUrl);
  await buyLink(other, 'Creator').click();
  await other.locator('.wc-block-components-order-summary', {hasText: second}).first().waitFor({timeout: 60000});
  check(await place.isEnabled(), 'the same buyer can still order another track');
  const old = await download(earlier.page, earlier.audio);
  check(old.status === 200, 'an earlier buyer can still download');
  await admin.goto(shop + '/wp-admin/edit.php?post_type=product');
  await shot(admin, '22-products');
}

async function editor([, id2]) {
  step('Block editor');
  await admin.goto(shop + '/wp-admin/post-new.php?post_type=page');
  await admin.waitForFunction(() => window.wp?.blocks?.getBlockType('earmark-store/player'));
  // A block that is inserted before the editor has loaded its post is lost again.
  await admin.waitForFunction(() => wp.data.select('core/editor').__unstableIsEditorReady() && document.querySelector('iframe[name="editor-canvas"]'), null, {timeout: 60000});
  await admin.evaluate((id) => {
    wp.data.dispatch('core/preferences').set('core/edit-post', 'welcomeGuide', false);
    const block = wp.blocks.createBlock('earmark-store/player', {ids: [id]});
    wp.data.dispatch('core/block-editor').insertBlock(block);
    wp.data.dispatch('core/block-editor').selectBlock(block.clientId);
  }, id2);
  const frame = admin.frameLocator('iframe[name="editor-canvas"]');
  await frame.locator('.earmark-track').first().waitFor({timeout: 30000});
  await admin.keyboard.press('Escape'); // WordPress offers page patterns first.
  await admin.waitForTimeout(1000);
  await shot(admin, '23-block-editor');
  check(true, 'the block shows a preview in the editor');
}

try {
  await setUpShop();
  const ids = await addTracks();
  await privateFiles(ids[0]);
  await player(ids);
  const first = await buyShared(ids[0]);
  const kept = await buy('Podcast');
  kept.audio = kept.page.getByRole('link', {name: 'Download track (WAV)'});
  await cashOnDelivery();
  await refund(first);
  await buyPersonal(ids[0]);
  await editor(ids);
  await exclusive(ids, kept);
  check(problems.length === 0, 'no script errors' + (problems.length ? ': ' + problems.slice(0, 3).join(' | ') : ''));
} catch (e) {
  check(false, e.message.split('\n').slice(0, 6).join(' '));
  let i = 0;
  for (const c of browser.contexts()) for (const p of c.pages()) if (++i < 9) await shot(p, 'failure-' + i).catch(() => {});
}
await browser.close();
finish();
