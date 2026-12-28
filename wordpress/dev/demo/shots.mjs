// Screenshots of the demo catalogue in all looks: node shots.mjs <out dir> [theme name for the file]
import {join} from 'node:path';
import {mkdirSync} from 'node:fs';
import {open, php, phpJson, shop} from '../e2e/lib.mjs';
const [out, theme = 'block-theme', only = ''] = process.argv.slice(2);
mkdirSync(out, {recursive: true});
const urls = phpJson(`array('music'=>Earmark_Store\\Catalogue::page_url(),'album'=>get_permalink(get_page_by_path('grid-city',OBJECT,'earmark_album')),'albums'=>get_post_type_archive_link('earmark_album'),'product'=>get_permalink(get_page_by_path('night-bus-128',OBJECT,'product')))`);
urls.filtered = urls.music + '?em_mood=dark&em_bpm_min=100';
const {browser, context, problems} = await open();
for (const look of ['catalogue', 'beats', 'artist'].filter((l) => !only || only.includes(l))) {
  php(`Earmark_Store\\Settings::save(array('look'=>'${look}'));`);
  for (const width of [1300, 390]) {
    const page = await (await context({viewport: {width, height: width > 400 ? 900 : 844}})).newPage();
    for (const [name, url] of Object.entries(urls)) {
      if (look === 'artist' && name === 'filtered') continue;
      await page.goto(url);
      await page.waitForTimeout(300);
      if (name === 'album') { // With the bar and one opened licence choice.
        await page.locator('.earmark-play-all:visible').first().click();
        await page.waitForTimeout(1500);
        await page.locator('.earmark-licences summary').nth(1).click();
        await page.waitForTimeout(200);
      }
      const wide = await page.evaluate(() => document.documentElement.scrollWidth - innerWidth);
      if (wide > 0) console.log(`${look} ${name} ${width}: ${wide} px too wide`);
      // Lazy pictures further down.
      await page.evaluate(async () => { for (let y = 0; y < document.body.scrollHeight; y += 600) { scrollTo(0, y); await new Promise((r) => setTimeout(r, 40)); } scrollTo(0, 0); });
      await page.waitForTimeout(name === 'product' ? 1500 : 200); // WooCommerce fades its picture in.
      await page.evaluate(() => Promise.race([new Promise((r) => setTimeout(r, 2000)), Promise.all([...document.images].map((i) => i.decode().catch(() => {})))]));
      await page.screenshot({fullPage: true}); // The first one may still miss pictures.
      await page.screenshot({path: join(out, `${look}-${name}-${width}-${theme}.png`), fullPage: true});
    }
    await page.context().close();
  }
}
php(`Earmark_Store\\Settings::save(array('look'=>'catalogue'));`);
console.log(problems.length ? problems.join('\n') : 'no script errors', shop);
await browser.close();
