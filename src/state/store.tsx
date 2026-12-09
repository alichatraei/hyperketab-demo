// App state. Everything is persisted on the device with AsyncStorage (localStorage on web) so cart,
// library, orders, notes and settings survive a restart (the live catalogue's copy: catalogCache.ts).
// Mock mode (API.mock): a demo account with sample data, all local.
// Live mode: catalogue, library, wallet (the website's TeraWallet), orders and devices come from the
// Laravel backend and are refreshed by `sync()`; cart, favourites, addresses and settings stay local.
import React, { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import { AppState } from 'react-native';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { Book, BOOKS, byId, COUPONS, FormatKey, formatOf, PRINT_ONLY, setCatalog } from '../data/books';
import { api, API, ApiUser, couponDiscount, InboxItem, ServerOrder, setOnUnauthorized, setToken } from '../api';
import { toBook } from '../api/live';
import { removeAllAudiobooks, removeAudiobook } from '../audio/offline';
import { readCatalogCache, writeCatalogCache } from './catalogCache';
import { DEFAULT_RULES, ShippingRules } from '../data/shipping';
import { campaignNotifId, pushRoute, ticketNotifId } from '../push/shared';

export type CartItem = { bookId: string; format: FormatKey; qty: number };
export type DigitalFormat = 'ebook' | 'audio';
export type LibItem = { bookId: string; format: DigitalFormat; progress: number; page?: number; pages?: number; pos?: number; addedAt: number; lastAt?: number };
export type Address = { id: string; title: string; province: string; city: string; line: string; plaque: string; unit: string; postal: string; receiver: string; phone: string };
export type OrderStatus = 'processing' | 'shipped' | 'delivered' | 'cancelled' | 'returned';
export type OrderLine = { bookId: string; format: FormatKey; qty: number; price: number };
export type Order = {
  id: string; at: number; items: OrderLine[]; subtotal: number; discount: number; coupon?: string; couponOff: number;
  shipping: number; packaging?: number; total: number; pay: 'wallet' | 'gateway'; ship?: string; address?: Address; status: OrderStatus; tracking?: string;
};
export type Txn = { id: string; at: number; amount: number; title: string };
/** cid: a «پیام گروهی» from the admin panel (its opening is counted on the server); tid: a support reply to that ticket */
export type Notif = { id: string; at: number; title: string; body: string; read: boolean; icon: string; to?: { screen: string; params?: any }; cid?: string; tid?: string };
export type Download = { bookId: string; format: 'ebook' | 'audio'; mb: number; at: number; expires: number };
export type Device = { id: string; name: string; at: number; current?: boolean };
export type Bookmark = { id: string; bookId: string; sec: number; at: number };
export type MyReview = { bookId: string; stars: number; text: string; at: number };
export type Settings = { dark: boolean; push: boolean; newsletter: boolean; wifiOnly: boolean; autoNext: boolean };
export type User = ApiUser & { token: string };

type Persisted = {
  v: 1;
  user: User | null;
  cart: CartItem[];
  coupon: string | null;
  favorites: string[];
  library: LibItem[];
  orders: Order[];
  wallet: number;
  txns: Txn[];
  addresses: Address[];
  defaultAddress: string | null;
  notifs: Notif[];
  downloads: Download[];
  devices: Device[];
  bookmarks: Bookmark[];
  myReviews: MyReview[];
  searches: string[];
  settings: Settings;
  invited: number;
  /** when the app last offered to turn on notifications (0: never) — offered once, after signing in */
  pushAsked?: number;
};

const DAY = 86400000;
const now = () => Date.now();
const rid = () => Math.random().toString(36).slice(2, 10);
const MAX_NOTIFS = 80;

/** A «پیام گروهی» in the bell (from GET /me/notifications or a push); `read` survives a refresh. */
export function campaignNotif(it: Pick<InboxItem, 'title' | 'body' | 'data'> & { cid: string; at: number; read: boolean }): Notif {
  return { id: campaignNotifId(it.cid), at: it.at, title: it.title, body: it.body, read: it.read, icon: 'bell', to: pushRoute(it.data), cid: it.cid };
}
/** A support reply in the bell (from GET /me/notifications or a push): one row per reply, opening the ticket. */
export function ticketNotif(it: Pick<InboxItem, 'title' | 'body' | 'data'> & { id?: string; at: number; read: boolean }): Notif {
  const tid = it.data.id ?? '';
  return { id: it.id ?? ticketNotifId(it.data.mid ?? `${tid}-${it.at}`), at: it.at, title: it.title, body: it.body, read: it.read, icon: 'chat', to: pushRoute(it.data), tid };
}
/** server rows: campaigns and support replies */
const inboxNotif = (it: InboxItem): Notif => (it.data.link === 'ticket'
  ? ticketNotif({ ...it, read: it.opened })
  : campaignNotif({ ...it, cid: it.data.cid ?? it.id.replace(/^c/, ''), read: it.opened }));
/** the account's rows from the server leave the bell when signing out */
const localOnly = (n: Notif) => !n.cid && !n.tid;
/** adds or updates rows by id (a row once read stays read), newest first, capped */
function mergeNotifs(list: Notif[], add: Notif[]): Notif[] {
  if (!add.length) return list;
  const byIdx = new Map(list.map((n, i) => [n.id, i]));
  const next = [...list];
  for (const n of add) {
    const i = byIdx.get(n.id);
    if (i === undefined) { byIdx.set(n.id, next.length); next.push(n); continue; }
    const old = next[i];
    next[i] = { ...old, ...n, at: Math.min(old.at, n.at), title: n.title || old.title, body: n.body || old.body, read: old.read || n.read };
  }
  return next.sort((a, b) => b.at - a.at).slice(0, MAX_NOTIFS);
}

function seed(): Persisted {
  const t = now();
  const addr: Address = { id: 'a1', title: 'خانه', province: 'تهران', city: 'تهران', line: 'خیابان ولیعصر، بالاتر از پارک ساعی، کوچه نیلوفر', plaque: '۱۲', unit: '۴', postal: '1435913411', receiver: 'کیان رضایی', phone: '09121234567' };
  const lib = (bookId: string, format: DigitalFormat, progress: number, ago: number, extra: Partial<LibItem> = {}): LibItem => ({ bookId, format, progress, addedAt: t - (ago + 20) * DAY, lastAt: progress ? t - ago * DAY : undefined, ...extra });
  return {
    v: 1,
    user: { id: 'HK-48213', name: 'کیان رضایی', phone: '09121234567', email: 'kian@example.com', token: 'mock.demo' },
    cart: [
      { bookId: '6', format: 'ebook', qty: 1 },
      { bookId: '5', format: 'audio', qty: 1 },
      { bookId: '4', format: 'print', qty: 1 },
      { bookId: '10', format: 'print', qty: 1 },
    ],
    coupon: null,
    favorites: ['5', '8', '14'],
    library: [
      lib('1', 'ebook', 11, 0, { page: 3, pages: 12 }), lib('9', 'audio', 26, 1, { pos: 4900 }), lib('4', 'ebook', 88, 4),
      lib('5', 'ebook', 12, 9), lib('7', 'audio', 100, 12, { pos: 17400 }), lib('8', 'ebook', 45, 6),
      lib('12', 'ebook', 0, 15), lib('10', 'audio', 60, 3, { pos: 8460 }), lib('2', 'ebook', 62, 20),
    ],
    orders: [
      { id: 'HK-248193', at: t - 2 * DAY, items: [{ bookId: '3', format: 'print', qty: 1, price: 980000 }, { bookId: '15', format: 'print', qty: 1, price: 220000 }], subtotal: 1200000, discount: 0, couponOff: 0, shipping: 0, total: 1200000, pay: 'gateway', ship: 'post', address: addr, status: 'shipped', tracking: '245877019832' },
      { id: 'HK-248192', at: t - 3 * DAY, items: [{ bookId: '1', format: 'ebook', qty: 1, price: 32000 }, { bookId: '9', format: 'audio', qty: 1, price: 69000 }], subtotal: 109000, discount: 8000, couponOff: 0, shipping: 0, total: 101000, pay: 'wallet', status: 'delivered' },
      { id: 'HK-247710', at: t - 40 * DAY, items: [{ bookId: '13', format: 'print', qty: 1, price: 240000 }], subtotal: 240000, discount: 0, couponOff: 0, shipping: 45000, total: 285000, pay: 'gateway', ship: 'post', address: addr, status: 'delivered', tracking: '245877011204' },
    ],
    wallet: 120000,
    txns: [
      { id: 't1', at: t - 3 * DAY, amount: -101000, title: 'خرید سفارش HK-248192' },
      { id: 't2', at: t - 10 * DAY, amount: 200000, title: 'افزایش موجودی' },
      { id: 't3', at: t - 30 * DAY, amount: 21000, title: 'هدیه دعوت از دوستان' },
    ],
    addresses: [addr],
    defaultAddress: 'a1',
    notifs: [
      { id: 'n1', at: t - 2 * 3600000, title: 'سفارش HK-248193 تحویل پست شد', body: 'کد رهگیری: ۲۴۵۸۷۷۰۱۹۸۳۲', read: false, icon: 'truck', to: { screen: 'Orders' } },
      { id: 'n2', at: t - DAY, title: 'جشنواره پاییزی هایپر کتاب', body: 'تا ۴۰٪ تخفیف کتاب‌های الکترونیک، فقط تا پایان هفته.', read: false, icon: 'tag', to: { screen: 'Tabs', params: { screen: 'Categories', params: { discount: true } } } },
      { id: 'n3', at: t - 4 * DAY, title: 'کتاب تازه: تاریخچه زمان', body: 'نسخه صوتی با صدای رضا عمرانی منتشر شد.', read: true, icon: 'head', to: { screen: 'Book', params: { id: '16' } } },
    ],
    downloads: [
      { bookId: '1', format: 'ebook', mb: 24, at: t - 2 * DAY, expires: t + 25 * DAY },
      { bookId: '9', format: 'audio', mb: 112, at: t - 5 * DAY, expires: t + 39 * DAY },
      { bookId: '4', format: 'ebook', mb: 6, at: t - 31 * DAY, expires: t - DAY },
    ],
    devices: [
      { id: 'd1', name: 'این دستگاه', at: t, current: true },
      { id: 'd2', name: 'لپ‌تاپ · Chrome', at: t - 6 * DAY },
    ],
    bookmarks: [],
    myReviews: [],
    searches: ['ملت عشق', 'دولت‌آبادی'],
    settings: { dark: false, push: true, newsletter: false, wifiOnly: true, autoNext: true },
    invited: 1,
    pushAsked: 0,
  };
}

/** Live mode starts empty: no demo account, cart or library. */
function liveSeed(): Persisted {
  const d = seed();
  return { ...d, user: null, cart: [], favorites: [], library: [], orders: [], wallet: 0, txns: [], addresses: [], defaultAddress: null, notifs: [], downloads: [], devices: [], searches: [], invited: 0 };
}
const initial = () => (API.mock ? seed() : liveSeed());

const ORDER_STATUS_FROM_SERVER: Record<string, OrderStatus | undefined> = {
  paid: 'processing', processing: 'processing', shipped: 'shipped', delivered: 'delivered', cancelled: 'cancelled', failed: 'cancelled', returned: 'returned',
};
/** Server order → app order (unpaid `pending` orders are not shown). */
function fromServerOrder(o: ServerOrder): Order | null {
  const status = ORDER_STATUS_FROM_SERVER[o.status];
  if (!status) return null;
  const a = o.address && typeof o.address === 'object' ? o.address : null;
  return {
    id: o.id, at: o.at, status, items: o.items.map((i) => ({ bookId: i.bookId, format: i.format, qty: i.qty, price: i.price })),
    subtotal: o.subtotal, discount: o.discount, coupon: o.coupon ?? undefined, couponOff: o.couponOff, shipping: o.shipping, packaging: o.packaging,
    total: o.total, pay: o.pay, ship: o.ship ?? undefined, tracking: o.tracking ?? undefined,
    address: a ? { id: '', title: a.title ?? '', province: a.province ?? '', city: a.city ?? '', line: a.line ?? '', plaque: a.plaque ?? '', unit: a.unit ?? '', postal: a.postal ?? '', receiver: a.receiver ?? '', phone: a.phone ?? '' } : undefined,
  };
}

export type PlaceOrderInput = { id: string; ship?: string; shipping: number; packaging?: number; pay: 'wallet' | 'gateway'; address?: Address };

type Totals = { items: number; subtotal: number; discount: number; physical: number; physicalCount: number; couponOff: number; couponError?: string; payable: number };

type Store = Persisted & {
  hydrated: boolean;
  /** bumps when the live catalogue is replaced — screens reading BOOKS re-render */
  catalogRev: number;
  /** live mode: refresh library, wallet, orders and devices from the server */
  sync: () => Promise<void>;
  /** support replies not opened yet (the badge on «تیکت‌های پشتیبانی») */
  ticketUnread: number;
  /** reads the badge again (after opening a ticket, or when a reply arrives) */
  refreshTickets: () => void;
  /** live mode: a paid order the server returned (wallet payment) */
  applyOrder: (o: ServerOrder) => Order | null;
  clearCart: () => void;
  /** printing/packaging + shipping rules and free-shipping offers (from the admin panel via the API) */
  shippingRules: ShippingRules;
  loggedIn: boolean;
  totals: Totals;
  // cart
  add: (bookId: string, format: FormatKey) => void;
  remove: (bookId: string, format: FormatKey) => void;
  setQty: (bookId: string, format: FormatKey, qty: number) => void;
  inCart: (bookId: string, format: FormatKey) => boolean;
  setCoupon: (code: string | null) => void;
  // auth
  signIn: (u: User) => void;
  signOut: () => void;
  updateUser: (p: Partial<ApiUser>) => void;
  // library
  owns: (bookId: string, format: FormatKey) => boolean;
  libItem: (bookId: string, format: DigitalFormat) => LibItem | undefined;
  updateProgress: (bookId: string, format: DigitalFormat, p: Partial<LibItem>) => void;
  // orders & wallet
  placeOrder: (o: PlaceOrderInput) => Order;
  topUp: (amount: number, ref: string) => void;
  // misc
  toggleFav: (id: string) => void;
  isFav: (id: string) => boolean;
  saveAddress: (a: Omit<Address, 'id'> & { id?: string }) => Address;
  deleteAddress: (id: string) => void;
  setDefaultAddress: (id: string) => void;
  markRead: (id?: string) => void;
  /** a push that arrived or was tapped (campaign rows are merged by id) */
  addNotif: (n: Notif) => void;
  /** the «turn on notifications?» sheet was shown */
  setPushAsked: () => void;
  /** mb: the real size when known (live audio downloads) */
  addDownload: (bookId: string, format: 'ebook' | 'audio', mb?: number) => void;
  removeDownload: (bookId: string, format: 'ebook' | 'audio') => void;
  renewDownloads: () => void;
  removeDevice: (id: string) => void;
  addBookmark: (bookId: string, sec: number) => void;
  removeBookmark: (id: string) => void;
  addReview: (bookId: string, stars: number, text: string) => void;
  pushSearch: (q: string) => void;
  clearSearches: () => void;
  setSetting: <K extends keyof Settings>(k: K, v: Settings[K]) => void;
  resetDemo: () => void;
  returnOrder: (id: string) => void;
};

const KEY = API.mock ? 'hk-state-v1' : 'hk-live-v1';
const Ctx = createContext<Store | null>(null);

export const MAX_DEVICES = 3;

export function StoreProvider({ children }: { children: React.ReactNode }) {
  const [st, setSt] = useState<Persisted>(initial);
  const [hydrated, setHydrated] = useState(false);
  const [catalogRev, setCatalogRev] = useState(0);
  const [shippingRules, setShippingRules] = useState<ShippingRules>(DEFAULT_RULES);
  useEffect(() => { api.shippingRules().then(setShippingRules).catch(() => {}); }, []);
  const saveT = useRef<ReturnType<typeof setTimeout> | null>(null);
  const stRef = useRef(st);
  useEffect(() => { stRef.current = st; }, [st]);
  const [ticketUnread, setTicketUnread] = useState(0);
  const refreshTickets = useCallback(() => {
    if (!stRef.current.user) { setTicketUnread(0); return; }
    api.ticketSummary().then((r) => setTicketUnread(r.unread || 0)).catch(() => {});
  }, []);

  // live catalogue: the cached copy first (instant start, works offline), then the server's
  const loadCatalog = useCallback(async () => {
    if (API.mock) return;
    let cached = false;
    try {
      const raw = await readCatalogCache();
      if (raw) {
        const c = JSON.parse(raw) as { books: Book[]; categories: { key: string; name: string }[] };
        setCatalog(c.books, c.categories);
        cached = true;
      }
    } catch {} // an unreadable copy is replaced by the server's below
    const fresh = api.catalog().then((c) => {
      setCatalog(c.books, c.categories);
      setCatalogRev((n) => n + 1);
      writeCatalogCache(JSON.stringify(c)).catch(() => {});
    }).catch(() => {});
    if (!cached) await fresh; // first start: wait for the real catalogue (sample books are not for sale)
  }, []);

  // hydrate once
  useEffect(() => {
    Promise.all([AsyncStorage.getItem(KEY), loadCatalog()])
      .then(([raw]) => {
        if (!raw) return;
        const saved = JSON.parse(raw) as Persisted;
        if (!saved || saved.v !== 1) return;
        const base = initial();
        const library = saved.library ?? base.library;
        // never keep a digital edition in the cart that the user already owns (or any, in the Bazaar build)
        const cart = (saved.cart ?? []).filter((c) => c.format === 'print' || (!PRINT_ONLY && !library.some((l) => l.bookId === c.bookId && l.format === c.format)));
        // live: a saved coupon must be re-validated by the server (its details aren't cached)
        const coupon = API.mock ? saved.coupon ?? null : null;
        setSt({ ...base, ...saved, library, cart, coupon, settings: { ...base.settings, ...saved.settings } });
      })
      .catch(() => {})
      .finally(() => setHydrated(true));
  }, [loadCatalog]);

  // persist (debounced)
  useEffect(() => {
    if (!hydrated) return;
    if (saveT.current) clearTimeout(saveT.current);
    saveT.current = setTimeout(() => { AsyncStorage.setItem(KEY, JSON.stringify(st)).catch(() => {}); }, 300);
  }, [st, hydrated]);

  useEffect(() => { setToken(st.user?.token ?? null); }, [st.user]);
  useEffect(() => {
    // signed out by the server (password changed, device removed): the downloads go with the session
    setOnUnauthorized(() => { removeAllAudiobooks(); setTicketUnread(0); setSt((s) => ({ ...s, user: null, library: [], orders: [], wallet: 0, txns: [], devices: [], downloads: [], notifs: s.notifs.filter(localOnly) })); });
    return () => setOnUnauthorized(null);
  }, []);

  // live: pull the account's data from the server (on start, sign-in, return to the app, after a payment)
  const syncing = useRef(false);
  const sync = useCallback(async () => {
    if (API.mock || syncing.current) return;
    syncing.current = true;
    try {
      const [lib, wal, ords, devs, me, inbox, tickets] = await Promise.allSettled([api.library(), api.wallet(), api.orders(), api.devices(), api.me(), api.inbox(), api.ticketSummary()]);
      if (tickets.status === 'fulfilled') setTicketUnread(tickets.value.unread || 0);
      if (lib.status === 'fulfilled') {
        // owned books missing from the catalogue (e.g. unpublished later) still need to open
        let added = false;
        for (const it of lib.value) {
          if (it.book && !BOOKS.some((b) => b.id === String(it.bookId))) { BOOKS.push(toBook(it.book)); added = true; }
        }
        if (added) setCatalogRev((n) => n + 1);
      }
      setSt((s) => {
        if (!s.user) return s;
        const next: Partial<Persisted> = {};
        if (lib.status === 'fulfilled') {
          next.library = lib.value
            .filter((it: any) => it.format === 'ebook' || it.format === 'audio')
            .map((it: any): LibItem => {
              const local = s.library.find((l) => l.bookId === String(it.bookId) && l.format === it.format);
              const remote: LibItem = { bookId: String(it.bookId), format: it.format, progress: it.progress ?? 0, page: it.page ?? undefined, pages: it.pages ?? undefined, pos: it.pos ?? undefined, addedAt: it.addedAt ?? now(), lastAt: it.lastAt ?? undefined };
              // keep whichever position is newer (reading offline, then syncing)
              return local && (local.lastAt ?? 0) > (remote.lastAt ?? 0) ? { ...remote, progress: local.progress, page: local.page, pages: local.pages, pos: local.pos, lastAt: local.lastAt } : remote;
            });
        }
        if (wal.status === 'fulfilled') { next.wallet = wal.value.balance; next.txns = wal.value.txns; }
        if (ords.status === 'fulfilled') next.orders = ords.value.map(fromServerOrder).filter((o): o is Order => !!o);
        if (devs.status === 'fulfilled') next.devices = devs.value.map((d) => ({ id: String(d.id), name: d.name, at: d.at ?? now(), current: !!d.current }));
        if (me.status === 'fulfilled') next.user = { ...s.user, ...me.value, token: s.user.token };
        if (inbox.status === 'fulfilled') {
          next.notifs = mergeNotifs(s.notifs, inbox.value.map(inboxNotif));
        }
        return { ...s, ...next };
      });
    } finally {
      syncing.current = false;
    }
  }, []);
  // stable (used in effect dependencies)
  const clearCart = useCallback(() => setSt((s) => (s.cart.length || s.coupon ? { ...s, cart: [], coupon: null } : s)), []);

  const userKey = st.user?.token;
  useEffect(() => { if (hydrated && userKey) sync(); }, [hydrated, userKey, sync]);
  // demo mode has no sync(): read the tickets' badge from the sample data
  useEffect(() => { if (API.mock && hydrated) refreshTickets(); }, [hydrated, userKey, refreshTickets]);
  useEffect(() => {
    if (API.mock) return;
    let last = Date.now(); // start-up already synced
    const sub = AppState.addEventListener('change', (a) => {
      if (a === 'active' && Date.now() - last > 30000) { last = Date.now(); sync(); loadCatalog(); }
    });
    return () => sub.remove();
  }, [sync, loadCatalog]);

  // live: the cart goes to the server (debounced) — the admin can message people who left books in it
  const cartSent = useRef<string | null>(null);
  useEffect(() => {
    if (API.mock || !hydrated || !userKey) { cartSent.current = null; return; }
    const body = JSON.stringify(st.cart.map((c) => [c.bookId, c.format, c.qty]));
    if (body === cartSent.current) return;
    const t = setTimeout(() => {
      api.syncCart(stRef.current.cart).then(() => { cartSent.current = body; }).catch(() => {});
    }, 3000);
    return () => clearTimeout(t);
  }, [st.cart, hydrated, userKey]);

  // live: reading/listening position goes to the server too (debounced per book)
  const progressT = useRef<Record<string, ReturnType<typeof setTimeout>>>({});
  const pushProgress = useCallback((bookId: string, format: DigitalFormat, p: Partial<LibItem>) => {
    if (API.mock) return;
    const k = bookId + format;
    clearTimeout(progressT.current[k]);
    progressT.current[k] = setTimeout(() => {
      const s = stRef.current;
      const it = s.library.find((l) => l.bookId === bookId && l.format === format);
      if (it && s.user) api.progress(bookId, format, { page: it.page, pages: it.pages, pos: it.pos, progress: it.progress }).catch(() => {});
    }, 4000);
    void p;
  }, []);

  const up = useCallback((fn: (s: Persisted) => Partial<Persisted>) => setSt((s) => ({ ...s, ...fn(s) })), []);

  const totals = useMemo<Totals>(() => {
    let subtotal = 0, discount = 0, physical = 0, physicalCount = 0, items = 0;
    const lines: { format: FormatKey; amount: number; sale?: boolean }[] = [];
    for (const it of st.cart) {
      const f = formatOf(byId(it.bookId), it.format);
      if (!f) continue;
      items += it.qty;
      subtotal += (f.oldPrice ?? f.price) * it.qty;
      discount += ((f.oldPrice ?? f.price) - f.price) * it.qty;
      if (it.format === 'print') { physical += f.price * it.qty; physicalCount += it.qty; }
      lines.push({ format: it.format, amount: f.price * it.qty, sale: !!f.oldPrice });
    }
    let couponOff = 0, couponError: string | undefined;
    const c = st.coupon ? COUPONS.find((x) => x.code === st.coupon) : undefined;
    if (c) { const r = couponDiscount(c, lines); couponOff = r.off; couponError = r.error; }
    return { items, subtotal, discount, physical, physicalCount, couponOff, couponError, payable: subtotal - discount - couponOff };
  }, [st.cart, st.coupon]);

  const value = useMemo<Store>(() => {
    const owns = (bookId: string, format: FormatKey) => format !== 'print' && st.library.some((l) => l.bookId === bookId && l.format === format);
    return {
      ...st,
      hydrated,
      catalogRev,
      sync,
      ticketUnread,
      refreshTickets,
      clearCart,
      applyOrder: (so) => {
        const order = fromServerOrder(so);
        if (!order) return null;
        up((s) => {
          const digital = order.items.filter((l) => l.format !== 'print' && !s.library.some((x) => x.bookId === l.bookId && x.format === l.format));
          return {
            orders: [order, ...s.orders.filter((o) => o.id !== order.id)],
            cart: [],
            coupon: null,
            library: [...digital.map((l) => ({ bookId: l.bookId, format: l.format as DigitalFormat, progress: 0, addedAt: now() })), ...s.library],
            wallet: order.pay === 'wallet' ? Math.max(0, s.wallet - order.total) : s.wallet,
          };
        });
        sync();
        return order;
      },
      shippingRules,
      loggedIn: !!st.user,
      totals,

      add: (bookId, format) => up((s) => {
        if (format !== 'print' && PRINT_ONLY) return {}; // Bazaar build: digital editions are not sold
        if (format !== 'print' && s.library.some((l) => l.bookId === bookId && l.format === format)) return {};
        const ex = s.cart.find((x) => x.bookId === bookId && x.format === format);
        if (ex) return format === 'print' ? { cart: s.cart.map((x) => (x === ex ? { ...x, qty: Math.min(10, x.qty + 1) } : x)) } : {};
        return { cart: [...s.cart, { bookId, format, qty: 1 }] };
      }),
      remove: (bookId, format) => up((s) => ({ cart: s.cart.filter((x) => !(x.bookId === bookId && x.format === format)) })),
      setQty: (bookId, format, qty) => up((s) => ({
        cart: qty <= 0 ? s.cart.filter((x) => !(x.bookId === bookId && x.format === format)) : s.cart.map((x) => (x.bookId === bookId && x.format === format ? { ...x, qty: Math.min(10, qty) } : x)),
      })),
      inCart: (bookId, format) => st.cart.some((x) => x.bookId === bookId && x.format === format),
      setCoupon: (code) => up(() => ({ coupon: code })),

      signIn: (u) => up((s) => ({
        user: { ...u, name: u.name || s.user?.name || '' },
        devices: s.devices.length ? s.devices : [{ id: 'd1', name: 'این دستگاه', at: now(), current: true }],
      })),
      signOut: () => {
        if (!API.mock) {
          api.logout();
          removeAllAudiobooks(); // downloaded audiobooks belong to this account only
          // the server stops pushes to this device (POST /auth/logout); the account's messages leave the bell
          setTicketUnread(0);
          up((s) => ({ user: null, coupon: null, library: [], orders: [], wallet: 0, txns: [], devices: [], downloads: [], notifs: s.notifs.filter(localOnly) }));
          return;
        }
        setTicketUnread(0);
        up(() => ({ user: null, coupon: null }));
      },
      updateUser: (p) => up((s) => ({ user: s.user ? { ...s.user, ...p } : s.user })),

      owns,
      libItem: (bookId, format) => st.library.find((l) => l.bookId === bookId && l.format === format),
      updateProgress: (bookId, format, p) => {
        up((s) => ({ library: s.library.map((l) => (l.bookId === bookId && l.format === format ? { ...l, ...p, lastAt: now() } : l)) }));
        pushProgress(bookId, format, p);
      },

      placeOrder: (o) => {
        const lines: OrderLine[] = st.cart.map((c) => ({ ...c, price: formatOf(byId(c.bookId), c.format)?.price ?? 0 }));
        const hasPrint = lines.some((l) => l.format === 'print');
        const total = totals.payable + o.shipping + (o.packaging ?? 0);
        const order: Order = {
          id: o.id, at: now(), items: lines, subtotal: totals.subtotal, discount: totals.discount, coupon: st.coupon ?? undefined, couponOff: totals.couponOff,
          shipping: o.shipping, packaging: hasPrint ? o.packaging ?? 0 : 0, total, pay: o.pay, ship: hasPrint ? o.ship : undefined, address: hasPrint ? o.address : undefined,
          status: hasPrint ? 'processing' : 'delivered',
        };
        up((s) => {
          const digital = lines.filter((l) => l.format !== 'print' && !s.library.some((x) => x.bookId === l.bookId && x.format === l.format));
          return {
            orders: [order, ...s.orders],
            cart: [],
            coupon: null,
            library: [...digital.map((l) => ({ bookId: l.bookId, format: l.format as DigitalFormat, progress: 0, addedAt: now() })), ...s.library],
            wallet: o.pay === 'wallet' ? s.wallet - total : s.wallet,
            txns: o.pay === 'wallet' ? [{ id: rid(), at: now(), amount: -total, title: `خرید سفارش ${order.id}` }, ...s.txns] : s.txns,
            notifs: [{ id: rid(), at: now(), read: false, icon: hasPrint ? 'truck' : 'library', title: `سفارش ${order.id} ثبت شد`, body: hasPrint ? 'کتاب‌های چاپی در حال آماده‌سازی‌اند. کتاب‌های دیجیتال در کتابخانه شما هستند.' : 'کتاب‌ها به کتابخانه شما اضافه شدند.', to: { screen: 'OrderDetail', params: { id: order.id } } }, ...s.notifs],
          };
        });
        return order;
      },
      topUp: (amount, ref) => up((s) => ({ wallet: s.wallet + amount, txns: [{ id: ref, at: now(), amount, title: 'افزایش موجودی' }, ...s.txns] })),
      returnOrder: (id) => up((s) => {
        const o = s.orders.find((x) => x.id === id);
        if (!o || o.status === 'returned') return {};
        const refund = o.items.filter((i) => i.format === 'print').reduce((n, i) => n + i.price * i.qty, 0);
        return {
          orders: s.orders.map((x) => (x.id === id ? { ...x, status: 'returned' as const } : x)),
          wallet: s.wallet + refund,
          txns: [{ id: rid(), at: now(), amount: refund, title: `بازگشت وجه مرجوعی ${id}` }, ...s.txns],
        };
      }),

      toggleFav: (id) => up((s) => ({ favorites: s.favorites.includes(id) ? s.favorites.filter((x) => x !== id) : [id, ...s.favorites] })),
      isFav: (id) => st.favorites.includes(id),
      saveAddress: (a) => {
        const addr: Address = { ...a, id: a.id ?? rid() };
        up((s) => {
          const exists = s.addresses.some((x) => x.id === addr.id);
          return { addresses: exists ? s.addresses.map((x) => (x.id === addr.id ? addr : x)) : [...s.addresses, addr], defaultAddress: s.defaultAddress ?? addr.id };
        });
        return addr;
      },
      deleteAddress: (id) => up((s) => {
        const addresses = s.addresses.filter((x) => x.id !== id);
        return { addresses, defaultAddress: s.defaultAddress === id ? addresses[0]?.id ?? null : s.defaultAddress };
      }),
      setDefaultAddress: (id) => up(() => ({ defaultAddress: id })),
      markRead: (id) => up((s) => ({ notifs: s.notifs.map((n) => (!id || n.id === id ? { ...n, read: true } : n)) })),
      addNotif: (n) => up((s) => ({ notifs: mergeNotifs(s.notifs, [n]) })),
      setPushAsked: () => up(() => ({ pushAsked: now() })),
      addDownload: (bookId, format, realMb) => up((s) => {
        if (s.downloads.some((d) => d.bookId === bookId && d.format === format)) return {};
        const b = byId(bookId);
        const mb = realMb ?? (format === 'audio' ? Math.round((b.audioMinutes ?? 120) * 0.47) : Math.max(3, Math.round((b.pages ?? 200) / 9)));
        return { downloads: [{ bookId, format, mb, at: now(), expires: now() + 30 * DAY }, ...s.downloads] };
      }),
      removeDownload: (bookId, format) => {
        if (format === 'audio' && !API.mock) removeAudiobook(bookId);
        up((s) => ({ downloads: s.downloads.filter((d) => !(d.bookId === bookId && d.format === format)) }));
      },
      renewDownloads: () => up((s) => ({ downloads: s.downloads.map((d) => ({ ...d, expires: now() + 30 * DAY })) })),
      removeDevice: (id) => {
        up((s) => ({ devices: s.devices.filter((d) => d.id !== id || d.current) }));
        if (!API.mock) api.removeDevice(id).catch(() => {}).finally(() => sync());
      },
      addBookmark: (bookId, sec) => up((s) => ({ bookmarks: [{ id: rid(), bookId, sec: Math.floor(sec), at: now() }, ...s.bookmarks] })),
      removeBookmark: (id) => up((s) => ({ bookmarks: s.bookmarks.filter((x) => x.id !== id) })),
      addReview: (bookId, stars, text) => up((s) => ({ myReviews: [{ bookId, stars, text, at: now() }, ...s.myReviews.filter((r) => r.bookId !== bookId)] })),
      pushSearch: (q) => up((s) => {
        const t = q.trim();
        return t ? { searches: [t, ...s.searches.filter((x) => x !== t)].slice(0, 8) } : {};
      }),
      clearSearches: () => up(() => ({ searches: [] })),
      setSetting: (k, v) => up((s) => ({ settings: { ...s.settings, [k]: v } })),
      resetDemo: () => setSt(initial()),
    };
  }, [st, hydrated, totals, up, shippingRules, catalogRev, sync, ticketUnread, refreshTickets, pushProgress, clearCart]);

  return <Ctx.Provider value={value}>{children}</Ctx.Provider>;
}

export const useStore = () => {
  const v = useContext(Ctx);
  if (!v) throw new Error('StoreProvider missing');
  return v;
};

/** Most recently opened item of the library (for «ادامه مطالعه / شنیدن»). */
export const lastOpened = (lib: LibItem[], format?: DigitalFormat) =>
  [...lib].filter((l) => (!format || l.format === format) && l.lastAt && l.progress < 100).sort((a, b) => (b.lastAt ?? 0) - (a.lastAt ?? 0))[0];

export const ALL = BOOKS;
export const ORDER_STATUS: Record<OrderStatus, { label: string; tone: 'ok' | 'print' | 'red' | 'muted' }> = {
  processing: { label: 'در حال آماده‌سازی', tone: 'print' },
  shipped: { label: 'در حال ارسال', tone: 'print' },
  delivered: { label: 'تحویل شد', tone: 'ok' },
  cancelled: { label: 'لغو شد', tone: 'muted' },
  returned: { label: 'مرجوع شد', tone: 'red' },
};
