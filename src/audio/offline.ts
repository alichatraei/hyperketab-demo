// Offline audiobooks (native live build): an owned book's chapters are downloaded from the signed URLs
// into the app's private documents folder, with a small manifest. The player prefers these files and
// can play them without a connection while the download's licence period (store `downloads`) lasts.
// Files are removed when the download is deleted or the user signs out.
import { Platform } from 'react-native';
import { Directory, File, Paths } from 'expo-file-system';
import type { AudioPlaylistData } from '../api';

/** The web build has no private file storage for audio. */
export const OFFLINE_AUDIO = Platform.OS !== 'web';

export type OfflineChapter = { n: number; title: string; sec: number; uri: string };
export type OfflineBook = { bookId: string; at: number; bytes: number; chapters: OfflineChapter[] };

const root = () => new Directory(Paths.document, 'hk-audio');
const dirOf = (bookId: string) => new Directory(root(), bookId.replace(/[^A-Za-z0-9_-]/g, '_'));
const manifestOf = (bookId: string) => new File(dirOf(bookId), 'book.json');

/** The downloaded copy of a book, if every chapter file is still there. */
export function offlineBook(bookId: string): OfflineBook | null {
  if (!OFFLINE_AUDIO) return null;
  try {
    const m = manifestOf(bookId);
    if (!m.exists) return null;
    const book = JSON.parse(m.textSync()) as OfflineBook;
    return book.chapters.length && book.chapters.every((c) => new File(c.uri).exists) ? book : null;
  } catch {
    return null;
  }
}

/** Downloads all chapters (owners only). A failed or cancelled download leaves nothing behind. */
export async function downloadAudiobook(
  bookId: string,
  data: AudioPlaylistData,
  onProgress?: (done: number, total: number) => void,
  signal?: AbortSignal,
): Promise<OfflineBook> {
  if (!OFFLINE_AUDIO) throw new Error('دانلود آفلاین در نسخه وب در دسترس نیست.');
  if (!data.owned) throw new Error('دانلود آفلاین بعد از خرید نسخه صوتی فعال می‌شود.');
  const r = root();
  if (!r.exists) r.create({ intermediates: true });
  const dir = dirOf(bookId);
  if (dir.exists) dir.delete();
  dir.create();
  const chapters: OfflineChapter[] = [];
  let bytes = 0;
  try {
    for (let i = 0; i < data.chapters.length; i++) {
      const c = data.chapters[i];
      const ext = (c.ext ?? 'mp3').replace(/[^a-z0-9]/g, '') || 'mp3';
      const file = await File.downloadFileAsync(c.url, new File(dir, `${c.n}.${ext}`), { idempotent: true, signal });
      bytes += file.size ?? 0;
      chapters.push({ n: c.n, title: c.title, sec: c.sec, uri: file.uri });
      onProgress?.(i + 1, data.chapters.length);
    }
    const book: OfflineBook = { bookId, at: Date.now(), bytes, chapters };
    await manifestOf(bookId).write(JSON.stringify(book));
    return book;
  } catch (e) {
    try { dir.delete(); } catch {}
    throw e;
  }
}

export function removeAudiobook(bookId: string) {
  if (!OFFLINE_AUDIO) return;
  try { const d = dirOf(bookId); if (d.exists) d.delete(); } catch {}
}

/** Sign-out: no other account on this phone may play these files. */
export function removeAllAudiobooks() {
  if (!OFFLINE_AUDIO) return;
  try { const r = root(); if (r.exists) r.delete(); } catch {}
}

/** A playlist made of the downloaded files (owner copy, offline). */
export function offlinePlaylist(book: OfflineBook): AudioPlaylistData {
  return {
    owned: true,
    sampleSec: null,
    expiresAt: Date.now() + 365 * 86400000,
    chapters: book.chapters.map((c) => ({ n: c.n, title: c.title, sec: c.sec, url: c.uri })),
  };
}
