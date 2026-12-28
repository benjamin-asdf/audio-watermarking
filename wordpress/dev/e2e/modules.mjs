// End-to-end test of modules, looks and plan limits against ./up.sh. Runs on its own or after run.mjs.
//   node modules.mjs
import {createRequire} from 'node:module';
import {readFileSync} from 'node:fs';
import {join} from 'node:path';
import {check, finish, login, mock, open, out, php, phpJson, request, secret, shop, shot, step, until, wav, wp} from './lib.mjs';

const axe = readFileSync(createRequire(import.meta.url).resolve('axe-core/axe.min.js'), 'utf8');
const run = Date.now().toString(36);
const {browser, context, problems} = await open();
const admin = await (await context({viewport: {width: 1300, height: 900}})).newPage();
admin.on('dialog', (d) => d.accept());
const E = 'Earmark_Store\\';
const adminPage = (path) => admin.goto(`${shop}/wp-admin/${path}`);
// Runs what is due in the background right away; run.mjs shows that visitors keep it going as well.
const tick = () => wp('action-scheduler', 'run', '--group=earmark-store', '--quiet');
const row = (id) => phpJson(`${E}Track::get(${id})`);
const state = () => mock('state');

// A track made without the browser: product, licences, one second of sound, marked through the mock.
function addTrack(title, {prices = {creator: '19', commercial: '79'}, tags = null, mark = true, status = 'publish'} = {}) {
  return phpJson(`(function(){
    wp_set_current_user(1);
    $p = new WC_Product_Variable(); $p->set_name('${title}'); $p->set_status('${status}'); $id = $p->save();
    ${E}Track::create($id);
    $n = ${E}Storage::new_name('masters'); $f = ${E}Storage::create($n);
    $s = ''; for ($i = 0; $i < 32000; $i++) { $s .= pack('v', (int) (9000 * sin($i / 6) * (1 + sin($i / 4000))) & 0xffff); }
    fwrite($f, 'RIFF' . pack('V', 36 + 64000) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16) . 'data' . pack('V', 64000) . $s); fclose($f);
    ${E}Track::set_master($id, $n, 'a.wav');
    ${E}Track::sync_variations($id, json_decode('${JSON.stringify(prices)}', true));
    ${tags ? `${E}Tags::store($id, json_decode('${JSON.stringify(tags)}', true));` : ''}
    ${mark ? `${E}DB::update('tracks', array('status' => 'marking'), array('product_id' => $id));
    for ($i = 0; $i < 4 && 'marking' === ${E}Track::get($id)['status']; $i++) { ${E}Track_Marking::run($id); }` : ''}
    return $id; })()`);
}
const permalink = (id) => phpJson(`get_permalink(${id})`);
const titles = (page) => page.locator('.earmark-results .earmark-title').allTextContents();
const switchModule = async (name, on) => {
  await adminPage('admin.php?page=earmark-modules');
  await admin.getByRole('button', {name: `${on ? 'Switch on' : 'Switch off'} ${name}`, exact: true}).click();
  await admin.getByText(on ? `“${name}” is on.` : `“${name}” is off.`).waitFor();
};

async function prepare() {
  await mock('rules', {rules: []});
  await mock('slow', {ms: 100});
  await mock('expire', {});
  await mock('plan', {});
  await mock('analysis', {});
  await login(admin);
  await adminPage('admin.php?page=earmark-store');
  await admin.fill('#earmark-key', secret('api/store'));
  await admin.fill('#earmark-artist', 'Lena Fuchs');
  await admin.getByRole('button', {name: 'Save and test connection'}).click();
  php(`${E}Settings::save(array('modules' => array(), 'look' => 'catalogue', 'look_custom' => array(), 'ai_auto' => true, 'personal' => false)); update_option('earmark_store_flush', 1);`);
}

async function core() {
  step('Licences in the public record');
  const many = addTrack(`Many ${run}`, {prices: {creator: '19', commercial: '79', exclusive: '490'}});
  const one = addTrack(`One ${run}`, {prices: {creator: '19'}});
  const record = async (id) => (await state()).works.find((w) => w.id === row(id).work_id).record;
  let r = await record(many);
  check(r.licences?.map((l) => l.id).join() === 'creator,commercial,exclusive' && !r.license && !r.licence, 'several licences are sent as a list, not as text');
  r = await record(one);
  check(r.licences?.map((l) => l.id).join() === 'creator' && !r.licence, 'one licence is sent as a list too, because an offer is not a grant');
  // As the previous version left it: text in the record, old schema version.
  php(`${E}Api::call('PUT', '/api/works/${row(many).work_id}', array('artist'=>'Lena Fuchs','title'=>'Many ${run}','license'=>'Licences sold at the linked page: Creator, Commercial'));
    ${E}DB::update('tracks', array('record_sha256' => 'old'), array('product_id' => ${many})); update_option('earmark_store_db_version', '1');`);
  await until('the background update of old records', 120, async () => { await tick(); return (await record(many)).licences; });
  check(!(await record(many)).license, 'after an update of the plugin old records are corrected in the background');
  const personal = phpJson(`(int) $GLOBALS['wpdb']->get_var("SELECT COUNT(*) FROM {$GLOBALS['wpdb']->prefix}earmark_tracks WHERE personal = 'yes'")`);
  check(phpJson(`${E}Modules::is_on('purchase_ids')`) === personal > 0, 'the update switches purchase IDs on only where a track uses them');
  php(`${E}Settings::save(array('modules' => array(), 'personal' => true));`);

  step('Product page');
  const page = await (await context()).newPage();
  await page.goto(permalink(many));
  check(await page.locator('.earmark-choose .earmark-card').count() === 3, 'shows a card per licence');
  check(await page.locator('table.variations, input.qty, select[name^="attribute"]').count() === 0, 'no dropdown and no quantity');
  check(/Use in YouTube videos/.test(await page.locator('.earmark-card').first().innerText()), 'the cards say what a licence allows');
  await page.locator('.earmark-card', {hasText: 'Commercial'}).locator('.earmark-buy').click();
  await page.waitForSelector('.wc-block-checkout__form, form.checkout', {timeout: 60000});
  await page.locator('.wc-block-components-order-summary, .woocommerce-checkout-review-order', {hasText: '79.00'}).first().waitFor();
  check(await page.locator('body').innerText().then((t) => t.includes('Commercial')), '"Buy" leads to the checkout with that licence');
  const other = phpJson(`(function(){ $a = new WC_Product_Attribute(); $a->set_name('Size'); $a->set_options(array('S','M')); $a->set_visible(true); $a->set_variation(true);
    $p = new WC_Product_Variable(); $p->set_name('Shirt ${run}'); $p->set_status('publish'); $p->set_attributes(array($a)); $id = $p->save();
    $v = new WC_Product_Variation(); $v->set_parent_id($id); $v->set_attributes(array('size'=>'S')); $v->set_regular_price('9'); $v->save(); WC_Product_Variable::sync($id); return get_permalink($id); })()`);
  await page.goto(other);
  check(await page.locator('table.variations, .wc-block-add-to-cart-with-options').count() > 0, 'other variable products keep the form of WooCommerce');
  await page.context().close();
  return {many, one};
}

async function plan({one}) {
  step('Limits of the plan');
  const used = (await state()).works.filter((w) => w.status === 'final').length;
  await mock('plan', {enforced: true, limit: used, 'purchase-ids': false});
  await adminPage('post-new.php?post_type=product&earmark_track=1');
  await admin.fill('#title', `Over ${run}`);
  await admin.setInputFiles('#earmark-file', wav('over.wav', 3, 300));
  await admin.getByText('is uploaded').waitFor({timeout: 60000});
  const creator = admin.locator('.earmark-licence-table tbody tr', {has: admin.locator('strong', {hasText: 'Creator'})});
  await creator.getByRole('checkbox').first().check();
  await creator.getByRole('textbox').fill('25');
  await admin.waitForTimeout(400);
  await admin.click('#publish');
  await admin.waitForURL(/post\.php\?post=\d+/, {timeout: 60000});
  const id = Number(new URL(admin.url()).searchParams.get('post'));
  await until('the refusal', 120, async () => { await tick(); return row(id).status === 'limit'; });
  await admin.reload();
  check(await admin.getByText('All marked tracks of your earmark plan are used. This track is saved').count() === 1, 'the track says why it waits');
  check(phpJson(`${E}Storage::exists(${E}Track::get(${id})['master']) && '25' === ${E}Track::variations(${id})['creator']->get_regular_price()`), 'audio, licence and price are kept');
  await adminPage('admin.php?page=earmark-store');
  check(await admin.getByText(`${used} of ${used} marked tracks used.`).count() === 1 && await admin.getByText('1 track is waiting for room in your plan.').count() === 1, 'the setup page shows usage and the waiting track');
  await shot(admin, '30-plan');
  await admin.getByRole('link', {name: 'Continue now'}).click();
  check(await admin.getByText('still has no room').count() === 1, '"Continue now" without room changes nothing');
  await mock('plan', {enforced: true, limit: used + 1, 'purchase-ids': false});
  await admin.getByRole('link', {name: 'Continue now'}).click();
  await until('marking', 120, async () => { await tick(); return row(id).status === 'ready'; });
  check(true, 'with room it is marked');
  await switchModule('Purchase IDs', true);
  check(await admin.getByText('does not include purchase IDs').count() === 1, 'the module page says that the plan has no purchase IDs');
  const sale = phpJson(`(function(){ $o = wc_create_order(); $o->set_billing_email('a@example.test'); $o->add_product(${E}Track::variations(${one})['creator']); $o->calculate_totals(); $o->payment_complete();
    $s = array_values(${E}Sales::of_order($o->get_id()))[0]; ${E}Sale_Marking::run($s['id']); $s = ${E}DB::row('sales','id',$s['id']);
    return array('status'=>$s['status'],'personal'=>$s['personal'],'same'=>$s['file']===${E}Track::get(${one})['marked'],'notes'=>wp_list_pluck(wc_get_order_notes(array('order_id'=>$o->get_id())),'content')); })()`);
  check(sale.status === 'ready' && sale.personal === '0' && sale.same, 'a buyer still gets the file, with the track ID');
  check(sale.notes.some((n) => /instead of a personal copy/.test(n)), 'and the order says so');
  await mock('plan', {});
  await switchModule('Purchase IDs', false);
  await adminPage('admin.php?page=earmark-store');
  check(await admin.locator('[name="personal"]').count() === 0, 'switched off, its setting is gone');
}

let pageBefore = 0;
async function albums() {
  step('Albums and playlists');
  check((await request(shop + '/albums/')).status === 404, 'off: there is no page for albums');
  const ids = ['Alpha', 'Beta', 'Gamma'].map((t) => addTrack(`${t} ${run}`));
  const draft = addTrack(`Hidden ${run}`, {status: 'draft'});
  await switchModule('Albums and playlists', true);
  await shot(admin, '31-modules');
  await admin.getByRole('link', {name: 'Add an album or playlist'}).click();
  await admin.fill('#title', `First Album ${run}`);
  const chosen = admin.locator('#earmark-chosen .earmark-track-name');
  for (const t of ['Alpha', 'Beta', 'Gamma', 'Hidden']) {
    await admin.fill('#earmark-find', `${t} ${run}`);
    await admin.keyboard.press('Enter');
  }
  check((await chosen.allTextContents()).join('|') === `Alpha ${run}|Beta ${run}|Gamma ${run}|Hidden ${run} (not for sale yet)`, 'tracks are found and added with the keyboard');
  await admin.getByRole('button', {name: `Move Gamma ${run} up`}).focus();
  await admin.keyboard.press('Enter');
  await admin.keyboard.press('Enter');
  check((await chosen.first().textContent()) === `Gamma ${run}` && /track 1 of 4/.test(await admin.locator('#earmark-album-say').textContent()), 'the arrows change the order and announce it');
  await admin.waitForTimeout(500);
  await admin.locator('#earmark-chosen').evaluate((list) => list.scrollIntoView({block: 'center'}));
  const from = await admin.locator('#earmark-chosen li').nth(2).locator('.earmark-grip').boundingBox(), to = await admin.locator('#earmark-chosen li').nth(1).boundingBox();
  await admin.mouse.move(from.x + 5, from.y + 5);
  await admin.mouse.down();
  await admin.mouse.move(from.x + 5, from.y - 15, {steps: 4});
  await admin.mouse.move(from.x + 5, to.y + 8, {steps: 8});
  await admin.mouse.up();
  await admin.waitForTimeout(300);
  check((await chosen.allTextContents()).slice(0, 3).join('|') === `Gamma ${run}|Beta ${run}|Alpha ${run}`, 'so does dragging (' + (await chosen.allTextContents()).join('|') + ')');
  await admin.click('#publish');
  await admin.waitForURL(/post=\d+/);
  const album = Number(new URL(admin.url()).searchParams.get('post'));
  await admin.waitForLoadState();
  check((await chosen.count()) === 4, 'the order is saved');
  await shot(admin, '32-album-edit');

  const page = await (await context()).newPage();
  const response = await page.goto(permalink(album));
  check(response.status() === 200 && (await titles(page)).join('|') === `Gamma ${run}|Beta ${run}|Alpha ${run}`, 'its page shows the tracks for sale in this order');
  check(await page.locator('.earmark-buy').count() === 6 && await page.locator('form.cart').count() === 0, 'every track has its licences; the album itself is not for sale');
  check((await page.locator('h1').allTextContents()).join() === `First Album ${run}`, 'the page has one main heading');
  await page.locator('.earmark-hero .earmark-play-all').click();
  const playing = () => page.evaluate(() => [...document.querySelectorAll('.is-playing.earmark-track')].map((r) => r.dataset.title).join());
  await until('the first track', 15, async () => (await playing()) === `Gamma ${run}`);
  check(await page.locator('.earmark-bar').isVisible(), '"Play all" starts and the bar appears');
  await until('the next track', 15, async () => (await playing()) === `Beta ${run}`);
  check(true, 'the queue goes on by itself');
  await page.getByRole('button', {name: 'Previous track'}).click();
  await page.getByRole('button', {name: /^Queue \d\/3$/}).click();
  check((await page.locator('.earmark-queue button').allTextContents()).length === 3, 'the queue can be opened');
  await shot(page, '33-album', {fullPage: false});
  pageBefore = phpJson(`(int) ${E}Settings::get('music_page')`);
  php(`${E}Settings::save(array('music_page' => 0));`);
  await adminPage('admin.php?page=earmark-look');
  await admin.getByRole('button', {name: 'Create my music page'}).click();
  const music = phpJson(`${E}Catalogue::page_url()`);
  check(music.startsWith(shop) && await admin.getByRole('link', {name: 'Open the page'}).count() === 1, 'one click creates the music page');
  await page.goto(music);
  check(await page.locator('.earmark-album-title', {hasText: `First Album ${run}`}).count() === 1, 'it shows the album');
  check(await page.locator('.earmark-filters, .earmark-search').count() === 0, 'and no search while that module is off');
  const embedded = phpJson(`get_permalink(wp_insert_post(array('post_type'=>'page','post_status'=>'publish','post_title'=>'Embedded ${run}','post_content'=>'<!-- wp:earmark-store/player {"album":${album},"look":"beats"} /-->')))`);
  await page.goto(embedded);
  check(await page.locator('.earmark-look-beats .earmark-track').count() === 3, 'the player block takes an album and a look of its own');
  await switchModule('Albums and playlists', false);
  check((await page.goto(shop + '/albums/')).status() === 404, 'switched off, the pages are gone');
  check(phpJson(`get_post_meta(${album}, '_earmark_tracks', true)`).split(',').length === 4, 'the album itself is still stored');
  await switchModule('Albums and playlists', true);
  check((await page.goto(shop + '/albums/')).status() === 200 && await page.locator('.earmark-album-title', {hasText: run}).count() === 1, 'switched on again, everything is back');
  await page.context().close();
  return {ids, music, album, draft};
}

async function tags({ids, music}) {
  step('Tags and search');
  await switchModule('Tags and search', true);
  await adminPage(`post.php?post=${ids[0]}&action=edit`);
  const field = (name) => admin.locator(`.earmark-tagfield[data-category="${name}"]`);
  await admin.getByLabel('Genre').fill(`Zither ${run}, Ambient`);
  await admin.keyboard.press('Enter');
  await admin.getByLabel('Mood').fill('Dark');
  await admin.keyboard.press('Enter');
  await admin.getByLabel('Keyword').fill('<img src=x onerror=alert(1)>Rain');
  await admin.keyboard.press('Enter');
  check((await field('genre').locator('.earmark-word').count()) === 2, 'tags are typed as words');
  await admin.getByLabel('BPM').fill('87');
  await admin.getByRole('button', {name: 'Double'}).click();
  check(await admin.getByLabel('BPM').inputValue() === '174', '"Double" doubles the tempo');
  await admin.getByRole('button', {name: 'Half'}).click();
  await admin.locator('#earmark-tags-key').selectOption('F# minor');
  await shot(admin, '34-tags');
  await admin.click('#publish');
  await admin.waitForLoadState();
  check(phpJson(`${E}Tags::of(${ids[0]})`).genre.join() === `Ambient,Zither ${run}` && row(ids[0]).bpm === '87' && row(ids[0]).music_key === 'F# minor', 'tags, BPM and key are saved');
  php(`${E}Tags::store(${ids[1]}, array('genre'=>'Ambient','mood'=>'Calm','bpm'=>120,'key'=>'C major')); ${E}Tags::store(${ids[2]}, array('genre'=>'Techno','mood'=>'Dark','bpm'=>'130','key'=>'Am'));`);

  const plain = await (await context({javaScriptEnabled: false, reducedMotion: 'reduce'})).newPage();
  await plain.goto(music);
  await plain.locator('.earmark-filters a', {hasText: `Zither ${run}`}).click();
  check((await titles(plain)).join() === `Alpha ${run}`, 'without JavaScript a tag filters through the address');
  check(await plain.locator('meta[name="robots"][content*="noindex"]').count() === 1, 'filtered pages stay out of search engines');
  check(await plain.locator('.earmark-track audio[controls]').isVisible(), 'and the browser player is there');
  await plain.locator('.earmark-chosen a', {hasText: 'Clear all'}).click();
  await plain.fill('#earmark-q', `beta ${run}`);
  await plain.locator('.earmark-search button').click();
  check((await titles(plain)).join() === `Beta ${run}`, 'text search too');
  await plain.goto(`${music}?em_bpm_min=80&em_bpm_max=125&em_q=${run}`);
  check((await titles(plain)).sort().join() === `Alpha ${run},Beta ${run}`, 'BPM range');
  await plain.goto(`${music}?em_key=A%20minor&em_q=${run}`);
  check((await titles(plain)).join() === `Gamma ${run}`, 'key');
  await plain.goto(`${music}?em_genre=no-such-tag`);
  check(await plain.getByText('No track fits all of this').count() === 1, 'an unknown tag finds nothing instead of everything');
  await plain.goto(`${music}?em_q=${encodeURIComponent('"><script>alert(1)</script>')}&em_genre[]=x&em_page=99`);
  check((await plain.content()).includes('&lt;script&gt;alert(1)') === false && !(await plain.content()).includes('"><script>alert'), 'markup in the address is harmless');
  await plain.context().close();

  const page = await (await context({viewport: {width: 1300, height: 900}})).newPage();
  await page.goto(music);
  await page.evaluate(() => { window.stillHere = true; });
  await page.locator('.earmark-results .earmark-play').first().click();
  await until('playback', 15, () => page.locator('.earmark-bar audio').evaluate((a) => a.currentTime > 0.1));
  const dark = page.locator('.earmark-filters a', {hasText: 'Dark'}).first();
  await dark.focus();
  await page.keyboard.press('Enter');
  await page.locator('.earmark-chosen').waitFor();
  const now = await titles(page);
  check(now.includes(`Alpha ${run}`) && now.includes(`Gamma ${run}`) && !now.includes(`Beta ${run}`) && page.url().includes('em_mood=dark'), 'with JavaScript the list changes, and so does the address');
  check(await page.evaluate(() => window.stillHere === true), 'without loading the page anew');
  check(await page.locator('.earmark-bar audio').evaluate((a) => ! a.paused), 'the music goes on');
  check(await page.evaluate(() => document.activeElement.dataset.earmarkFilter) === 'mood/dark', 'the keyboard focus stays on the tag');
  check(/Tracks found: \d+/.test(await page.locator('.earmark-catalogue > [role="status"]').textContent()), 'the number of hits is announced');
  await page.fill('#earmark-q', `gamma ${run}`);
  await until('the search while typing', 15, async () => (await titles(page)).join() === `Gamma ${run}`);
  check(await page.evaluate(() => document.activeElement.id) === 'earmark-q', 'search while typing keeps tag and focus');
  await page.goBack();
  await until('the previous state', 15, async () => (await titles(page)).includes(`Alpha ${run}`));
  check(await page.inputValue('#earmark-q') === '', 'the back button works');
  await page.locator('.earmark-results .earmark-play').first().waitFor();
  check(await page.locator('.earmark-results .earmark-track.is-ready').count() === (await titles(page)).length, 'new rows can be played');
  await shot(page, '35-filtered');
  await switchModule('Tags and search', false);
  await page.goto(music + '?em_mood=dark');
  check(await page.locator('.earmark-filters, .earmark-tags, .earmark-bpm').count() === 0 && (await titles(page)).length > 2, 'switched off, filters and tags are gone');
  await switchModule('Tags and search', true);
  check(phpJson(`${E}Tags::of(${ids[0]})`).mood.join() === 'Dark', 'and back again with the data');
  await page.context().close();
}

async function suggestions({music}) {
  step('Tag suggestions');
  const title = `Robot ${run}`;
  const result = (genre) => ({bpm: 61.5, key: 'Db minor', tags: [{category: 'genre', tag: genre, score: 0.9}, {category: 'mood', tag: 'secretmood', score: 0.5}, {category: 'instrument', tag: 'theremin', score: 0.4}, {category: 'evil', tag: 'x', score: 1}]});
  await mock('analysis', {[title]: result('vaporwave'), [`Bulk1 ${run}`]: result('polka'), [`Bulk2 ${run}`]: result('ska')});
  await switchModule('Tag suggestions (AI)', true);
  const id = addTrack(title);
  await until('the suggestions', 150, async () => { await tick(); return phpJson(`${E}DB::row('analysis','product_id',${id})`)?.status === 'ready'; });
  check(true, 'a new track is analysed by itself after marking');
  check((await state()).jobs.length === 0, 'the remote job was deleted');
  const visitor = await (await context()).newPage();
  await visitor.goto(music + '?em_q=' + encodeURIComponent(title));
  let html = await visitor.content();
  await visitor.goto(permalink(id));
  html += await visitor.content();
  check(!/vaporwave|secretmood|theremin/i.test(html), 'visitors see nothing of it');
  await adminPage(`post.php?post=${id}&action=edit`);
  await shot(admin, '36-suggestions');
  await admin.getByRole('button', {name: 'Take over Vaporwave'}).click();
  await admin.getByRole('button', {name: '61.5 BPM'}).click();
  await admin.getByRole('button', {name: 'Double'}).click();
  await admin.getByRole('button', {name: 'C♯ minor'}).click();
  await admin.click('#publish');
  await admin.waitForLoadState();
  const saved = phpJson(`${E}Tags::of(${id})`);
  check(saved.genre.join() === 'Vaporwave' && !saved.mood.length && !saved.instrument.length && row(id).bpm === '123' && row(id).music_key === 'C# minor', 'only what was taken over is published');
  check(phpJson(`${E}DB::row('analysis','product_id',${id})`).status === 'reviewed', 'and the track is off the list');

  const bulk = [addTrack(`Bulk1 ${run}`, {mark: true}), addTrack(`Bulk2 ${run}`)];
  await until('both', 150, async () => { await tick(); return bulk.every((b) => phpJson(`${E}DB::row('analysis','product_id',${b})`)?.status === 'ready'); });
  await adminPage('admin.php?page=earmark-suggestions');
  const line = (name) => admin.locator('.earmark-review-row', {hasText: `${name} ${run}`});
  check(!(await line('Bulk1').getByLabel('Secretmood').isChecked()) && await line('Bulk1').getByLabel('Polka').isChecked(), 'the review page starts with moods unticked');
  await line('Bulk1').getByLabel('Theremin').uncheck();
  await line('Bulk1').getByLabel('Secretmood').check();
  await line('Bulk2').getByRole('checkbox').first().uncheck();
  await shot(admin, '37-review');
  await admin.getByRole('button', {name: 'Publish for the ticked tracks'}).click();
  await admin.getByText(/Tags of \d+ tracks? published/).waitFor();
  const [a, b] = bulk.map((x) => phpJson(`${E}Tags::of(${x})`));
  check(a.genre.join() === 'Polka' && a.mood.join() === 'Secretmood' && !a.instrument.length, 'many at once: exactly the ticked tags are published');
  check(!b.genre.length && await line('Bulk2').count() === 1, 'a track without a tick stays on the list');
  await mock('analysis', {});
  php(`${E}DB::update('analysis', array('status'=>'failed','result'=>''), array('product_id'=>${bulk[1]}));`);
  await adminPage('edit.php?post_type=product&s=' + encodeURIComponent(`Bulk2 ${run}`));
  await admin.locator('#the-list input[type="checkbox"]').first().check();
  await admin.selectOption('#bulk-action-selector-top', 'earmark_analyse');
  await admin.click('#doaction');
  await admin.getByText('earmark listens to 1 track now').waitFor();
  await until('the repeated analysis', 150, async () => { await tick(); return phpJson(`${E}DB::row('analysis','product_id',${bulk[1]})`).status === 'ready'; });
  check(true, 'existing tracks can be analysed from the product list');
  await switchModule('Tag suggestions (AI)', false);
  await adminPage(`post.php?post=${bulk[1]}&action=edit`);
  check(await admin.locator('.earmark-suggested').count() === 0 && phpJson(`${E}DB::row('analysis','product_id',${bulk[1]})`).status === 'ready', 'switched off, suggestions are hidden and kept');
  await visitor.context().close();
}

async function looks({ids, music, album}) {
  step('Looks');
  await adminPage('admin.php?page=earmark-look');
  const frame = admin.frameLocator('.earmark-frame iframe');
  await frame.locator('.earmark-look-catalogue').waitFor();
  const accent = admin.locator('.earmark-look[data-look="beats"] [data-name="accent"]');
  await admin.getByLabel(/Beat store/).check();
  await frame.locator('.earmark-look-beats').waitFor();
  await accent.fill('#b3005e');
  check(await frame.locator('.earmark-store').first().evaluate((e) => getComputedStyle(e).getPropertyValue('--earmark-accent').trim()) === '#b3005e', 'the preview changes at once');
  await admin.locator('.earmark-look[data-look="beats"] [data-name="text"]').fill('#dddddd');
  check(await admin.getByText('The text is hard to read').count() === 1, 'unreadable colours are pointed out');
  await admin.locator('.earmark-look[data-look="beats"] .earmark-look-reset').click();
  await accent.fill('#b3005e');
  await shot(admin, '38-look');
  await admin.getByRole('button', {name: 'Save', exact: true}).click();
  await admin.getByText('Look saved').waitFor();
  const page = await (await context({viewport: {width: 1300, height: 900}})).newPage();
  await page.goto(music);
  check(await page.locator('.earmark-look-beats').first().evaluate((e) => e.style.getPropertyValue('--earmark-accent')) === '#b3005e', 'visitors see it after saving');
  const anonymous = await (await request(shop + '/?earmark_look_preview=artist')).text();
  check(!anonymous.includes('earmark-look-artist'), 'the preview address works for the producer only');
  php(`${E}Settings::save(array('look_custom' => array()));`);
  const theme = phpJson('get_stylesheet()');
  for (const t of [theme, 'twentytwentyone']) {
    php(`require_once ABSPATH.'wp-admin/includes/admin.php'; if (!wp_get_theme('${t}')->exists()) { require_once ABSPATH.'wp-admin/includes/class-wp-upgrader.php'; WP_Filesystem(); (new Theme_Upgrader(new Automatic_Upgrader_Skin()))->install('https://downloads.wordpress.org/theme/${t}.latest-stable.zip'); } switch_theme('${t}');`);
    for (const look of ['catalogue', 'beats', 'artist']) {
      php(`${E}Settings::save(array('look' => '${look}'));`);
      const found = [];
      for (const width of [1300, 390]) {
        await page.setViewportSize({width, height: 860});
        for (const [name, url] of [['music', music], ['album', phpJson(`get_permalink(${album})`)], ['product', permalink(ids[0])]]) {
          await page.goto(url);
          if (name === 'album') { // Bar and licence cards belong to the check.
            await page.locator('.earmark-play-all:visible').first().click();
            await page.locator('.earmark-licences summary').first().click();
          }
          await page.waitForTimeout(250);
          if (await page.evaluate(() => document.documentElement.scrollWidth > innerWidth)) found.push(`${name} ${width}: wider than the window`);
          await page.evaluate(axe);
          const result = await page.evaluate(() => window.axe.run('.earmark-store', {runOnly: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']}));
          for (const v of result.violations) found.push(`${name} ${width}: ${v.id} at ${v.nodes[0].target}`);
          for (const v of result.incomplete.filter((i) => i.id === 'color-contrast')) found.push(...v.nodes.filter((n) => !/earmark-(cover|word)/.test(n.html) && !/pseudo|overlap|obscured|background image/i.test(JSON.stringify(n.any))).slice(0, 1).map((n) => `${name} ${width}: contrast unclear at ${n.target}`));
        }
      }
      check(found.length === 0, `${look} in ${t}: accessibility (WCAG AA) and width` + (found.length ? '\n         ' + [...new Set(found)].slice(0, 6).join('\n         ') : ''));
    }
  }
  php(`switch_theme('${theme}'); ${E}Settings::save(array('look' => 'catalogue'));`);
  await page.goto(music);
  await page.keyboard.press('Tab');
  const seen = [];
  for (let i = 0; i < 120; i++) {
    const where = await page.evaluate(() => { const e = document.activeElement; return [e.className || e.tagName, getComputedStyle(e).outlineStyle, !!e.closest('.earmark-store')]; });
    if (where[2]) seen.push(where);
    await page.keyboard.press('Tab');
  }
  check(seen.length > 20 && seen.every((s) => s[1] !== 'none'), 'every element reached with Tab shows its focus');
  await page.context().close();
}

try {
  await prepare();
  const tracks = await core();
  await plan(tracks);
  const made = await albums();
  await tags(made);
  await suggestions(made);
  await looks(made);
  if (pageBefore) php(`wp_delete_post(${E}Settings::get('music_page'), true); ${E}Settings::save(array('music_page' => ${pageBefore}));`);
  const log = php(`echo (int) shell_exec("grep -c 'PHP .*earmark-store/' /tmp/wp-debug.log 2>/dev/null");`);
  check(log === '0', 'no PHP warnings from the plugin on the command line' + (log === '0' ? '' : ': ' + log));
  check(problems.length === 0, 'no script errors' + (problems.length ? ': ' + problems.slice(0, 3).join(' | ') : ''));
} catch (e) {
  check(false, e.message.split('\n').slice(0, 8).join(' '));
  let i = 0;
  for (const c of browser.contexts()) for (const p of c.pages()) if (++i < 9) await shot(p, 'modules-failure-' + i).catch(() => {});
}
await browser.close();
finish();
