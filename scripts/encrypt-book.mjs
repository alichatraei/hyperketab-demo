#!/usr/bin/env node
// Ingest step (runs on the server / admin machine, never in the client) — dependency-free Node port of encrypt-book.py.
// PDF -> AES-256-GCM ciphertext + a per-book content key.
//
//   node scripts/encrypt-book.mjs <in.pdf> <book_id> [--title "عنوان"] [--expires 2027-12-31T23:59:59Z] [--out public]
//
// Writes <out>/books/<id>.enc.json  {v, alg, iv, aad, size, data}   data = base64(ciphertext || 16-byte tag), iv = 12 bytes
//    and <out>/license/<id>.json    MOCK licence carrying the raw key (the reader imports it as a non-extractable CryptoKey).
// The book id is bound to the ciphertext as AAD, so a file renamed to another id fails to decrypt.
// In production the content key stays server-side and is only handed out, wrapped and short-lived,
// by the hyperketab-api WooCommerce plugin to a logged-in user who owns the book.
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');

// Same mock identity as public/license/1.json (matches the demo user and order in src/state/store.tsx).
const MOCK_LICENCE = {
  userId: 'HK-48213',
  phone: '۰۹۱۲•••۴۵۶۷',
  orderId: 'HK-248192',
  device: 'iPhone · PWA',
  devicesUsed: 2,
  devicesMax: 3,
};

/** AES-256-GCM, AAD = book id. Returns the envelope + raw key (base64). */
export function encryptBytes(pdf, bookId, key = crypto.randomBytes(32)) {
  const iv = crypto.randomBytes(12);
  const c = crypto.createCipheriv('aes-256-gcm', key, iv, { authTagLength: 16 });
  c.setAAD(Buffer.from(String(bookId), 'utf8'));
  const ct = Buffer.concat([c.update(pdf), c.final(), c.getAuthTag()]); // WebCrypto expects ciphertext || tag
  return {
    env: { v: 1, alg: 'AES-256-GCM', iv: iv.toString('base64'), aad: String(bookId), size: pdf.length, data: ct.toString('base64') },
    key: key.toString('base64'),
  };
}

// json.dump() style (", " / ": ") so the files look exactly like the ones written by encrypt-book.py
const pyJson = (o) => '{' + Object.entries(o).map(([k, v]) => `${JSON.stringify(k)}: ${JSON.stringify(v)}`).join(', ') + '}';

/** Encrypts a PDF and writes books/<id>.enc.json + license/<id>.json under `out` (default: public/). */
export function encryptBook({ pdf, bookId, title, expiresAt, out = path.join(ROOT, 'public') }) {
  const id = String(bookId);
  if (!/^[A-Za-z0-9_-]{1,40}$/.test(id)) throw new Error(`invalid book id: ${id}`);
  const bytes = Buffer.isBuffer(pdf) ? pdf : Buffer.from(pdf);
  if (bytes.subarray(0, 5).toString('latin1') !== '%PDF-') throw new Error(`book ${id}: input is not a PDF`);
  const { env, key } = encryptBytes(bytes, id);
  const exp = expiresAt || new Date(Date.now() + 30 * 86400000).toISOString().replace(/\.\d{3}Z$/, 'Z');
  fs.mkdirSync(path.join(out, 'books'), { recursive: true });
  fs.mkdirSync(path.join(out, 'license'), { recursive: true });
  fs.writeFileSync(path.join(out, 'books', `${id}.enc.json`), pyJson(env));
  // MOCK licence. Real one: issued per user+device by the API, key wrapped with a device key, expires.
  const lic = {
    bookId: id, title: title || id, ...MOCK_LICENCE, expiresAt: exp, offlineDays: 30,
    allowTextMode: true, allowCopy: false, allowPrint: false, key,
  };
  fs.writeFileSync(path.join(out, 'license', `${id}.json`), JSON.stringify(lic, null, 1));
  return { id, plainBytes: bytes.length, cipherBytes: Buffer.from(env.data, 'base64').length };
}

function arg(name) {
  const i = process.argv.indexOf(name);
  return i > 0 ? process.argv[i + 1] : undefined;
}

if (process.argv[1] && import.meta.url === pathToFileURL(path.resolve(process.argv[1])).href) {
  const [src, bookId] = process.argv.slice(2).filter((a, i, all) => !a.startsWith('--') && !(all[i - 1] || '').startsWith('--'));
  if (!src || !bookId) {
    console.error('usage: node scripts/encrypt-book.mjs <in.pdf> <book_id> [--title "…"] [--expires ISO-date] [--out public]');
    process.exit(1);
  }
  const r = encryptBook({ pdf: fs.readFileSync(src), bookId, title: arg('--title'), expiresAt: arg('--expires'), out: arg('--out') && path.resolve(arg('--out')) });
  console.log('encrypted', r.plainBytes, 'bytes ->', r.cipherBytes);
}
