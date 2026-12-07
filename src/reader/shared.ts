// Shared by ReaderHost.tsx (native WebView) and ReaderHost.web.tsx (PWA iframe).
import { api, API, ApiError } from '../api';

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
  | { type: 'hk-reader-error'; message: string }
  /** live mode: the reader asks the host for the licence, the encrypted file (native app) or one page (web app) */
  | { type: 'hk-reader-need'; what: 'licence' | 'file' | 'page'; page?: number; sample?: boolean };

/** The host's reply to `hk-reader-need`; a page comes back as `hk-page-<n>` with the PDF's bytes. */
export type ReaderReply = { type: 'hk-licence' | 'hk-file' | `hk-page-${number}`; payload?: unknown; error?: string };

const isCount = (v: unknown): v is number => typeof v === 'number' && Number.isInteger(v) && v > 0;

/** Live mode: fetch what the reader asked for from the API (the user's token stays in the app). */
export async function answerReaderNeed(bookId: string, sample: boolean, what: unknown, page?: unknown): Promise<ReaderReply | null> {
  if (what === 'page') {
    if (!isCount(page)) return null;
    const type = `hk-page-${page}` as const;
    try {
      return { type, payload: await api.bookPage(bookId, page, sample) };
    } catch (e) {
      return { type, error: e instanceof ApiError ? e.message : 'دریافت صفحه از سرور ممکن نشد.' };
    }
  }
  if (what !== 'licence' && what !== 'file') return null;
  const type = what === 'licence' ? 'hk-licence' : 'hk-file';
  try {
    return { type, payload: what === 'licence' ? await api.licence(bookId, sample) : await api.bookFile(bookId, sample) };
  } catch (e) {
    return { type, error: e instanceof ApiError ? e.message : 'دریافت کتاب از سرور ممکن نشد.' };
  }
}

/** Query string understood by public/reader/reader.js */
export function readerQuery(bookId: string, startPage?: number, sample?: boolean, native?: boolean) {
  const q = [`book=${encodeURIComponent(bookId)}`];
  if (native) q.push('native=1');
  if (startPage && startPage > 1) q.push(`page=${Math.floor(startPage)}`);
  if (sample) q.push('sample=1');
  if (!API.mock) q.push('src=host');
  return q.join('&');
}

/** Routes one reader message to the host callbacks; anything malformed is ignored. */
export function handleReaderMessage(
  d: unknown,
  cb: Pick<ReaderHostProps, 'onClose' | 'onProgress' | 'onBuy' | 'onReady'> & { onNeed?: (what: unknown, page?: unknown) => void },
) {
  if (!d || typeof d !== 'object') return;
  const m = d as ReaderMessage;
  if (m.type === 'hk-reader-close') cb.onClose();
  else if (m.type === 'hk-reader-buy') cb.onBuy?.();
  else if (m.type === 'hk-reader-ready' || m.type === 'hk-reader-error') cb.onReady?.();
  else if (m.type === 'hk-reader-progress' && isCount(m.page) && isCount(m.pages)) cb.onProgress?.(Math.min(m.page, m.pages), m.pages);
  else if (m.type === 'hk-reader-need' && !API.mock) cb.onNeed?.(m.what, m.page);
}
