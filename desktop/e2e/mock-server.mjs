// Mock of the resolve and video report calls in API-store.md, strict about the requests, plus the
// website build (WEB_ROOT) with its client-side routes. No database, no network.
// Usage: PORT=8104 MARK_PAYLOAD=<hex24> [WEB_ROOT=<dir>] node mock-server.mjs
// Test controls: GET /mock/log (reports so far), POST /mock/fail-next-report, POST /mock/expire.
import { createServer } from 'node:http';
import { readFileSync, existsSync } from 'node:fs';
import { join, extname, normalize } from 'node:path';

const PORT = Number(process.env.PORT || 8104);
const PAYLOAD = process.env.MARK_PAYLOAD || 'a1b2c3d4e5f60718293a4b5c';
const WEB_ROOT = process.env.WEB_ROOT;
const ORIGINS = ['tauri://localhost', 'http://tauri.localhost'];
let session = 'mock-session';
let failNextReport = false;
const reports = [];

const licence = {
  id: 'creator', version: 1, name: 'Creator', kind: 'preset', reviewed: false,
  fields: { youtube: true, monetization: true, advertising: false, credit: true, 'credit-text': 'Music: {artist} – {title}', exclusive: false, 'term-months': null },
  'document-type': 'text', 'document-sha256': '0'.repeat(64),
  'document-url': `http://localhost:${PORT}/api/licences/creator/versions/1/document`,
};
const match = (over = {}) => ({
  'earmark-id': '17592186044415', 'work-id': '17592186044415', artist: 'E2E Artist', title: 'Marked for the test',
  audio: 'verified', 'reported-by': 'desktop-app', revoked: false, licence, ...over,
});
const at = '2026-12-28T12:00:00Z';
const stored = new Map([
  ['stored00001', { status: 'detected', 'checked-at': at, matches: [
    match({ title: '=HYPERLINK("http://evil.invalid";"x")', artist: '@evil', audio: 'audio-differs',
            licence: { ...licence, id: '5f0c0f3e-0000-4000-8000-000000000000', kind: 'custom', name: 'My own licence', version: 3 } }),
    match({ title: 'Second track', revoked: true, 'earmark-id': '17592186044001' })] }],
  ['storedNone1', { status: 'no-mark', 'checked-at': at, matches: [] }],
]);

const videoId = url => {
  const m = String(url).match(/^https?:\/\/(?:(?:www\.|m\.|music\.)?youtube\.com\/(?:watch\?(?:.*&)?v=|shorts\/|embed\/)|youtu\.be\/)([A-Za-z0-9_-]{11})(?:[?&#/].*)?$/);
  return m && m[1];
};
const entry = url => {
  const id = videoId(url);
  if (!id) return { url, 'video-id': null, status: 'invalid-url', 'checked-at': null, matches: [] };
  return { url, 'video-id': id, ...(stored.get(id) || { status: 'unknown', 'checked-at': null, matches: [] }) };
};
const exactKeys = (o, keys) => JSON.stringify(Object.keys(o).sort()) === JSON.stringify([...keys].sort());

const handlers = {
  'POST /api/resolve': ({ body }) => {
    if (!exactKeys(body, ['urls']) || !Array.isArray(body.urls) || body.urls.length > 100) return [400, { error: 'bad resolve request' }];
    return [200, { results: body.urls.map(entry) }];
  },
  'POST /api/videos/report': ({ body, headers }) => {
    if (headers.authorization !== `Bearer ${session}`) return [401, { error: 'unauthorized' }];
    const ok = exactKeys(body, ['url', 'candidates', 'fingerprint']) && videoId(body.url)
      && body.candidates.length <= 64 && body.candidates.every(c => /^[0-9a-f]{24}$/.test(c))
      && body.fingerprint.length <= 100000 && body.fingerprint.every(Number.isInteger);
    if (!ok) return [400, { error: 'bad report' }];
    if (failNextReport) { failNextReport = false; return [500, { error: 'mock failure' }]; }
    const id = videoId(body.url);
    const found = body.candidates.includes(PAYLOAD);
    reports.push({ id, candidates: body.candidates.length, fingerprint: body.fingerprint.length, rank: body.candidates.indexOf(PAYLOAD) + 1 });
    if (found) stored.set(id, { status: 'detected', 'checked-at': at, matches: [match()] });
    else if (stored.get(id)?.status !== 'detected') stored.set(id, { status: 'no-mark', 'checked-at': at, matches: [] });
    return [200, entry(body.url)];
  },
  'GET /mock/log': () => [200, { reports }],
  'POST /mock/fail-next-report': () => { failNextReport = true; return [200, {}]; },
  'POST /mock/expire': () => { session = 'renewed-session'; return [200, {}]; },
};

const types = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript', '.css': 'text/css' };
const page = path => {
  if (!WEB_ROOT) return null;
  const file = join(WEB_ROOT, normalize(path));
  const found = extname(path) && existsSync(file) ? file : !extname(path) ? join(WEB_ROOT, 'index.html') : null;
  return found && { type: types[extname(found)] || 'application/octet-stream', data: readFileSync(found) };
};

createServer(async (req, res) => {
  const path = new URL(req.url, 'http://localhost').pathname;
  const cors = ORIGINS.includes(req.headers.origin)
    ? { 'access-control-allow-origin': req.headers.origin, 'access-control-allow-methods': 'GET, POST, PUT, OPTIONS', 'access-control-allow-headers': 'Authorization, Content-Type', vary: 'Origin' } : {};
  if (req.method === 'OPTIONS') return res.writeHead(204, cors).end();
  const chunks = [];
  for await (const c of req) chunks.push(c);
  const handler = handlers[`${req.method} ${path}`];
  if (handler) {
    let body = {};
    try { body = JSON.parse(Buffer.concat(chunks).toString() || '{}'); } catch { /* the handler rejects it */ }
    const [status, answer] = handler({ body, headers: req.headers });
    return res.writeHead(status, { ...cors, 'content-type': 'application/json' }).end(JSON.stringify(answer));
  }
  const file = req.method === 'GET' && !path.startsWith('/api/') && page(path);
  if (file) return res.writeHead(200, { 'content-type': file.type }).end(file.data);
  res.writeHead(404, { ...cors, 'content-type': 'application/json' }).end('{"error":"not found"}');
}).listen(PORT, '127.0.0.1', () => console.log(`mock server on ${PORT}`));
