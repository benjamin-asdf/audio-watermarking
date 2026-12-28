// Draws the demo covers as SVG and renders them to JPEG with headless Chromium.
//   node covers.mjs <out dir>
import {mkdirSync} from 'node:fs';
import {join} from 'node:path';
import {createRequire} from 'node:module';
const {chromium} = createRequire(new URL('../e2e/package.json', import.meta.url))('playwright-core');
const out = process.argv[2];
mkdirSync(out, {recursive: true});

let seed = 7;
const rnd = (a = 1, b = 0) => { seed = (seed * 16807) % 2147483647; return b + (a - b) * (seed / 2147483647); };
const range = (n) => [...Array(n).keys()];
const wave = (y, amp, len, shift) => 'M0 ' + y + range(41).map((i) => ` L${i * 25} ${(y + amp * Math.sin(i / len + shift)).toFixed(1)}`).join('');
const type = (text, x, y, size, fill, extra = '') => `<text x="${x}" y="${y}" font-size="${size}" fill="${fill}" ${extra}>${text}</text>`;

const art = {
  tide: () => `<rect width="1000" height="1000" fill="#d9d4c7"/><circle cx="690" cy="330" r="150" fill="#e9583a"/>`
    + range(26).map((i) => `<path d="${wave(470 + i * 21, 5 + i * 1.1, 3 + i / 9, i * 0.8)}" fill="none" stroke="#1d3a4a" stroke-width="${2 + i * 0.45}"/>`).join('')
    + type('LOW TIDE', 70, 150, 92, '#1d3a4a', 'font-weight="700" letter-spacing="-3"'),
  grid: () => `<rect width="1000" height="1000" fill="#12071f"/><rect y="0" width="1000" height="560" fill="url(#g)"/><defs><linearGradient id="g" x2="0" y2="1"><stop stop-color="#12071f"/><stop offset="1" stop-color="#d1246e"/></linearGradient></defs>`
    + range(16).map((i) => { const h = rnd(380, 90); return `<rect x="${i * 64 - 10}" y="${560 - h}" width="58" height="${h}" fill="#0b0414"/>` + range(Math.floor(h / 34)).map((k) => rnd() > 0.45 ? `<rect x="${i * 64 + rnd(34, 4)}" y="${570 - h + k * 32}" width="9" height="12" fill="#ffd166"/>` : '').join(''); }).join('')
    + range(21).map((i) => `<path d="M500 560 L${(i - 10) * 220 + 500} 1000" stroke="#38e8ff" stroke-width="3"/>`).join('') + range(9).map((i) => `<path d="M0 ${560 + i * i * 6.6} H1000" stroke="#38e8ff" stroke-width="3"/>`).join('')
    + type('GRID CITY', 500, 200, 128, '#fff', 'font-weight="800" text-anchor="middle" letter-spacing="6" font-style="italic"'),
  ember: () => `<rect width="1000" height="1000" fill="#140c0a"/>` + range(260).map(() => { const y = rnd(1000), s = rnd(1); return `<circle cx="${500 + (rnd(1) - 0.5) * (260 + (1000 - y) * 0.2 + y * 0.7)}" cy="${y}" r="${1 + s * 7 * (y / 1000)}" fill="hsl(${12 + s * 30} 95% ${45 + s * 25}%)" opacity="${0.3 + 0.7 * y / 1000}"/>`; }).join('')
    + `<ellipse cx="500" cy="1010" rx="560" ry="150" fill="#ff7a1a" opacity=".55"/>` + type('EMBER', 500, 540, 210, '#fff4e6', 'text-anchor="middle" font-family="serif" letter-spacing="14"'),
  attic: () => `<rect width="1000" height="1000" fill="#e8c77d"/><path d="M0 1000 V620 L500 180 L1000 620 V1000Z" fill="#5b3a29"/><rect x="380" y="520" width="240" height="240" fill="#f7e7b9"/><path d="M500 520 V760 M380 640 H620" stroke="#5b3a29" stroke-width="18"/>`
    + range(7).map((i) => `<rect x="0" y="${800 + i * 34}" width="1000" height="6" fill="#3f271b"/>`).join('') + type('attic tapes', 60, 120, 104, '#5b3a29', 'font-family="monospace" letter-spacing="-6" font-weight="700"'),
  meadow: () => `<rect width="1000" height="1000" fill="#bfe0ea"/><path d="M0 620 Q300 480 1000 640 V1000 H0Z" fill="#6da34d"/><path d="M0 760 Q500 610 1000 800 V1000 H0Z" fill="#3f7a3a"/>`
    + range(120).map(() => { const x = rnd(1000), y = rnd(1000, 700); return `<path d="M${x} ${y} q${rnd(20, -20)} -40 ${rnd(26, -26)} -${rnd(110, 50)}" stroke="#245226" stroke-width="4" fill="none"/>` + (rnd() > 0.7 ? `<circle cx="${x}" cy="${y - 60}" r="11" fill="#fff"/>` : ''); }).join('')
    + type('Meadow', 70, 200, 170, '#fff', 'font-family="serif" font-style="italic"') + type('Lines', 70, 350, 170, '#fff', 'font-family="serif" font-style="italic"'),
  orbit: () => `<rect width="1000" height="1000" fill="#0a1024"/>` + range(200).map(() => `<circle cx="${rnd(1000)}" cy="${rnd(1000)}" r="${rnd(2.6, 0.5)}" fill="#fff" opacity="${rnd(1, 0.3)}"/>`).join('')
    + range(7).map((i) => `<ellipse cx="500" cy="500" rx="${180 + i * 52}" ry="${50 + i * 17}" fill="none" stroke="#9fb4ff" stroke-width="2" opacity="${1 - i * 0.12}" transform="rotate(-18 500 500)"/>`).join('') + `<circle cx="500" cy="500" r="130" fill="#c8d3ff"/><circle cx="545" cy="470" r="130" fill="#0a1024" opacity=".55"/>`
    + type('slow orbit', 500, 930, 74, '#c8d3ff', 'text-anchor="middle" letter-spacing="26"'),
  voice: () => `<rect width="1000" height="1000" fill="#f4f1ea"/>` + range(33).map((i) => { const h = 60 + 420 * Math.abs(Math.sin(i / 3.1)) * rnd(1, 0.5); return `<rect x="${64 + i * 27}" y="${540 - h / 2}" width="12" height="${h}" rx="6" fill="#1f5c4d"/>`; }).join('') + type('Under a voice-over', 64, 130, 88, '#1f5c4d', 'font-weight="600" letter-spacing="-3"'),
  fast: () => `<rect width="1000" height="1000" fill="#f2e205"/>` + range(12).map((i) => `<path d="M${-200 + i * 120} 1000 L${200 + i * 120} 0" stroke="#111" stroke-width="${8 + i * 6}"/>`).join('') + `<rect x="0" y="400" width="1000" height="210" fill="#f2e205"/>` + type('120+', 500, 580, 230, '#111', 'text-anchor="middle" font-weight="900" font-style="italic"'),
};
const browser = await chromium.launch({headless: true});
const page = await browser.newPage({viewport: {width: 1000, height: 1000}});
for (const [name, draw] of Object.entries(art)) {
  await page.setContent(`<style>body{margin:0}svg{display:block;font-family:sans-serif}</style><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1000 1000" width="1000" height="1000">${draw()}</svg>`);
  await page.screenshot({path: join(out, name + '.jpg'), type: 'jpeg', quality: 86});
}
await browser.close();
console.log(Object.keys(art).length + ' covers');
