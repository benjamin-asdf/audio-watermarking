// The shop against a real earmark server and engine: add a track, buy with and without purchase
// IDs, and look 20 s MP3 clips of the downloads up by their watermark. Run through real.sh.
//   node real.mjs <api-url> <key-file> <track.wav>
import {execFileSync} from 'node:child_process';
import {readFileSync, writeFileSync} from 'node:fs';
import {join} from 'node:path';
import {check, checkout, finish, login, open, out, php, phpJson, shop, shot, step, until, wp} from './lib.mjs';

const [api, keyFile, master] = process.argv.slice(2);
const key = readFileSync(keyFile, 'utf8').trim();
const title = `Real Track ${Date.now().toString(36)}`;
const {browser, context, problems} = await open();

async function lookup(bytes) {
  const whole = join(out, 'whole.bin'), clip = join(out, 'clip.mp3');
  writeFileSync(whole, bytes);
  execFileSync('ffmpeg', ['-v', 'error', '-y', '-ss', '30', '-t', '20', '-i', whole, '-b:a', '128k', clip]);
  return (await fetch(api + '/api/detect', {method: 'POST', body: readFileSync(clip)})).json();
}
const tick = () => fetch(shop + '/?tick=' + Date.now()); // Visitors keep WP-Cron going.
const sale = (order) => phpJson(`array_values(Earmark_Store\\Sales::of_order(${order}))`)[0];

async function buy(url, licence) {
  const page = await (await context()).newPage();
  await page.goto(url);
  await page.locator('.earmark-card', {hasText: licence}).locator('.earmark-buy').first().click();
  await checkout(page, {email: 'berta@example.test'});
  await page.waitForURL(/order-received/, {timeout: 60000});
  return {page, order: Number(page.url().match(/order-received\/(\d+)/)[1])};
}
async function downloaded(page) {
  const link = page.getByRole('link', {name: /^Download track/}).first();
  await until('the download', 180, async () => { await tick(); return link.isVisible(); });
  const r = await page.request.get(await link.getAttribute('href'));
  check(r.status() === 200, 'the buyer can download the track');
  return r.body();
}

try {
  const admin = await (await context()).newPage();
  admin.on('dialog', (d) => d.accept());
  await admin.addLocatorHandler(admin.getByText("Don't show again"), (button) => button.click());

  step('Setup with a real key');
  await login(admin);
  await admin.goto(shop + '/wp-admin/admin.php?page=earmark-store');
  await admin.fill('#earmark-key', key);
  await admin.fill('#earmark-artist', 'Lena Fuchs');
  await admin.getByRole('button', {name: 'Save and test connection'}).click();
  check(await admin.getByText('The connection to earmark works').count() === 1, 'the key works');
  const row = (name) => admin.locator('.earmark-licence-table tbody tr', {has: admin.locator('strong', {hasText: name})});
  for (const [name, price] of [['Creator', '19'], ['Commercial', '79']]) {
    await row(name).getByRole('checkbox').first().check();
    await row(name).getByRole('textbox').fill(price);
  }
  await admin.getByRole('button', {name: 'Save and test connection'}).click();
  await shot(admin, 'real-setup');

  step('Track');
  await admin.goto(shop + '/wp-admin/post-new.php?post_type=product&earmark_track=1');
  await admin.fill('#title', title);
  await admin.setInputFiles('#earmark-file', master);
  await admin.getByText('is uploaded').waitFor({timeout: 120000});
  await admin.waitForTimeout(500);
  await admin.click('#publish');
  await admin.waitForURL(/post\.php\?post=\d+/, {timeout: 60000});
  const id = Number(new URL(admin.url()).searchParams.get('post'));
  const track = await until('the track to be marked', 180, async () => {
    await tick();
    const t = phpJson(`Earmark_Store\\Track::get(${id})`);
    if (t.status === 'failed') throw new Error('Track failed: ' + t.error);
    return t.status === 'ready' && t;
  });
  check(true, 'the real engine marked the track');
  const post = wp('post', 'create', '--post_type=page', '--post_status=publish', '--post_title=Music', `--post_content=[earmark_player ids="${id}"]`, '--porcelain');
  const music = phpJson(`get_permalink(${post})`);
  const preview = Buffer.from(await (await fetch(phpJson(`Earmark_Store\\Storage::preview_url(Earmark_Store\\Track::get(${id})['preview'])`))).arrayBuffer());
  let found = await lookup(preview);
  check(found.status === 'verified' && found.work['work-id'] === String(track.work_id), 'a clip of the public preview leads to the track');
  const visitor = await (await context()).newPage();
  await visitor.goto(music);
  await shot(visitor, 'real-player');

  step('Purchase without purchase IDs');
  const shared = await buy(music, 'Creator');
  found = await lookup(await downloaded(shared.page));
  check(found.status === 'verified' && found.work['work-id'] === String(track.work_id) && !found.purchase, 'a clip of the download leads to the track');
  check(found.work.licences.map((l) => l.id).sort().join() === 'commercial,creator' && !found.work.licence, 'and shows both licences it is offered under');

  step('Purchase with purchase IDs');
  php("Earmark_Store\\Modules::set('purchase_ids', true); Earmark_Store\\Settings::save(array('personal' => false));");
  await admin.goto(`${shop}/wp-admin/post.php?post=${id}&action=edit`);
  await admin.selectOption('#earmark-personal', 'yes');
  await admin.click('#publish');
  await admin.waitForLoadState();
  const personal = await buy(music, 'Commercial');
  const copy = await downloaded(personal.page);
  found = await lookup(copy);
  check(found.status === 'verified' && found.work['work-id'] === String(track.work_id), 'a clip of the personal copy leads to the track');
  check(found.purchase?.licence?.id === 'commercial' && !found.purchase.revoked, 'and to the licence that was bought');
  check(!/berta|buyerson/i.test(JSON.stringify(found)), 'without naming the buyer');

  step('Refund');
  wp('eval', `wc_create_refund(array('order_id'=>${personal.order},'amount'=>wc_get_order(${personal.order})->get_total(),'line_items'=>array_map(function($i){return array('qty'=>1,'refund_total'=>$i->get_total());}, wc_get_order(${personal.order})->get_items())));`);
  await until('the revocation at earmark', 120, async () => { await tick(); return (await lookup(copy)).purchase?.revoked; });
  check(sale(personal.order).status === 'revoked', 'the shop and earmark both show the purchase as revoked');
  check(problems.length === 0, 'no page errors' + (problems[0] ? ': ' + problems[0] : ''));
} catch (e) {
  check(false, String(e.message).replaceAll(key, '<key>').slice(0, 600));
} finally {
  await browser.close();
  finish();
}
