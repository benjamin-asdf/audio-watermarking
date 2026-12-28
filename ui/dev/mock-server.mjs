// Mock of the server API for UI development: licences, API keys, works, lookup (see API-store.md).
// Serves the built UI too. Everything lives in memory and is gone after a restart.
//
//   node ui/dev/mock-server.mjs            PORT (default 8103), BASE_PATH (e.g. /earmark)
//
// Sign in: open /login#dev, any token works. Looking up a file: an upload that contains the text
// `mock:<case>` answers that case (see LOOKUPS below), anything else has no mark.
import { createServer } from 'node:http';
import { createHash, randomBytes, randomUUID } from 'node:crypto';
import { readFile } from 'node:fs/promises';
import { extname, join, normalize } from 'node:path';
import { fileURLToPath } from 'node:url';

const PORT = Number(process.env.PORT || 8103);
const BASE = process.env.BASE_PATH || '';
const PUBLIC = fileURLToPath(new URL('../../server/resources/public', import.meta.url));
const MAX_DOCUMENT = 5 * 1024 * 1024;
const sha256 = (data) => createHash('sha256').update(data).digest('hex');
const now = () => new Date().toISOString();

class ApiError extends Error {
  constructor(status, message) { super(message); this.status = status; }
}
const check = (ok, message, status = 400) => { if (!ok) throw new ApiError(status, message); };

// ---- licences: id -> [{owner, licence, bytes}], one entry per version

const licences = new Map();

function addVersion(id, owner, { name, fields }, type, bytes) {
  const versions = licences.get(id) || [];
  const version = versions.length + 1;
  const licence = {
    id, version, name, kind: owner ? 'custom' : 'preset', reviewed: false, fields,
    'document-type': type, 'document-sha256': sha256(bytes),
    'document-url': `http://localhost:${PORT}${BASE}/api/licences/${id}/versions/${version}/document`,
  };
  versions.push({ owner, licence, bytes });
  licences.set(id, versions);
  return licence;
}

const FIELDS = ['youtube', 'monetization', 'advertising', 'credit', 'exclusive'];

function parseLicence({ name, fields, document, ...rest }) {
  check(!Object.keys(rest).length, 'unknown key');
  check(typeof name === 'string' && name.trim(), 'name missing');
  check(fields && FIELDS.every((f) => typeof fields[f] === 'boolean'), 'field missing');
  check(Object.keys(fields).every((f) => [...FIELDS, 'credit-text', 'term-months'].includes(f)), 'unknown field');
  const months = fields['term-months'];
  check(months === null || (Number.isInteger(months) && months > 0), 'term-months must be null or a positive number');
  check(document && ['text', 'pdf'].includes(document.type), 'document missing');
  const bytes = document.type === 'pdf' ? Buffer.from(document.base64 || '', 'base64') : Buffer.from(document.text || '');
  check(bytes.length > 0, 'document is empty');
  check(bytes.length <= MAX_DOCUMENT, 'document larger than 5 MB', 413);
  check(document.type !== 'pdf' || bytes.subarray(0, 5).toString() === '%PDF-', 'not a PDF');
  return [{ name, fields }, document.type, bytes];
}

const latest = (id) => licences.get(id)?.at(-1)?.licence;
const versionEntry = (id, v) => licences.get(id)?.[Number(v) - 1];

const preset = (id, name, on, extra = {}) => addVersion(id, null, {
  name,
  fields: { ...Object.fromEntries(FIELDS.map((f) => [f, on.includes(f)])), 'term-months': null, ...extra },
}, 'text', Buffer.from(`DRAFT, not reviewed.\n\n${name} licence (mock text).\n`));

const CREDIT = { 'credit-text': 'Music: {artist} – {title}' };
preset('free-credit', 'Free with credit', ['youtube', 'credit'], CREDIT);
preset('creator', 'Creator', ['youtube', 'monetization', 'credit'], CREDIT);
preset('commercial', 'Commercial', ['youtube', 'monetization', 'advertising']);
preset('exclusive', 'Exclusive', ['youtube', 'monetization', 'advertising', 'exclusive']);

const podcast = randomUUID();
for (const [months, text] of [[12, 'Podcast licence, first text.'], [24, 'Podcast licence, second text.']]) {
  addVersion(podcast, 'me', {
    name: 'Podcast licence',
    fields: { youtube: false, monetization: true, advertising: false, credit: true, exclusive: false, 'term-months': months },
  }, 'text', Buffer.from(text));
}

// ---- works

const works = new Map();

function addWork(id, owner, record, status = 'final') {
  works.set(id, { id, owner, status, record, 'created-at': now(), versions: 1, licences: new Set([record.licence?.id]) });
}

function parseRecord(record) {
  const known = ['artist', 'title', 'isrc', 'links', 'contact', 'license', 'licence'];
  check(Object.keys(record).every((k) => known.includes(k)), 'unknown key in record');
  check(record.artist && record.title, 'artist and title are required');
  if (!record.licence) return record;
  const { id, version, ...rest } = record.licence;
  check(!Object.keys(rest).length, 'unknown key in licence');
  const entry = versionEntry(id, version);
  check(entry && (!entry.owner || entry.owner === 'me'), 'unknown licence');
  return { ...record, licence: { id, version, 'document-sha256': entry.licence['document-sha256'] } };
}

function publicWork({ id, record, versions, 'created-at': at }) {
  return {
    'work-id': id, 'registered-at': at, record,
    ...(record.licence && { licence: versionEntry(record.licence.id, record.licence.version).licence }),
    versions: Array.from({ length: versions }, (_, i) => ({
      version: i + 1, 'record-sha256': sha256(JSON.stringify(record)), 'ots-status': 'pending', 'created-at': at,
      'tsa-time': at, 'tsa-name': 'Mock TSA',
    })),
  };
}

const OLD = '1000000000000000001', PRESET = '1000000000000000002', CUSTOM = '1000000000000000003', OTHER = '1000000000000000004';
addWork(OLD, 'me', { artist: 'Ada Example', title: 'Old Song', license: 'CC BY 4.0, ask before remixing' });
addWork(PRESET, 'me', parseRecord({ artist: 'Ada Example', title: 'Night Drive', licence: { id: 'creator', version: 1 } }));
addWork(CUSTOM, 'me', parseRecord({ artist: 'Ada Example', title: 'Talk Show', license: 'Ask me about longer terms', licence: { id: podcast, version: 1 } }));
addWork(OTHER, 'other', { artist: 'Somebody Else', title: 'Not Yours' });

const purchase = (id, licence, revoked) => ({ id, licence, revoked });
const LOOKUPS = {
  old: () => ({ status: 'verified', work: publicWork(works.get(OLD)) }),
  preset: () => ({ status: 'verified', work: publicWork(works.get(PRESET)) }),
  purchase: () => ({ status: 'verified', work: publicWork(works.get(PRESET)), purchase: purchase('2000000000000000001', latest('commercial'), false) }),
  same: () => ({ status: 'verified', work: publicWork(works.get(PRESET)), purchase: purchase('2000000000000000002', latest('creator'), false) }),
  revoked: () => ({ status: 'verified', work: publicWork(works.get(PRESET)), purchase: purchase('2000000000000000003', latest('commercial'), true) }),
};

// ---- API keys and sessions: only hashes are kept, nothing is logged

const keys = [];
const sessions = new Set();

function account(req, { sessionOnly = false } = {}) {
  const token = (req.headers.authorization || '').replace(/^Bearer /, '');
  if (sessions.has(sha256(token))) return 'me';
  const key = !sessionOnly && keys.find((k) => k.hash === sha256(token));
  check(key && (key.entry.scopes.includes('store') || req.method === 'GET'), 'login required', 401);
  key.entry['last-used-at'] = now();
  return 'me';
}

function ownLicence(id) {
  check(licences.get(id)?.[0].owner === 'me', 'not found', 404);
  return id;
}

function ownWork(id) {
  check(works.get(id)?.owner === 'me', 'not found', 404);
  return works.get(id);
}

// ---- routes: [method, pattern, handler({req, params, body, url})] -> [status, json] or {status, headers, bytes}

const json = (body) => { try { return JSON.parse(body); } catch { throw new ApiError(400, 'invalid JSON'); } };

const routes = [
  ['POST', '/api/auth/request', () => [204]],
  ['POST', '/api/auth/peek', () => [200, { device: false }]],
  ['POST', '/api/auth/verify', () => {
    const session = randomBytes(24).toString('hex');
    sessions.add(sha256(session));
    return [200, { session }];
  }],

  ['GET', '/api/me/keys', ({ req }) => { account(req, { sessionOnly: true }); return [200, { keys: keys.map((k) => k.entry) }]; }],
  ['POST', '/api/me/keys', ({ req, body }) => {
    account(req, { sessionOnly: true });
    const { name, scopes } = json(body);
    check(name && scopes?.length && scopes.every((s) => ['read', 'store'].includes(s)), 'name and scopes are required');
    const key = `emk_${randomBytes(24).toString('hex')}`;
    const entry = { id: randomUUID(), name, scopes, 'created-at': now(), 'last-used-at': null };
    keys.push({ entry, hash: sha256(key) });
    return [201, { ...entry, key }];
  }],
  ['DELETE', '/api/me/keys/:id', ({ req, params }) => {
    account(req, { sessionOnly: true });
    const i = keys.findIndex((k) => k.entry.id === params.id);
    check(i >= 0, 'not found', 404);
    keys.splice(i, 1);
    return [204];
  }],

  ['GET', '/api/licences/presets', () => [200, { licences: ['free-credit', 'creator', 'commercial', 'exclusive'].map(latest) }]],
  ['GET', '/api/me/licences', ({ req }) => {
    account(req);
    return [200, { licences: [...licences.values()].filter((v) => v[0].owner === 'me').map((v) => v.at(-1).licence) }];
  }],
  ['POST', '/api/me/licences', ({ req, body }) => { account(req); return [201, addVersion(randomUUID(), 'me', ...parseLicence(json(body)))]; }],
  ['POST', '/api/me/licences/:id/versions', ({ req, params, body }) => {
    account(req);
    return [201, addVersion(ownLicence(params.id), 'me', ...parseLicence(json(body)))];
  }],
  ['DELETE', '/api/me/licences/:id', ({ req, params }) => {
    account(req);
    const id = ownLicence(params.id);
    check([...works.values()].every((w) => !w.licences.has(id)), 'This licence is used by a track or a sale and has to stay.', 409);
    licences.delete(id);
    return [204];
  }],
  ['GET', '/api/licences/:id', ({ params }) => { check(latest(params.id), 'not found', 404); return [200, latest(params.id)]; }],
  ['GET', '/api/licences/:id/versions/:v', ({ params }) => {
    const entry = versionEntry(params.id, params.v);
    check(entry, 'not found', 404);
    return [200, entry.licence];
  }],
  ['GET', '/api/licences/:id/versions/:v/document', ({ params }) => {
    const entry = versionEntry(params.id, params.v);
    check(entry, 'not found', 404);
    const pdf = entry.licence['document-type'] === 'pdf';
    return {
      status: 200, bytes: entry.bytes,
      headers: { 'content-type': pdf ? 'application/pdf' : 'text/plain; charset=utf-8', 'content-disposition': `attachment; filename="licence.${pdf ? 'pdf' : 'txt'}"` },
    };
  }],

  ['GET', '/api/me/plan', ({ req }) => {
    account(req);
    const used = [...works.values()].filter((w) => w.owner === 'me' && w.status === 'final').length;
    return [200, { plan: 'free', enforced: true, works: { used, limit: 10 }, 'purchase-ids': false }];
  }],
  ['GET', '/api/me/works', ({ req }) => {
    account(req);
    return [200, [...works.values()].filter((w) => w.owner === 'me').map(({ id, status, record, 'created-at': at }) => ({ id, status, record, 'created-at': at }))];
  }],
  ['POST', '/api/works', ({ req, body }) => {
    account(req);
    const id = String(3000000000000000000n + BigInt(works.size));
    addWork(id, 'me', parseRecord(json(body)), 'pending');
    return [201, { 'work-id': id, 'payload-hex': '00', engine: 'mock', bits: 64 }];
  }],
  ['GET', '/api/works/:id', ({ params }) => {
    const work = works.get(params.id);
    check(work?.status === 'final', 'not found', 404);
    return [200, publicWork(work)];
  }],
  ['PUT', '/api/works/:id', ({ req, params, body }) => {
    account(req);
    const work = ownWork(params.id);
    work.record = parseRecord(json(body));
    work.licences.add(work.record.licence?.id);
    work.versions += 1;
    return [200, { version: work.versions }];
  }],
  ['POST', '/api/works/:id/embed', ({ req, params, body }) => {
    account(req);
    ownWork(params.id).status = 'final';
    return { status: 200, bytes: body, headers: { 'content-type': 'audio/flac', 'content-disposition': 'attachment; filename="track.marked.flac"' } };
  }],
  ['POST', '/api/works/:id/finalize', ({ req, params }) => { account(req); ownWork(params.id).status = 'final'; return [204]; }],
  ['POST', '/api/lookup', () => [200, LOOKUPS.purchase()]],
  ['POST', '/api/detect', ({ body }) => {
    const wanted = body.subarray(0, 200).toString('latin1').match(/mock:(\w+)/)?.[1];
    return [200, (LOOKUPS[wanted] || (() => ({ status: 'no-watermark' })))()];
  }],
].map(([method, pattern, handler]) => ({ method, handler, regex: new RegExp(`^${pattern.replace(/:(\w+)/g, '(?<$1>[^/]+)')}$`) }));

async function api(req, path) {
  const chunks = [];
  for await (const chunk of req) chunks.push(chunk);
  for (const { method, regex, handler } of routes) {
    const match = req.method === method && path.match(regex);
    if (match) return handler({ req, params: match.groups || {}, body: Buffer.concat(chunks) });
  }
  throw new ApiError(404, 'not found');
}

const TYPES = { '.js': 'text/javascript', '.css': 'text/css', '.map': 'application/json' };

async function asset(path) {
  const type = TYPES[extname(path)];
  if (type) return { status: 200, headers: { 'content-type': type }, bytes: await readFile(join(PUBLIC, normalize(path))) };
  const html = await readFile(join(PUBLIC, 'index.html'), 'utf8');
  return { status: 200, headers: { 'content-type': 'text/html; charset=utf-8' }, bytes: html.replace('<base href="/">', `<base href="${BASE}/">`) };
}

createServer(async (req, res) => {
  const { pathname } = new URL(req.url, 'http://localhost');
  const path = pathname.startsWith(`${BASE}/`) ? pathname.slice(BASE.length) : null;
  try {
    check(path, 'not found', 404);
    const answer = path.startsWith('/api/') ? await api(req, path) : await asset(path);
    if (Array.isArray(answer)) {
      const [status, body] = answer;
      res.writeHead(status, body ? { 'content-type': 'application/json' } : {}).end(body && JSON.stringify(body));
    } else {
      res.writeHead(answer.status, answer.headers).end(answer.bytes);
    }
  } catch (e) {
    const status = e.status || (e.code === 'ENOENT' ? 404 : 500);
    res.writeHead(status, { 'content-type': 'application/json' }).end(JSON.stringify({ error: status === 500 ? 'internal error' : e.message }));
  }
}).listen(PORT, '127.0.0.1', () => console.log(`mock server on http://localhost:${PORT}${BASE}/ (sign in: ${BASE}/login#dev)`));
