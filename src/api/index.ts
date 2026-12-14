// API layer. Every network call of the app goes through here.
// `API.mock = true` (default) answers locally so the app is fully usable without a backend.
// Live mode: build with EXPO_PUBLIC_API_BASE set (scripts/deploy-pages.sh and scripts/build-android-release.sh
// do this by default) — the Laravel backend in backend/ (its routes/api.php is the contract).
import Constants from 'expo-constants';
import { Platform } from 'react-native';
import { Book, COUPONS, Coupon, FormatKey } from '../data/books';
import { DEFAULT_RULES, ShippingRules } from '../data/shipping';
import { Category, deviceName, getDeviceId, platformName, toBook, toCategory, toTxn, unwrap, WalletTxn } from './live';
import { mockTickets } from './mockTickets';

type Extra = { api?: { base?: string; mock?: boolean } };
const extra = (Constants.expoConfig?.extra ?? {}) as Extra;

// EXPO_PUBLIC_API_BASE (build/start-time env) switches to live mode against that server,
// e.g. a local backend: EXPO_PUBLIC_API_BASE=http://localhost:8091/api/v1 npx expo start --web
const ENV_BASE = process.env.EXPO_PUBLIC_API_BASE;
export const API = {
  base: ENV_BASE || extra.api?.base || 'https://api.hyperketab.com/api/v1',
  mock: ENV_BASE ? false : extra.api?.mock ?? true,
};

// Live: discount codes are the website's WooCommerce coupons (validated by the server), not the demo list.
if (!API.mock) COUPONS.splice(0, COUPONS.length);

export class ApiError extends Error {
  constructor(message: string, public status = 0) { super(message); }
}

let token: string | null = null;
export const setToken = (t: string | null) => { token = t; };

type Method = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';
async function http<T>(method: Method, path: string, body?: unknown): Promise<T> {
  let res: Response;
  try {
    res = await fetch(API.base + path, {
      method,
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        // this device, for the 3-device limit (non-ASCII names are URL-encoded; the server decodes them)
        'X-Device-Id': await getDeviceId(),
        'X-Device-Name': encodeURIComponent(deviceName()),
        'X-Platform': platformName(),
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
      },
      body: body === undefined ? undefined : JSON.stringify(body),
    });
  } catch {
    throw new ApiError('اتصال به اینترنت برقرار نیست. دوباره تلاش کنید.');
  }
  const data = await res.json().catch(() => ({}));
  // signed out elsewhere, or this device was removed from the account → sign in again
  if (token && (res.status === 401 || (res.status === 403 && (data as any)?.code === 'device_revoked'))) onUnauthorized?.();
  if (!res.ok) throw new ApiError((data as any)?.message || 'خطایی رخ داد. دوباره تلاش کنید.', res.status);
  return data as T;
}

/** POST multipart/form-data (a ticket message with its file). fetch sets the boundary itself. */
async function httpForm<T>(path: string, form: FormData): Promise<T> {
  let res: Response;
  try {
    res = await fetch(API.base + path, {
      method: 'POST',
      headers: {
        Accept: 'application/json',
        'X-Device-Id': await getDeviceId(),
        'X-Device-Name': encodeURIComponent(deviceName()),
        'X-Platform': platformName(),
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
      },
      body: form,
    });
  } catch {
    throw new ApiError('ارسال انجام نشد؛ اتصال اینترنت را بررسی کنید و دوباره تلاش کنید.');
  }
  const data = await res.json().catch(() => ({}));
  if (token && (res.status === 401 || (res.status === 403 && (data as any)?.code === 'device_revoked'))) onUnauthorized?.();
  if (res.status === 413) throw new ApiError('حجم فایل پیوست زیاد است.', 413);
  if (!res.ok) throw new ApiError((data as any)?.message || 'خطایی رخ داد. دوباره تلاش کنید.', res.status);
  return data as T;
}

/** a picked file as a form field: the web's File, or {uri, name, type} that React Native's fetch uploads */
async function appendFile(form: FormData, file: PickedFile) {
  if (Platform.OS === 'web') {
    const blob: Blob = file.file ? file.file : await (await fetch(file.uri)).blob();
    form.append('attachment', blob, file.name);
  } else {
    form.append('attachment', { uri: file.uri, name: file.name, type: file.mime } as any);
  }
}

/** Called when the server rejects our token (signed out elsewhere, device removed) — the store signs out. */
let onUnauthorized: (() => void) | null = null;
export const setOnUnauthorized = (fn: (() => void) | null) => { onUnauthorized = fn; };

const wait = (ms = 600) => new Promise((r) => setTimeout(r, ms));
const rid = () => Math.random().toString(36).slice(2, 10);

/** phoneVerified false → an e-mail sign-in whose website account has no SMS-verified mobile yet (ask to confirm one). */
export type ApiUser = { id: string; name: string; phone?: string | null; email?: string | null; phoneVerified?: boolean };

export type ReviewItem = { id: string; name: string; stars: number; text: string; at: number; mine?: boolean; status?: 'pending' | 'approved' | 'rejected' };
export type ReviewsData = { summary: { avg: number; count: number }; items: ReviewItem[] };
export type AppConfig = {
  support: { phone: string | null; email: string | null; hours: string | null; telegram?: string | null; whatsapp?: string | null };
  faq: { q: string; a: string }[];
  invite: { enabled: boolean };
  /** webKey: the server's VAPID public key (base64url) for Web Push; null → the web app can't get notifications */
  push?: { webKey: string | null };
};

/**
 * What a push (and its row in the bell) carries: a «پیام گروهی» (cid) and where tapping it goes, or a support reply
 * (link 'ticket', id = the ticket, mid = the reply).
 */
export type PushData = { cid?: string; link?: 'book' | 'category' | 'ticket'; id?: string; cat?: string; mid?: string };
export type InboxItem = { id: string; at: number; title: string; body: string; data: PushData; opened: boolean };
/** A browser's PushSubscription.toJSON() */
export type WebPushSubscription = { endpoint: string; keys: { p256dh: string; auth: string } };

/** «تیکت‌های پشتیبانی»: the server's TicketResource (backend/app/Http/Resources/TicketResource.php). */
export type TicketCategory = 'order' | 'payment' | 'reading' | 'account' | 'other';
/** open: waiting for support · answered · waiting: support asked the customer something · closed */
export type TicketStatus = 'open' | 'answered' | 'waiting' | 'closed';
/** url: a signed link that works for an hour (fetch the ticket again for a new one) */
export type TicketAttachment = { name: string; mime: string; size: number | null; image: boolean; url: string };
/** seen: (the customer's own messages) support has opened the ticket since */
export type TicketMessage = { id: string; from: 'customer' | 'staff'; body: string; at: number; seen: boolean; attachment: TicketAttachment | null };
export type Ticket = {
  id: string; subject: string; category: TicketCategory; status: TicketStatus; priority: 'low' | 'normal' | 'high';
  at: number; lastAt: number; /** support replies not opened yet */ unread: number;
  last: { from: 'customer' | 'staff'; text: string; at: number } | null;
  /** order number (HK-…) */ order: string | null; book: { id: string; title: string } | null;
  /** only from ticket(), openTicket(), replyTicket() and closeTicket() */ messages?: TicketMessage[];
};
export type TicketSummary = { unread: number; answered: number; open: number };
/** A picked image or PDF (src/components/attachment.ts); web: `file` is the browser's File */
export type PickedFile = { uri: string; name: string; mime: string; size?: number; file?: Blob };
export type NewTicket = { subject: string; body: string; category: TicketCategory; order?: string | null; bookId?: string | null; file?: PickedFile | null };

/** GET /home — what the admin placed on the home screen («صفحه اصلی اپ» in the panel); until = end of its schedule. */
export type HomeLink = { type: 'book'; id: string } | { type: 'category'; id: string; name: string } | { type: 'url'; url: string } | null;
export type HomeSlide = { id: string; image: string; title: string | null; link: HomeLink; until: string | null };
export type HomeBanner = HomeSlide & { kind: 'banner'; /** width ÷ height of the picture */ ratio: number | null };
export type HomeRow = { id: string; kind: 'books'; title: string; category: { id: string; name: string }; until: string | null };
export type HomeSlot = 'slot1' | 'slot2' | 'slot3' | 'slot4';
export type HomeData = { slider: HomeSlide[]; slots: Record<HomeSlot, (HomeBanner | HomeRow)[]> };
export type AudioPlaylistData = {
  owned: boolean;
  /** free-sample length in seconds (non-owners) */
  sampleSec: number | null;
  /** the chapter URLs stop working after this (ms) — fetch again */
  expiresAt: number;
  /** ext: the file's audio type, for offline copies */
  chapters: { n: number; title: string; sec: number; url: string; ext?: string }[];
};

/** What the checkout sends; the server ignores client prices and recomputes everything. */
export type OrderPayload = {
  items: { bookId: string; format: FormatKey; qty: number }[];
  coupon?: string | null;
  ship?: string;
  address?: { title?: string; receiver?: string; phone?: string; province?: string; city?: string; line?: string; plaque?: string; unit?: string; postal?: string; id?: string };
  pay: 'wallet' | 'gateway';
  expected?: { packaging: number; shipping: number; total: number };
};
/** OrderResource on the server (same field names as the app's Order). */
export type ServerOrder = {
  id: string; at: number; status: string; items: { bookId: string; format: FormatKey; qty: number; price: number; title?: string | null }[];
  subtotal: number; discount: number; coupon?: string | null; couponOff: number; packaging: number; shipping: number; freeShipping?: boolean;
  total: number; pay: 'wallet' | 'gateway'; ship?: string | null; address?: any; tracking?: string | null; paidAt?: number | null;
};
export type Session = { token: string; user: ApiUser; isNew?: boolean };

export const isPhone = (p: string) => /^09\d{9}$/.test(p);
export const isEmail = (e: string) => /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(e.trim());

/** Cart lines the coupon validator needs. */
export type CouponLine = { format: FormatKey; amount: number; /** has a struck-through old price */ sale?: boolean };
export type CouponResult = { coupon: Coupon; off: number };

// Same rules as the server's CouponService::discount() — keep them in step.
const FORMAT_GROUP: Record<FormatKey, string> = { ebook: 'کتاب‌های الکترونیک', audio: 'کتاب‌های صوتی', print: 'کتاب‌های چاپی' };
export function couponDiscount(c: Coupon, lines: CouponLine[]): { off: number; error?: string } {
  const inFormat = lines.filter((l) => !c.format || l.format === c.format);
  const sum = (ls: CouponLine[]) => ls.reduce((s, l) => s + l.amount, 0);
  const base = sum(c.excludeSale ? inFormat.filter((l) => !l.sale) : inFormat);
  const all = sum(lines);
  if (c.expires < Date.now()) return { off: 0, error: 'مهلت استفاده از این کد تمام شده است.' };
  if (c.format && sum(inFormat) === 0) return { off: 0, error: `این کد فقط برای ${FORMAT_GROUP[c.format]} است.` };
  if (c.excludeSale && base === 0) return { off: 0, error: 'این کد تخفیف برای کتاب‌های تخفیف‌دار قابل استفاده نیست.' };
  if (c.min && all < c.min) return { off: 0, error: `این کد برای خرید بالای ${c.min.toLocaleString('fa-IR')} تومان است.` };
  if (c.maxSpend && all > c.maxSpend) return { off: 0, error: `این کد برای خرید تا سقف ${c.maxSpend.toLocaleString('fa-IR')} تومان است.` };
  const off = c.percent ? Math.round((base * c.percent) / 100) : c.amount ?? 0;
  // never more than the lines the coupon applies to (same rule as the server's CouponService)
  return { off: Math.min(off, c.max ?? Infinity, base) };
}

/** A code request's reply; a server from before 4-digit codes sends no length (its codes have 5). */
const otpReply = (r: { ttl: number; length?: number }) => ({ ttl: r.ttl, length: r.length && r.length >= 4 && r.length <= 6 ? r.length : 5 });

export const api = {
  /** GET /shipping/rules — printing/packaging tiers, shipping methods and free-shipping offers set in the admin panel */
  async shippingRules(): Promise<ShippingRules> {
    if (!API.mock) return http('GET', '/shipping/rules');
    return DEFAULT_RULES;
  },

  /** POST /auth/otp → SMS a code; `length` = its digits (any_length: this app sizes the code screen from the reply) */
  async sendOtp(phone: string): Promise<{ ttl: number; length: number }> {
    if (!isPhone(phone)) throw new ApiError('شماره موبایل معتبر نیست. مثال: ۰۹۱۲۳۴۵۶۷۸۹');
    if (!API.mock) return otpReply(await http('POST', '/auth/otp', { phone, any_length: true }));
    await wait();
    return { ttl: 105, length: 4 };
  },

  /** POST /auth/verify → JWT */
  async verifyOtp(phone: string, code: string): Promise<Session> {
    if (!/^\d{4,6}$/.test(code)) throw new ApiError('کد تایید را کامل وارد کنید.');
    if (!API.mock) return http('POST', '/auth/verify', { phone, code, device_id: await getDeviceId(), device_name: deviceName(), platform: platformName() });
    await wait(700);
    if (/^0+$/.test(code)) throw new ApiError('کد واردشده اشتباه است.');
    return { token: 'mock.' + rid(), user: { id: 'HK-48213', name: 'کیان رضایی', phone }, isNew: false };
  },

  /** POST /me/phone/otp — «confirm your mobile» (signed in by e-mail): SMS a code to the number */
  async linkPhoneOtp(phone: string): Promise<{ ttl: number; length: number }> {
    if (!isPhone(phone)) throw new ApiError('شماره موبایل معتبر نیست. مثال: ۰۹۱۲۳۴۵۶۷۸۹');
    if (!API.mock) return otpReply(await http('POST', '/me/phone/otp', { phone, any_length: true }));
    await wait();
    return { ttl: 105, length: 4 };
  },
  /** POST /me/phone/verify — saves the number as the website account's verified mobile */
  async linkPhoneVerify(phone: string, code: string): Promise<ApiUser> {
    if (!/^\d{4,6}$/.test(code)) throw new ApiError('کد تایید را کامل وارد کنید.');
    if (!API.mock) return unwrap(await http<any>('POST', '/me/phone/verify', { phone, code }));
    await wait(600);
    return { id: 'HK-48213', name: '', phone, phoneVerified: true };
  },

  /** POST /auth/login */
  async login(email: string, password: string): Promise<Session> {
    if (!isEmail(email)) throw new ApiError('ایمیل معتبر نیست.');
    if (password.length < 6) throw new ApiError('رمز عبور دست‌کم ۶ کاراکتر است.');
    if (!API.mock) return http('POST', '/auth/login', { email, password });
    await wait(700);
    return { token: 'mock.' + rid(), user: { id: 'HK-48213', name: 'کیان رضایی', phone: '09121234567', email: email.trim().toLowerCase() } };
  },

  /** POST /auth/register */
  async register(name: string, email: string, password: string): Promise<Session> {
    if (name.trim().length < 2) throw new ApiError('نام و نام خانوادگی را وارد کنید.');
    if (!isEmail(email)) throw new ApiError('ایمیل معتبر نیست.');
    if (password.length < 6) throw new ApiError('رمز عبور دست‌کم ۶ کاراکتر است.');
    if (!API.mock) return http('POST', '/auth/register', { name, email, password });
    await wait(800);
    return { token: 'mock.' + rid(), user: { id: 'HK-' + Math.floor(10000 + Math.random() * 89999), name: name.trim(), email: email.trim().toLowerCase() }, isNew: true };
  },

  /** POST /auth/forgot → reset link by email */
  async forgotPassword(email: string): Promise<void> {
    if (!isEmail(email)) throw new ApiError('ایمیل معتبر نیست.');
    if (!API.mock) return http('POST', '/auth/forgot', { email });
    await wait();
  },

  /** POST /cart/coupon */
  async validateCoupon(code: string, lines: CouponLine[]): Promise<CouponResult> {
    const c = code.trim().toUpperCase();
    if (!c) throw new ApiError('کد تخفیف را وارد کنید.');
    if (!API.mock) {
      // a WooCommerce coupon: remember it so the cart's totals (couponDiscount) can apply it like the server does
      const r = await http<CouponResult>('POST', '/cart/coupon', { code: c, lines });
      const i = COUPONS.findIndex((x) => x.code === r.coupon.code);
      if (i >= 0) COUPONS[i] = r.coupon; else COUPONS.push(r.coupon);
      return r;
    }
    await wait(500);
    const coupon = COUPONS.find((x) => x.code === c);
    if (!coupon) throw new ApiError('کد تخفیف معتبر نیست.');
    const r = couponDiscount(coupon, lines);
    if (r.error) throw new ApiError(r.error);
    return { coupon, off: r.off };
  },

  /** POST /orders → paid order (wallet) or a Zibal payment URL (gateway). Prices are recomputed on the server. */
  async createOrder(payload: OrderPayload): Promise<{ orderId: string; order?: ServerOrder; paymentUrl?: string }> {
    if (!API.mock) {
      return http('POST', '/orders', {
        items: payload.items.map((i) => ({ book_id: i.bookId, format: i.format, qty: i.qty })),
        coupon: payload.coupon ?? undefined,
        ship: payload.ship,
        address: payload.address ? { ...payload.address, id: undefined } : undefined,
        pay: payload.pay,
        expected: payload.expected,
        // where the bank sends the customer back: the native app's deep link or the web app
        return_to: Platform.OS === 'web' ? 'web' : 'app',
      });
    }
    await wait(500);
    return { orderId: 'HK-' + Math.floor(248200 + Math.random() * 700) };
  },

  /** POST /wallet/topup → Zibal payment URL; the TeraWallet balance is credited after the bank confirms */
  async topUp(amount: number): Promise<{ ref: string; paymentUrl?: string }> {
    if (amount < 10000) throw new ApiError('حداقل مبلغ افزایش موجودی ۱۰ هزار تومان است.');
    if (!API.mock) return http('POST', '/wallet/topup', { amount, return_to: Platform.OS === 'web' ? 'web' : 'app' });
    await wait(500);
    return { ref: rid().toUpperCase() };
  },

  /* ---------- live-only reads (the store calls these when API.mock is false) ---------- */

  /** GET /catalog (all pages) + GET /categories */
  async catalog(): Promise<{ books: Book[]; categories: Category[] }> {
    const books: Book[] = [];
    for (let page = 1; page <= 50; page++) {
      const r = await http<any>('GET', `/catalog?per_page=60&page=${page}`);
      books.push(...(r.data ?? []).map(toBook));
      if (!r.meta || page >= (r.meta.last_page ?? 1)) break;
    }
    const cats = unwrap<any[]>(await http<any>('GET', '/categories'));
    return { books, categories: (cats ?? []).map(toCategory) };
  },
  async me(): Promise<ApiUser> { return unwrap(await http<any>('GET', '/me')); },
  async updateMe(p: { name?: string; email?: string }): Promise<ApiUser> { return unwrap(await http<any>('PATCH', '/me', p)); },
  async logout(): Promise<void> { await http('POST', '/auth/logout').catch(() => {}); },
  /** GET /library → owned ebooks/audiobooks with reading progress (+ the book, in case it's not in the catalogue) */
  async library(): Promise<any[]> { return unwrap(await http<any>('GET', '/library')); },
  async progress(bookId: string, format: 'ebook' | 'audio', p: { page?: number; pages?: number; pos?: number; progress: number }): Promise<void> {
    await http('POST', `/progress/${bookId}`, { format, page: p.page, pages: p.pages, position_sec: p.pos, progress: p.progress });
  },
  async wallet(): Promise<{ balance: number; txns: WalletTxn[] }> {
    const r = await http<any>('GET', '/wallet');
    return { balance: Number(r.balance) || 0, txns: (r.transactions ?? []).map(toTxn) };
  },
  async orders(): Promise<ServerOrder[]> { return unwrap(await http<any>('GET', '/orders')); },
  async devices(): Promise<{ id: string; name: string; at: number; current?: boolean }[]> { return unwrap(await http<any>('GET', '/devices')); },
  async removeDevice(id: string): Promise<void> { await http('DELETE', `/devices/${id}`); },
  /**
   * POST /license/{book} — the reader's licence. The native app gets the full key (owners) or the sample key; the web
   * app gets no key, only `mode: 'pages'` and `pageCount` (see bookPage).
   */
  async licence(bookId: string, sample = false): Promise<Record<string, unknown>> { return http('POST', `/license/${bookId}`, { sample }); },
  /**
   * GET /audio/{book} — the audiobook as signed, short-lived chapter URLs (owners), or only the free
   * sample (everyone else). The player streams them directly; no token in the URL.
   */
  async audio(bookId: string): Promise<AudioPlaylistData> { return http('GET', `/audio/${bookId}`); },
  /** GET /books/{id}/reviews — approved reviews (app + website), plus the signed-in reader's own pending one */
  async reviews(bookId: string): Promise<ReviewsData> { return http('GET', `/books/${bookId}/reviews`); },
  /** POST /books/{id}/reviews — buyers only; shown after moderation */
  async postReview(bookId: string, stars: number, text: string): Promise<{ review: ReviewItem; message?: string }> {
    return http('POST', `/books/${bookId}/reviews`, { stars, text });
  },
  /** GET /app/config — support contacts, FAQ and feature switches set in the admin panel */
  async appConfig(): Promise<AppConfig> { return http('GET', '/app/config'); },
  /** GET /home — the top slider and the in-scroll slots set in the admin panel (demo: none) */
  async home(): Promise<HomeData> { return http('GET', '/home'); },
  /** GET /files/{book} — the encrypted envelope (raw JSON text, handed to the reader as-is) */
  async bookFile(bookId: string, sample = false): Promise<string> {
    const res = await fetch(`${API.base}/files/${bookId}${sample ? '?sample=1' : ''}`, {
      headers: { Accept: 'application/json', 'X-Device-Id': await getDeviceId(), ...(token ? { Authorization: `Bearer ${token}` } : {}) },
    }).catch(() => { throw new ApiError('اتصال به اینترنت برقرار نیست. دوباره تلاش کنید.'); });
    const text = await res.text();
    if (!res.ok) { let m = ''; try { m = JSON.parse(text).message; } catch {} throw new ApiError(m || 'دریافت فایل کتاب ممکن نشد.', res.status); }
    return text;
  },

  /**
   * GET /pages/{book}/{n} — one page (1-based) as a PDF of its own, stamped with the reader's account (web reader;
   * the web app never gets the whole file or its key)
   */
  async bookPage(bookId: string, page: number, sample = false): Promise<ArrayBuffer> {
    const res = await fetch(`${API.base}/pages/${bookId}/${Math.floor(page)}${sample ? '?sample=1' : ''}`, {
      headers: {
        Accept: 'application/pdf, application/json',
        'X-Device-Id': await getDeviceId(),
        'X-Device-Name': encodeURIComponent(deviceName()),
        'X-Platform': platformName(),
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
      },
    }).catch(() => { throw new ApiError('اتصال به اینترنت برقرار نیست. دوباره تلاش کنید.'); });
    if (!res.ok) {
      const data = await res.json().catch(() => ({}));
      if (token && (res.status === 401 || (res.status === 403 && (data as any)?.code === 'device_revoked'))) onUnauthorized?.();
      throw new ApiError((data as any)?.message || (res.status === 429 ? 'صفحه‌ها خیلی سریع ورق خوردند؛ چند ثانیه صبر کنید.' : 'دریافت صفحه ممکن نشد.'), res.status);
    }
    return res.arrayBuffer();
  },

  /**
   * PUT /push/token — where this device gets the admin's «پیام‌های گروهی»: the Android app's FCM token, or the web
   * app's push subscription. Sent on every start while notifications are on (keeps it fresh).
   */
  async pushRegister(provider: 'fcm' | 'webpush', token: string | WebPushSubscription): Promise<void> {
    if (API.mock) return;
    await http('PUT', '/push/token', { provider, token });
  },
  /** DELETE /push/token — notifications turned off, or signing out: no more pushes to this device */
  async pushUnregister(): Promise<void> {
    if (API.mock) return;
    await http('DELETE', '/push/token');
  },
  /** GET /me/notifications — the messages the shop sent this customer (the last 30 days) */
  async inbox(): Promise<InboxItem[]> {
    if (API.mock) return [];
    return (await http<{ items: InboxItem[] }>('GET', '/me/notifications')).items ?? [];
  },
  /** POST /me/notifications/{campaign}/opened — counts the open in the admin panel (once) */
  async inboxOpened(cid: string): Promise<void> {
    if (API.mock || !/^\d+$/.test(cid)) return;
    await http('POST', `/me/notifications/${cid}/opened`);
  },
  /** PUT /me/cart — the cart, for the «سبد خرید پر» audience of the admin's messages */
  async syncCart(items: { bookId: string; format: FormatKey; qty: number }[]): Promise<void> {
    if (API.mock) return;
    const lines = items.filter((i) => /^\d+$/.test(i.bookId)).map((i) => ({ book_id: Number(i.bookId), format: i.format, qty: i.qty }));
    await http('PUT', '/me/cart', { items: lines });
  },

  /* ---------- «تیکت‌های پشتیبانی» (answered from both admin panels) ---------- */

  /** GET /support/tickets — the latest activity first, without messages */
  async tickets(): Promise<Ticket[]> {
    if (API.mock) { await wait(300); return mockTickets.list(); }
    return (await http<{ items: Ticket[] }>('GET', '/support/tickets')).items ?? [];
  },
  /** GET /support/tickets/{id} — with its messages; support's replies count as read from now */
  async ticket(id: string): Promise<Ticket> {
    if (API.mock) { await wait(250); return mockTickets.get(id); }
    return (await http<{ ticket: Ticket }>('GET', `/support/tickets/${id}`)).ticket;
  },
  /** POST /support/tickets — a new ticket with its first message (and an optional image or PDF) */
  async openTicket(t: NewTicket): Promise<Ticket> {
    if (t.subject.trim().length < 3) throw new ApiError('موضوع تیکت را بنویسید.');
    if (t.body.trim().length < 10) throw new ApiError('متن پیام را کامل‌تر بنویسید (دست‌کم ۱۰ حرف).');
    if (API.mock) { await wait(700); return mockTickets.open(t); }
    const fields: Record<string, string> = { subject: t.subject.trim(), body: t.body.trim(), category: t.category };
    if (t.order) fields.order = t.order;
    if (t.bookId && /^\d+$/.test(t.bookId)) fields.book_id = t.bookId;
    if (!t.file) return (await http<{ ticket: Ticket }>('POST', '/support/tickets', fields)).ticket;
    const form = new FormData();
    for (const [k, v] of Object.entries(fields)) form.append(k, v);
    await appendFile(form, t.file);
    return (await httpForm<{ ticket: Ticket }>('/support/tickets', form)).ticket;
  },
  /** POST /support/tickets/{id}/messages — text and/or a file; a closed ticket opens again */
  async replyTicket(id: string, body: string, file?: PickedFile | null): Promise<Ticket> {
    if (!body.trim() && !file) throw new ApiError('متن پیام را بنویسید یا فایلی پیوست کنید.');
    if (API.mock) { await wait(500); return mockTickets.reply(id, body, file); }
    if (!file) return (await http<{ ticket: Ticket }>('POST', `/support/tickets/${id}/messages`, { body: body.trim() })).ticket;
    const form = new FormData();
    if (body.trim()) form.append('body', body.trim());
    await appendFile(form, file);
    return (await httpForm<{ ticket: Ticket }>(`/support/tickets/${id}/messages`, form)).ticket;
  },
  /** POST /support/tickets/{id}/close */
  async closeTicket(id: string): Promise<Ticket> {
    if (API.mock) { await wait(400); return mockTickets.close(id); }
    return (await http<{ ticket: Ticket }>('POST', `/support/tickets/${id}/close`)).ticket;
  },
  /** GET /support/summary — {unread} is the badge on «تیکت‌های پشتیبانی» */
  async ticketSummary(): Promise<TicketSummary> {
    if (API.mock) return mockTickets.summary();
    return http('GET', '/support/summary');
  },
};
