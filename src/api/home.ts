// The home screen's admin-managed parts («صفحه اصلی اپ» in the panel): the top slider and the in-scroll slots.
// Live: GET /home, kept on the device so the home screen looks the same offline; refreshed when the app comes
// back to the foreground and every few minutes while it stays open. Demo: none (the built-in slides show).
import { useEffect, useState } from 'react';
import { AppState } from 'react-native';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { api, API, HomeBanner, HomeData, HomeLink, HomeRow, HomeSlide, HomeSlot } from './index';

const KEY = 'hk-home-v1';
const SLOTS: HomeSlot[] = ['slot1', 'slot2', 'slot3', 'slot4'];
const EMPTY: HomeData = { slider: [], slots: { slot1: [], slot2: [], slot3: [], slot4: [] } };
const STALE_MS = 5 * 60_000;

let current: HomeData = EMPTY;
let loaded = API.mock;
let fetchedAt = 0;
const listeners = new Set<(d: HomeData) => void>();

const str = (v: unknown) => (typeof v === 'string' ? v : '');
const until = (v: unknown) => (typeof v === 'string' && v ? v : null);
function link(l: any): HomeLink {
  if (l?.type === 'book' && l.id) return { type: 'book', id: String(l.id) };
  if (l?.type === 'category' && l.name) return { type: 'category', id: String(l.id), name: str(l.name) };
  if (l?.type === 'url' && /^https?:\/\//.test(str(l.url))) return { type: 'url', url: l.url };
  return null;
}
const slide = (x: any): HomeSlide | null =>
  x && str(x.image) ? { id: String(x.id), image: x.image, title: str(x.title) || null, link: link(x.link), until: until(x.until) } : null;
function slotItem(x: any): HomeBanner | HomeRow | null {
  if (x?.kind === 'books') {
    return x.category?.name ? { id: String(x.id), kind: 'books', title: str(x.title) || x.category.name, category: { id: String(x.category.id), name: str(x.category.name) }, until: until(x.until) } : null;
  }
  const s = slide(x);
  const ratio = typeof x?.ratio === 'number' && x.ratio > 0 ? x.ratio : null;
  return s ? { ...s, kind: 'banner', ratio } : null;
}
/** Takes only well-formed items, so a bad response or an old cached copy can't break the home screen. */
function clean(d: any): HomeData {
  const list = <T,>(a: unknown, f: (x: any) => T | null) => (Array.isArray(a) ? a.map(f).filter((x): x is T => !!x) : []);
  const slots = { ...EMPTY.slots };
  for (const k of SLOTS) slots[k] = list(d?.slots?.[k], slotItem);
  return { slider: list(d?.slider, slide), slots };
}

async function refresh(maxAge = 0) {
  if (API.mock) return;
  if (!loaded) {
    loaded = true;
    try {
      const raw = await AsyncStorage.getItem(KEY);
      if (raw) { current = clean(JSON.parse(raw)); listeners.forEach((l) => l(current)); }
    } catch {}
  }
  if (Date.now() - fetchedAt < maxAge) return;
  fetchedAt = Date.now();
  try {
    current = clean(await api.home());
    listeners.forEach((l) => l(current));
    AsyncStorage.setItem(KEY, JSON.stringify(current)).catch(() => {});
  } catch {
    fetchedAt = 0; // offline: try again next time
  }
}

const showing = (x: { until: string | null }, now: number) => !x.until || !(Date.parse(x.until) <= now);

/** The admin's slider and slots, without items whose schedule has ended (even in a copy kept offline). */
export function useHome(): HomeData {
  const [data, setData] = useState(current);
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    listeners.add(setData);
    refresh(30_000);
    const sub = AppState.addEventListener('change', (st) => { if (st === 'active') { setNow(Date.now()); refresh(30_000); } });
    const t = setInterval(() => { setNow(Date.now()); refresh(STALE_MS); }, 60_000);
    return () => { listeners.delete(setData); sub.remove(); clearInterval(t); };
  }, []);
  const slots = { ...data.slots };
  for (const k of SLOTS) slots[k] = data.slots[k].filter((x) => showing(x, now));
  return { slider: data.slider.filter((x) => showing(x, now)), slots };
}
