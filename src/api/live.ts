// Live mode (API.mock = false): the Laravel backend at api.hyperketab.com/api/v1 (backend/ in this repo).
// Maps the server's JSON to the app's own types so screens don't care where data came from.
import { Platform } from 'react-native';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { Book, Chapter, finishBook, FormatKey, Upcoming, UpcomingKey } from '../data/books';
import { desktopApp } from '../web/install';

/* ---------- this device (counts toward the 3-device limit) ---------- */
let deviceId: string | null = null;
export async function getDeviceId(): Promise<string> {
  if (deviceId) return deviceId;
  try {
    const saved = await AsyncStorage.getItem('hk.device');
    if (saved) return (deviceId = saved);
  } catch {}
  const id = 'd-' + Array.from({ length: 4 }, () => Math.random().toString(36).slice(2, 8)).join('');
  deviceId = id;
  AsyncStorage.setItem('hk.device', id).catch(() => {});
  return id;
}
export function deviceName(): string {
  const c = (Platform as any).constants ?? {};
  if (Platform.OS === 'ios') return c.interfaceIdiom === 'pad' ? 'iPad' : 'iPhone';
  if (Platform.OS === 'android') return [c.Brand, c.Model].filter(Boolean).join(' ') || 'Android';
  const desktop = desktopApp()?.platform;
  if (desktop) return desktop === 'win32' ? 'ویندوز' : desktop === 'darwin' ? 'مک' : 'کامپیوتر';
  return 'مرورگر وب';
}
export const platformName = () => (Platform.OS === 'web' ? 'web' : Platform.OS);

/* ---------- tolerant readers ---------- */
const num = (v: unknown, d = 0) => (typeof v === 'number' && isFinite(v) ? v : typeof v === 'string' && v.trim() !== '' && isFinite(+v) ? +v : d);
const str = (v: unknown, d = '') => (typeof v === 'string' ? v : typeof v === 'number' ? String(v) : d);
const time = (v: unknown) => (typeof v === 'number' ? (v < 1e12 ? v * 1000 : v) : typeof v === 'string' ? Date.parse(v) || Date.now() : Date.now());
const FORMATS: FormatKey[] = ['ebook', 'audio', 'print'];
const UPCOMING: UpcomingKey[] = ['ebook', 'audio', 'summary'];
/** Laravel resources wrap lists as { data: [...] }. */
export const unwrap = <T,>(r: any): T => (r && typeof r === 'object' && 'data' in r && !Array.isArray(r) && Object.keys(r).every((k) => ['data', 'links', 'meta'].includes(k)) ? r.data : r);

export function toBook(r: any): Book {
  const formats = (Array.isArray(r.formats) ? r.formats : [])
    .map((f: any) => ({ key: str(f.key ?? f.type) as FormatKey, price: num(f.price), oldPrice: f.oldPrice ?? f.old_price ? num(f.oldPrice ?? f.old_price) : undefined, meta: str(f.meta) }))
    .filter((f: any) => FORMATS.includes(f.key));
  // «به‌زودی»: priced on the website, not sellable in the app yet (an edition can't be in both lists)
  const upcoming: Upcoming[] = (Array.isArray(r.upcoming) ? r.upcoming : [])
    .map((u: any) => ({ key: str(u.key) as UpcomingKey, price: num(u.price) }))
    .filter((u: Upcoming) => UPCOMING.includes(u.key) && !formats.some((f: any) => f.key === u.key));
  const chapters: Chapter[] | undefined = Array.isArray(r.chapters)
    ? r.chapters.map((c: any, i: number) => ({ n: num(c.n ?? c.sort, i + 1), title: str(c.title, `فصل ${i + 1}`), sec: num(c.sec ?? c.duration_sec) }))
    : undefined;
  const cat = r.category && typeof r.category === 'object' ? r.category.name : r.category;
  return finishBook({
    id: str(r.id),
    title: str(r.title),
    author: str(r.author),
    translator: r.translator || undefined,
    narrator: r.narrator || undefined,
    publisher: str(r.publisher),
    year: num(r.year),
    pages: r.pages ? num(r.pages) : undefined,
    rating: num(r.rating),
    reviews: num(r.reviews ?? r.reviews_count),
    sales: num(r.sales),
    addedAt: time(r.addedAt ?? r.created_at),
    category: str(cat),
    tags: Array.isArray(r.tags) ? r.tags.map(str) : [],
    description: str(r.description),
    formats,
    upcoming: upcoming.length ? upcoming : undefined,
    wcId: r.wcId ? str(r.wcId) : undefined,
    audioMinutes: r.audioMinutes ? num(r.audioMinutes) : undefined,
    chapters,
    cover: typeof r.cover === 'string' && r.cover ? r.cover : undefined,
  });
}

export type Category = { key: string; name: string };
export const toCategory = (c: any): Category => ({ key: str(c.key ?? c.icon_key ?? c.slug ?? c.id), name: str(c.name) });

export type WalletTxn = { id: string; at: number; amount: number; title: string };
export const toTxn = (t: any): WalletTxn => {
  const amount = num(t.amount);
  return { id: str(t.id), at: time(t.date ?? t.at), amount: t.type === 'debit' ? -Math.abs(amount) : Math.abs(amount), title: str(t.note ?? t.title, t.type === 'debit' ? 'برداشت' : 'افزایش موجودی') };
};
