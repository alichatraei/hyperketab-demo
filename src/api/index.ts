// API layer. Every network call of the app goes through here.
// `API.mock = true` (default) answers locally so the app is fully usable without a backend.
// Flip it (or set `extra.api` in app.json) once the `hyperketab-api` WordPress plugin is deployed —
// the endpoint paths below are the contract proposed in README.md.
import Constants from 'expo-constants';
import { COUPONS, Coupon, FormatKey } from '../data/books';

type Extra = { api?: { base?: string; mock?: boolean } };
const extra = (Constants.expoConfig?.extra ?? {}) as Extra;

export const API = {
  base: extra.api?.base ?? 'https://hyperketab.com/wp-json/hyperketab/v1',
  mock: extra.api?.mock ?? true,
};

export class ApiError extends Error {
  constructor(message: string, public status = 0) { super(message); }
}

let token: string | null = null;
export const setToken = (t: string | null) => { token = t; };

async function http<T>(method: 'GET' | 'POST' | 'DELETE', path: string, body?: unknown): Promise<T> {
  let res: Response;
  try {
    res = await fetch(API.base + path, {
      method,
      headers: { 'Content-Type': 'application/json', ...(token ? { Authorization: `Bearer ${token}` } : {}) },
      body: body === undefined ? undefined : JSON.stringify(body),
    });
  } catch {
    throw new ApiError('اتصال به اینترنت برقرار نیست. دوباره تلاش کنید.');
  }
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new ApiError((data as any)?.message || 'خطایی رخ داد. دوباره تلاش کنید.', res.status);
  return data as T;
}

const wait = (ms = 600) => new Promise((r) => setTimeout(r, ms));
const rid = () => Math.random().toString(36).slice(2, 10);

export type ApiUser = { id: string; name: string; phone?: string; email?: string };
export type Session = { token: string; user: ApiUser; isNew?: boolean };

export const isPhone = (p: string) => /^09\d{9}$/.test(p);
export const isEmail = (e: string) => /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(e.trim());

/** Cart lines the coupon validator needs. */
export type CouponLine = { format: FormatKey; amount: number };
export type CouponResult = { coupon: Coupon; off: number };

export function couponDiscount(c: Coupon, lines: CouponLine[]): { off: number; error?: string } {
  const base = lines.filter((l) => !c.format || l.format === c.format).reduce((s, l) => s + l.amount, 0);
  const all = lines.reduce((s, l) => s + l.amount, 0);
  if (c.expires < Date.now()) return { off: 0, error: 'مهلت استفاده از این کد تمام شده است.' };
  if (c.format && base === 0) return { off: 0, error: 'این کد فقط برای کتاب‌های صوتی است.' };
  if (c.min && all < c.min) return { off: 0, error: `این کد برای خرید بالای ${c.min.toLocaleString('fa-IR')} تومان است.` };
  const off = c.percent ? Math.round((base * c.percent) / 100) : c.amount ?? 0;
  return { off: Math.min(off, c.max ?? Infinity, all) };
}

export const api = {
  /** POST /auth/otp → SMS a 5-digit code */
  async sendOtp(phone: string): Promise<{ ttl: number }> {
    if (!isPhone(phone)) throw new ApiError('شماره موبایل معتبر نیست. مثال: ۰۹۱۲۳۴۵۶۷۸۹');
    if (!API.mock) return http('POST', '/auth/otp', { phone });
    await wait();
    return { ttl: 105 };
  },

  /** POST /auth/verify → JWT */
  async verifyOtp(phone: string, code: string): Promise<Session> {
    if (!/^\d{5}$/.test(code)) throw new ApiError('کد تایید ۵ رقمی است.');
    if (!API.mock) return http('POST', '/auth/verify', { phone, code });
    await wait(700);
    if (code === '00000') throw new ApiError('کد واردشده اشتباه است.');
    return { token: 'mock.' + rid(), user: { id: 'HK-48213', name: 'کیان رضایی', phone }, isNew: false };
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
    if (!API.mock) return http('POST', '/cart/coupon', { code: c, lines });
    await wait(500);
    const coupon = COUPONS.find((x) => x.code === c);
    if (!coupon) throw new ApiError('کد تخفیف معتبر نیست.');
    const r = couponDiscount(coupon, lines);
    if (r.error) throw new ApiError(r.error);
    return { coupon, off: r.off };
  },

  /** POST /orders → WooCommerce order + Shaparak payment URL */
  async createOrder(payload: unknown): Promise<{ orderId: string; paymentUrl?: string }> {
    if (!API.mock) return http('POST', '/orders', payload);
    await wait(500);
    return { orderId: 'HK-' + Math.floor(248200 + Math.random() * 700) };
  },

  /** POST /wallet/topup */
  async topUp(amount: number): Promise<{ ref: string; paymentUrl?: string }> {
    if (amount < 10000) throw new ApiError('حداقل مبلغ افزایش موجودی ۱۰ هزار تومان است.');
    if (!API.mock) return http('POST', '/wallet/topup', { amount });
    await wait(500);
    return { ref: rid().toUpperCase() };
  },

  /** POST /support/tickets */
  async sendTicket(subject: string, body: string): Promise<{ id: string }> {
    if (subject.trim().length < 3 || body.trim().length < 10) throw new ApiError('موضوع و متن پیام را کامل بنویسید.');
    if (!API.mock) return http('POST', '/support/tickets', { subject, body });
    await wait(700);
    return { id: String(Math.floor(10000 + Math.random() * 89999)) };
  },
};
