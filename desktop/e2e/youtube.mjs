// The YouTube check in the real app, start to finish, against the mock server and the fake yt-dlp.
// Runs in the container of run-youtube.sh. Exits with 1 on the first failed expectation.
import { writeFileSync, readFileSync, existsSync, readdirSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
const WD = 'http://127.0.0.1:4444', API = 'http://localhost:8104';
const wd = async (method, path, body) => {
  const r = await fetch(WD + path, { method, headers: { 'content-type': 'application/json' }, body: body && JSON.stringify(body) });
  const j = await r.json();
  if (j.value && j.value.error) throw new Error(`${path}: ${j.value.error}: ${j.value.message}`);
  return j.value;
};
let sid;
const start = async () => { sid = (await wd('POST', '/session', { capabilities: { alwaysMatch: { 'tauri:options': { application: '/app/earmark-desktop' } } } })).sessionId; };
const js = (script, ...args) => wd('POST', `/session/${sid}/execute/sync`, { script, args });
const shot = async name => writeFileSync(`/out/${name}.png`, Buffer.from(await wd('GET', `/session/${sid}/screenshot`), 'base64'));
const sleep = ms => new Promise(r => setTimeout(r, ms));
const until = async (what, f, seconds = 30) => {
  for (const end = Date.now() + seconds * 1000; Date.now() < end; await sleep(100)) { const v = await f(); if (v) return v; }
  await shot('failure').catch(() => {});
  throw new Error(`timeout: ${what}\npage: ${await js('return document.body.innerText').catch(() => '?')}`);
};
const ok = (what, cond, detail = '') => {
  console.log(`${cond ? 'ok  ' : 'FAIL'} ${what}${cond ? '' : ` ${detail}`}`);
  if (!cond) throw new Error(what);
};
const text = () => js('return document.querySelector("main").innerText');
const row = id => js('const r = document.querySelector(`[data-video="${arguments[0]}"]`); return r && r.innerText', id);
const click = label => js(`const b = [...document.querySelectorAll('button')].find(b => b.innerText.startsWith(arguments[0]));
                           if (!b || b.disabled) return false; b.click(); return true`, label);
const clickRow = id => js('document.querySelector(`[data-video="${arguments[0]}"] button`).click()', id);
const go = path => js(`history.pushState(null, '', arguments[0]); dispatchEvent(new PopStateEvent('popstate'))`, path);
const tempDirs = () => readdirSync('/tmp').filter(f => f.startsWith('earmark-youtube-'));
const calls = id => readFileSync('/fake/calls.log', 'utf8').split('\n').filter(l => l.endsWith(`v=${id}`)).length;
const runs = pid => existsSync(`/proc/${pid.trim()}`);
const pidOf = id => existsSync(`/fake/${id}.pid`) && readFileSync(`/fake/${id}.pid`, 'utf8');
const mock = path => fetch(API + path, { method: 'POST' });
const xdo = (...args) => execFileSync('xdotool', args, { encoding: 'utf8' }).trim();
// Native GTK dialog: no window manager here, so give it the focus, then type the path.
const answerDialog = async (title, path) => {
  const win = await until(`dialog ${title}`, () => { try { return xdo('search', '--onlyvisible', '--name', title).split('\n')[0]; } catch { return null; } });
  await sleep(700);
  xdo('windowfocus', win);
  await sleep(300);
  xdo('key', '--window', '0', 'ctrl+a');
  xdo('type', '--delay', '30', path);
  await sleep(500);
  xdo('key', 'Return');
};
const watch = id => `https://www.youtube.com/watch?v=${id}`;

await start();
try {
  await until('app', () => js('return !!document.querySelector("nav")'));
  await js(`window.__errs = []; addEventListener('error', e => __errs.push(e.message));
            addEventListener('unhandledrejection', e => __errs.push('rejection: ' + e.reason));`);
  await go('/youtube');
  await until('missing yt-dlp explained', async () => (await text()).includes('was not found on this computer'));
  ok('without yt-dlp: installation is explained', (await text()).includes('pipx install yt-dlp'));

  const links = [watch('stored00001'), watch('okMarked001'), 'https://youtu.be/okMarked001?t=5', watch('noMark00001'), watch('refused0001'),
    watch('noM4a000001'), watch('flaky000001'), 'https://www.youtube.com/shorts/live0000001', watch('slow0000001'), watch('-okMarked02'), 'https://example.org/x'];
  await js(`const t = document.querySelector('textarea');
            Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype, 'value').set.call(t, arguments[0]);
            t.dispatchEvent(new Event('input', { bubbles: true }));`, links.join('\n'));
  await click('Check links');
  await until('stored result', () => row('stored00001'));
  const first = await row('stored00001');
  ok('stored result is shown without a check', first.includes('Track found') && first.includes('Custom licence, not reviewed by earmark') && first.includes('Licence revoked'), first);
  const ids = await js('return [...document.querySelectorAll(".youtube section li")].map(l => l.dataset.video || "-")');
  ok('same video twice is one row', ids.length === 10, ids.join());
  ok('unknown does not mean free', (await row('okMarked001')).includes('does not mean the music is free to use'));
  ok('nothing was started yet', !existsSync('/fake/calls.log'));
  await shot('1-no-tool');

  await click('Choose the program');
  await answerDialog('Choose the yt-dlp program', '/fake/yt-dlp');
  await until('notice', async () => (await text()).includes("YouTube's terms forbid downloads"));
  ok('file picker accepts the program, then the notice about the terms appears', true);
  await shot('2-notice');
  const refusal = await wd('POST', `/session/${sid}/execute/async`, { args: [], script: `const done = arguments[0];
    __TAURI__.core.invoke('youtube_check', { videoId: 'okMarked001', job: Date.now() }).then(() => done('started'), e => done(e.kind));` });
  ok('without consent the app side refuses too', refusal === 'consent' && !existsSync('/fake/calls.log'), refusal);
  await click('I understand');
  await until('sign-in hint', async () => (await text()).includes('sign in'));
  await js(`localStorage.setItem('wm-session', 'mock-session')`);
  await go('/'); await sleep(300); await go('/youtube');
  await until('list survived the visit to another page', () => row('okMarked001'));
  await until('check button', () => click('Check 8 videos'));

  await until('slow video is being fetched', async () => (await row('slow0000001')).includes('Fetching the audio, 10 %') && pidOf('slow0000001'), 60);
  await shot('3-running');
  ok('one at a time: the last video waits', (await row('-okMarked02')).includes('Waiting') && calls('-okMarked02') === 0);
  ok('exactly one temp folder while running', tempDirs().length === 1, tempDirs().join());
  const found = await row('okMarked001');
  ok('marked video: track, artist, licence', ['Track found', 'Marked for the test', 'E2E Artist', 'Creator', 'Draft licence text'].every(s => found.includes(s)), found);
  ok('unmarked video', (await row('noMark00001')).includes('No mark found. This does not mean the music is free to use.'));
  ok("YouTube's refusal is shown, without cookie advice", (await row('refused0001')).includes('not a bot.') && !(await row('refused0001')).includes('cookies'));
  ok('no M4A is reported', (await row('noM4a000001')).includes('no M4A/AAC audio'));
  ok('live video is reported', (await row('live0000001')).includes('Live, upcoming'));

  await click('Cancel');
  await until('cancelled', async () => (await row('slow0000001')).includes('Cancelled'), 5);
  ok('cancel kills yt-dlp and its child', !runs(pidOf('slow0000001')));
  ok('cancel deletes the audio', tempDirs().length === 0, tempDirs().join());
  ok('cancel stops the rest', (await row('-okMarked02')).includes('Cancelled') && calls('-okMarked02') === 0);
  ok('the stored video was never fetched', calls('stored00001') === 0);

  await clickRow('flaky000001');
  await until('retry works', async () => (await row('flaky000001')).includes('Track found'));
  ok('retry of one link', calls('flaky000001') === 2);
  await mock('/mock/fail-next-report');
  await clickRow('-okMarked02');
  await until('report failure shown', async () => (await row('-okMarked02')).includes('could not be saved: mock failure'));
  await clickRow('-okMarked02');
  await until('second report', async () => (await row('-okMarked02')).includes('Track found'));
  ok('a failed report is repeated without a second fetch', calls('-okMarked02') === 1);
  await clickRow('okMarked001');
  await until('checked again', async () => calls('okMarked001') === 2 && (await row('okMarked001')).includes('Track found'));
  ok('check again', true);
  await mock('/mock/expire');
  await clickRow('noMark00001');
  await until('expired sign-in', async () => (await row('noMark00001')).includes('sign-in expired') && (await text()).includes('Please sign in'));
  ok('expired sign-in is explained', true);
  await js(`localStorage.setItem('wm-session', 'renewed-session')`);
  await shot('4-results');

  await click('Export as CSV');
  await answerDialog('Export results', '/out/export.csv');
  await until('saved', async () => (await text()).includes('Saved: /out/export.csv'));
  const csv = readFileSync('/out/export.csv', 'utf8');
  ok('CSV has a header, 10 videos and one more match', csv.trim().split('\r\n').length === 12, csv.trim().split('\r\n').length);
  ok('CSV cells are no formulas', csv.includes(`"'=HYPERLINK(""http://evil.invalid"";""x"")"`) && csv.includes(`"'@evil"`) && !/(^|,)"?[=@+-]/m.test(csv));

  const reports = (await (await fetch(`${API}/mock/log`)).json()).reports;
  console.log('reports:', JSON.stringify(reports));
  ok('no page errors', (await js('return __errs')).length === 0, JSON.stringify(await js('return __errs')));

  // Closing the window during a fetch.
  await go('/'); await go('/youtube');
  await until('page', () => row('slow0000001'));
  const oldPid = pidOf('slow0000001');
  await clickRow('slow0000001');
  await until('fetching again', () => pidOf('slow0000001') !== oldPid && tempDirs().length === 1);
  // Tauri's own close, the same path as the window's close button (there is no window manager here).
  await js('window.__TAURI__.window.getCurrentWindow().close()').catch(() => {});
  for (let i = 0; i < 60 && (tempDirs().length || runs(pidOf('slow0000001'))); i++) await sleep(100);
  ok('closing the window kills yt-dlp and deletes the audio', !tempDirs().length && !runs(pidOf('slow0000001')));
} finally {
  await wd('DELETE', `/session/${sid}`).catch(() => {});
}

await start();
try {
  await until('app', () => js('return !!document.querySelector("nav")'));
  await js(`localStorage.setItem('wm-session', 'renewed-session')`);
  await go('/youtube');
  await until('page', () => js('return !!document.querySelector("textarea")'));
  await sleep(1500);
  ok('program and consent are remembered', !(await js('return !!document.querySelector(".yt-setup, .yt-notice")')));
} finally {
  await wd('DELETE', `/session/${sid}`).catch(() => {});
}
console.log('all passed');
