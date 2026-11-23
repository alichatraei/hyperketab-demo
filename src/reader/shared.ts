// Shared by ReaderHost.tsx (native WebView) and ReaderHost.web.tsx (PWA iframe).

export type ReaderHostProps = {
  bookId: string;
  /** initial page (1-based); later progress updates do not reload the reader */
  startPage?: number;
  /** free sample: the reader shows only the first pages and a «خرید کتاب» button */
  sample?: boolean;
  onClose: () => void;
  onProgress?: (page: number, pages: number) => void;
  onBuy?: () => void;
  /** the book is decrypted and the first page is on screen (or loading failed) */
  onReady?: () => void;
};

/** Messages posted by public/reader/reader.js */
export type ReaderMessage =
  | { type: 'hk-reader-close' }
  | { type: 'hk-reader-buy' }
  | { type: 'hk-reader-ready'; pages: number }
  | { type: 'hk-reader-progress'; page: number; pages: number }
  | { type: 'hk-reader-error'; message: string };

/** Query string understood by public/reader/reader.js */
export function readerQuery(bookId: string, startPage?: number, sample?: boolean, native?: boolean) {
  const q = [`book=${encodeURIComponent(bookId)}`];
  if (native) q.push('native=1');
  if (startPage && startPage > 1) q.push(`page=${Math.floor(startPage)}`);
  if (sample) q.push('sample=1');
  return q.join('&');
}

const isCount = (v: unknown): v is number => typeof v === 'number' && Number.isInteger(v) && v > 0;

/** Routes one reader message to the host callbacks; anything malformed is ignored. */
export function handleReaderMessage(d: unknown, cb: Pick<ReaderHostProps, 'onClose' | 'onProgress' | 'onBuy' | 'onReady'>) {
  if (!d || typeof d !== 'object') return;
  const m = d as ReaderMessage;
  if (m.type === 'hk-reader-close') cb.onClose();
  else if (m.type === 'hk-reader-buy') cb.onBuy?.();
  else if (m.type === 'hk-reader-ready' || m.type === 'hk-reader-error') cb.onReady?.();
  else if (m.type === 'hk-reader-progress' && isCount(m.page) && isCount(m.pages)) cb.onProgress?.(Math.min(m.page, m.pages), m.pages);
}
