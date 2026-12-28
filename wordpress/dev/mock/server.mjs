// Test double for the earmark API as described in API-store.md. Not a real marker: "marked" files
// are the input re-encoded by ffmpeg with the ID in a metadata comment ("earmark:<id>"), so a test
// can tell which ID a downloaded file carries. State lives in memory.
//
// Test controls (no auth, only reachable from the test network and localhost):
//   GET    /_mock/state            works, purchases, jobs, and every request with its JSON body
//   POST   /_mock/rules            {"rules": [{"method", "path" (regex), "status", "times"}]}: fail next calls
//   POST   /_mock/slow             {"ms": n}: how long a job stays queued
//   POST   /_mock/expire           drops all jobs, as the server does after 24 h
//   POST   /_mock/first-versions   back to version 1 of every licence
//   POST   /_mock/new-version      {"id"}: publishes the next version of a licence
import {createServer} from 'node:http';
import {createHash, randomUUID, randomInt} from 'node:crypto';
import {execFile} from 'node:child_process';
import {createReadStream, createWriteStream, mkdtempSync, readFileSync, rmSync, statSync} from 'node:fs';
import {pipeline} from 'node:stream/promises';
import {promisify} from 'node:util';
import {join} from 'node:path';

const run = promisify(execFile);
const storeKey = readFileSync('/run/keys/store', 'utf8').trim();
const readKey = readFileSync('/run/keys/read', 'utf8').trim();
const base = process.env.MOCK_PUBLIC_URL || 'http://mock:8106';
const MAX_UPLOAD = 300 * 1024 * 1024;

const works = new Map(), purchases = new Map(), jobs = new Map();
const requests = [];
let rules = [], queueMs = 300;

const sha256 = (b) => createHash('sha256').update(b).digest('hex');
const newId = () => String(randomInt(1, 2 ** 47)) + String(randomInt(1000, 9999)); // above 2^53, as string
const now = () => new Date().toISOString();

const licences = new Map(); // id → [version, …]
function addLicence(id, name, kind, fields, document) {
  const versions = licences.get(id) || [];
  const version = versions.length + 1;
  const bytes = document.type === 'pdf' ? Buffer.from(document.base64, 'base64') : Buffer.from(document.text);
  versions.push({
    bytes,
    view: {id, version, name, kind, reviewed: false, fields, 'document-type': document.type,
           'document-sha256': sha256(bytes), 'document-url': `${base}/api/licences/${id}/versions/${version}/document`},
  });
  licences.set(id, versions);
  return versions.at(-1).view;
}
const fields = (o) => ({youtube: true, monetization: false, advertising: false, credit: false, exclusive: false, 'term-months': null, ...o});
const text = (t) => ({type: 'text', text: `DRAFT, not legal advice.\n\n${t}\n`});
addLicence('free-credit', 'Free with credit', 'preset', fields({credit: true, 'credit-text': 'Music: {artist} – {title}'}), text('Free use with credit.'));
addLicence('creator', 'Creator', 'preset', fields({monetization: true, credit: true, 'credit-text': 'Music: {artist} – {title}'}), text('Monetised videos with credit.'));
addLicence('commercial', 'Commercial', 'preset', fields({monetization: true, advertising: true, 'term-months': 24}), text('Commercial use for 24 months.'));
addLicence('exclusive', 'Exclusive', 'preset', fields({monetization: true, advertising: true, exclusive: true}), text('Exclusive use.'));
const customId = '5d0c1f6e-3f0f-4a55-9d43-0b7e6f1f2a10';
addLicence(customId, 'Podcast', 'custom', fields({youtube: false, monetization: true}), {
  type: 'pdf', base64: Buffer.from('%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n').toString('base64')});

const send = (res, status, body, headers = {}) => {
  const raw = Buffer.isBuffer(body);
  res.writeHead(status, {'Content-Type': raw ? 'application/octet-stream' : 'application/json', ...headers});
  res.end(body === undefined ? '' : raw ? body : JSON.stringify(body));
};
const err = (res, status, error) => send(res, status, {error});
async function jsonBody(req) {
  const parts = [];
  for await (const c of req) parts.push(c);
  return parts.length ? JSON.parse(Buffer.concat(parts).toString()) : {};
}
const scopeOf = (req) => ({[`Bearer ${storeKey}`]: 'store', [`Bearer ${readKey}`]: 'read'})[req.headers.authorization];

const jobView = ({id, status, error, files, duration, peaks}) => ({id, status, error, files, duration, peaks});
const licenceVersion = (l) => l && licences.get(l.id)?.[l.version - 1]?.view;

async function peaksOf(file) {
  const {stdout} = await run('ffmpeg', ['-v', 'error', '-i', file, '-ac', '1', '-ar', '8000', '-f', 's16le', '-'],
    {encoding: 'buffer', maxBuffer: 2 ** 28});
  const n = Math.floor(stdout.length / 2), bucket = Math.max(1, n / 800), peaks = Array(800).fill(0);
  for (let i = 0; i < n; i++) {
    const b = Math.min(799, Math.floor(i / bucket));
    peaks[b] = Math.max(peaks[b], Math.abs(stdout.readInt16LE(i * 2)));
  }
  const max = Math.max(...peaks, 1);
  return {peaks: peaks.map((p) => p / max), duration: n / 8000};
}

async function processJob(job) {
  await new Promise((r) => setTimeout(r, queueMs));
  if (!jobs.has(job.id)) return;
  job.status = 'running';
  try {
    const tag = ['-metadata', `comment=earmark:${job.markId}`];
    job.paths.marked = join(job.dir, `marked.${job.format}`);
    await run('ffmpeg', ['-v', 'error', '-y', '-i', job.input, '-map', '0:a', ...tag, job.paths.marked]);
    if (job.preview) {
      job.paths.preview = join(job.dir, 'preview.mp3');
      await run('ffmpeg', ['-v', 'error', '-y', '-i', job.input, '-map', '0:a', '-b:a', '128k', ...tag, job.paths.preview]);
    }
    const p = await peaksOf(job.input);
    job.duration = p.duration;
    if (job.preview) job.peaks = p.peaks;
    job.files = Object.keys(job.paths);
    job.status = 'done';
    if (job.workId) works.get(job.workId).status = 'final';
  } catch (e) {
    job.status = 'failed';
    job.error = 'Could not mark this file.';
  }
  rmSync(job.input, {force: true});
}

async function submit(req, res, url, markId, extra) {
  // At most 5 jobs per account, finished ones included until they are deleted; one open job per ID.
  const open = [...jobs.values()].filter((j) => j.status !== 'failed');
  const refusal = open.some((j) => j.markId === markId) ? [409, 'a job for this ID is open']
    : open.length >= 5 ? [429, 'too many open jobs'] : null;
  if (refusal) { req.resume(); return err(res, ...refusal); }
  const entry = requests.at(-1);
  const dir = mkdtempSync('/tmp/job-'), input = join(dir, 'input');
  await pipeline(req, createWriteStream(input));
  entry.bytes = statSync(input).size;
  entry.sha256 = sha256(readFileSync(input));
  if (entry.bytes > MAX_UPLOAD) return err(res, 413, 'file too large');
  const format = url.searchParams.get('format') || 'flac';
  if (!['flac', 'wav'].includes(format)) return err(res, 400, 'bad format');
  const job = {id: randomUUID(), status: 'queued', error: null, files: [], duration: null, peaks: null,
               dir, input, format, markId, paths: {}, ...extra};
  jobs.set(job.id, job);
  processJob(job);
  send(res, 202, jobView(job));
}

async function handle(req, res) {
  const url = new URL(req.url, base), path = url.pathname, method = req.method;
  const is = (m, re) => (method === m ? path.match(re) : null);
  let m;

  if (is('GET', /^\/_mock\/state$/)) {
    return send(res, 200, {works: [...works.values()], purchases: [...purchases.values()],
                           jobs: [...jobs.values()].map((j) => ({...jobView(j), markId: j.markId})), requests});
  }
  if (is('POST', /^\/_mock\/rules$/)) { rules = (await jsonBody(req)).rules; return send(res, 200, {}); }
  if (is('POST', /^\/_mock\/slow$/)) { queueMs = (await jsonBody(req)).ms; return send(res, 200, {}); }
  if (is('POST', /^\/_mock\/first-versions$/)) { licences.forEach((v) => v.splice(1)); return send(res, 200, {}); }
  if (is('POST', /^\/_mock\/expire$/)) { jobs.clear(); return send(res, 200, {}); }
  if (is('POST', /^\/_mock\/new-version$/)) {
    const l = licences.get((await jsonBody(req)).id).at(-1).view;
    return send(res, 201, addLicence(l.id, l.name, l.kind, l.fields, text(`Version ${l.version + 1}.`)));
  }

  // Headers without the key, so that tests can check that no buyer data is sent.
  const {authorization, ...headers} = req.headers;
  const entry = {method, path, query: url.search, headers};
  requests.push(entry);
  const rule = rules.find((r) => r.times > 0 && r.method === method && new RegExp(r.path).test(path));
  if (rule) { rule.times--; req.resume(); return err(res, rule.status, 'injected failure'); }

  if (is('GET', /^\/api\/licences\/presets$/)) {
    return send(res, 200, {licences: [...licences.values()].map((v) => v.at(-1).view).filter((l) => l.kind === 'preset')});
  }
  if ((m = is('GET', /^\/api\/licences\/([\w-]+)$/))) {
    const l = licences.get(m[1]);
    return l ? send(res, 200, l.at(-1).view) : err(res, 404, 'not found');
  }
  if ((m = is('GET', /^\/api\/licences\/([\w-]+)\/versions\/(\d+)(\/document)?$/))) {
    const l = licences.get(m[1])?.[m[2] - 1];
    if (!l) return err(res, 404, 'not found');
    return m[3] ? send(res, 200, l.bytes, {'Content-Disposition': 'attachment; filename="licence"'}) : send(res, 200, l.view);
  }

  const scope = scopeOf(req);
  if (!scope) { req.resume(); return err(res, 401, 'login required'); }
  if (scope === 'read' && method !== 'GET') { req.resume(); return err(res, 403, 'this key may only read'); }

  if (is('GET', /^\/api\/me\/licences$/)) {
    return send(res, 200, {licences: [...licences.values()].map((v) => v.at(-1).view).filter((l) => l.kind === 'custom')});
  }
  if (is('POST', /^\/api\/works$/) || (m = is('PUT', /^\/api\/works\/(\d+)$/))) {
    const record = await jsonBody(req);
    entry.body = record;
    const known = ['artist', 'title', 'isrc', 'links', 'contact', 'license', 'licence'];
    if (!record.artist || !record.title || Object.keys(record).some((k) => !known.includes(k)) ||
        (record.licence && Object.keys(record.licence).length !== 2)) return err(res, 400, 'invalid record');
    if (record.licence && !licenceVersion(record.licence)) return err(res, 422, 'unknown licence');
    if (m) {
      const w = works.get(m[1]);
      if (!w) return err(res, 404, 'not found');
      w.record = record; w.version++;
      return send(res, 200, {version: w.version});
    }
    const w = {id: newId(), status: 'pending', record, version: 1};
    works.set(w.id, w);
    return send(res, 201, {'work-id': w.id, 'payload-hex': sha256(w.id).slice(0, 32), engine: 'mock', bits: 128});
  }
  if ((m = is('POST', /^\/api\/works\/(\d+)\/jobs$/))) {
    if (!works.has(m[1])) { req.resume(); return err(res, 404, 'not found'); }
    if (works.get(m[1]).status === 'final') { req.resume(); return err(res, 409, 'work is final'); }
    return submit(req, res, url, m[1], {workId: m[1], preview: url.searchParams.get('preview') === 'true'});
  }
  if ((m = is('POST', /^\/api\/purchases\/(\d+)\/jobs$/))) {
    if (!purchases.has(m[1])) { req.resume(); return err(res, 404, 'not found'); }
    if (purchases.get(m[1]).revoked) { req.resume(); return err(res, 409, 'purchase is revoked'); }
    return submit(req, res, url, m[1], {});
  }
  if ((m = is('GET', /^\/api\/jobs\/([\w-]+)$/))) {
    const j = jobs.get(m[1]);
    return j ? send(res, 200, jobView(j)) : err(res, 404, 'not found');
  }
  if ((m = is('GET', /^\/api\/jobs\/([\w-]+)\/files\/(marked|preview)$/))) {
    const file = jobs.get(m[1])?.paths[m[2]];
    if (!file) return err(res, 404, 'not found');
    res.writeHead(200, {'Content-Type': 'application/octet-stream', 'Content-Length': statSync(file).size});
    return pipeline(createReadStream(file), res);
  }
  if ((m = is('DELETE', /^\/api\/jobs\/([\w-]+)$/))) {
    const j = jobs.get(m[1]);
    if (!j) return err(res, 404, 'not found');
    rmSync(j.dir, {recursive: true, force: true});
    jobs.delete(j.id);
    return send(res, 204);
  }
  if ((m = is('POST', /^\/api\/works\/(\d+)\/purchases$/))) {
    const body = await jsonBody(req);
    entry.body = body;
    const work = works.get(m[1]), licence = licenceVersion(body.licence), buyer = body['buyer-id'];
    if (!work) return err(res, 404, 'not found');
    if (work.status !== 'final') return err(res, 409, 'work is not final');
    if (typeof buyer !== 'string' || !buyer.length || buyer.length > 64 || !licence) return err(res, 400, 'invalid purchase');
    const old = [...purchases.values()].find((p) => p['work-id'] === m[1] && p['buyer-id'] === buyer);
    if (old) {
      return old.licence.id === licence.id && old.licence.version === licence.version
        ? send(res, 200, old) : err(res, 409, 'exists with another licence');
    }
    const p = {id: newId(), 'work-id': m[1], 'buyer-id': buyer, licence, revoked: false, 'created-at': now()};
    purchases.set(p.id, p);
    return send(res, 201, p);
  }
  if (is('GET', /^\/api\/me\/purchases$/)) {
    const w = url.searchParams.get('work-id');
    return send(res, 200, {purchases: [...purchases.values()].filter((p) => !w || p['work-id'] === w)});
  }
  if ((m = is('POST', /^\/api\/purchases\/(\d+)\/revoke$/))) {
    const p = purchases.get(m[1]);
    if (!p) return err(res, 404, 'not found');
    p.revoked = true;
    return send(res, 200, p);
  }
  err(res, 404, 'not found');
}

createServer((req, res) => {
  handle(req, res).catch((e) => {
    console.log('ERROR', req.method, req.url, e.message);
    if (!res.headersSent) err(res, 500, 'internal error'); else res.destroy();
  });
}).listen(8106);
