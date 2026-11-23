"""Ingest step (runs on the server / admin machine, never in the client):
PDF -> AES-256-GCM ciphertext + a per-book content key.
In production the content key is stored server-side and only handed out, wrapped and short-lived,
by the hyperketab-api WooCommerce plugin to a logged-in user who owns the book.
Usage: python3 scripts/encrypt-book.py <in.pdf> <book_id>   (needs `pip install cryptography`; licence title is fixed)

Prefer the dependency-free Node version, which writes the same formats:
  node scripts/encrypt-book.mjs <in.pdf> <book_id> --title "..."     (npm run encrypt-book -- ...)
  npm run make-samples       # sample PDF + encrypted file + licence for every ebook in src/data/books.ts
"""
import base64, json, os, sys, datetime
from cryptography.hazmat.primitives.ciphers.aead import AESGCM

src, book_id = sys.argv[1], sys.argv[2]
key, iv = AESGCM.generate_key(bit_length=256), os.urandom(12)
pdf = open(src, 'rb').read()
ct = AESGCM(key).encrypt(iv, pdf, book_id.encode())  # ciphertext || 16-byte tag; book id bound as AAD
os.makedirs('public/books', exist_ok=True); os.makedirs('public/license', exist_ok=True)
json.dump({'v': 1, 'alg': 'AES-256-GCM', 'iv': base64.b64encode(iv).decode(), 'aad': book_id,
           'size': len(pdf), 'data': base64.b64encode(ct).decode()}, open(f'public/books/{book_id}.enc.json', 'w'))
# MOCK licence. Real one: issued per user+device by the API, key wrapped with a device key, expires.
exp = (datetime.datetime.utcnow() + datetime.timedelta(days=30)).strftime('%Y-%m-%dT%H:%M:%SZ')
json.dump({'bookId': book_id, 'title': 'بیشعوری', 'userId': 'HK-48213', 'phone': '۰۹۱۲•••۴۵۶۷', 'orderId': 'HK-248192',
           'device': 'iPhone · PWA', 'devicesUsed': 2, 'devicesMax': 3, 'expiresAt': exp, 'offlineDays': 30,
           'allowTextMode': True, 'allowCopy': False, 'allowPrint': False,
           'key': base64.b64encode(key).decode()}, open(f'public/license/{book_id}.json', 'w'), ensure_ascii=False, indent=1)
print('encrypted', len(pdf), 'bytes ->', len(ct))
