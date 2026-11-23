// Design tokens — mirror of the "برند و استایل" board on the design canvas.
// To switch to IRANYekan later: drop the TTFs in assets/fonts and change FONT_FILES + family names only.
//
// `colors` is a single mutable object: every component reads it at render time, so switching
// the palette (applyScheme) + remounting the navigation tree is enough to re-theme the whole app.

// Palette: warm "paper & ink" neutrals (stone scale) so book covers carry the colour;
// brand red is reserved for primary actions, prices on sale and the active tab.
// All text tokens meet WCAG AA (4.5:1) on bg / card / soft in both themes.
import { I18nManager, Platform } from 'react-native';

// Native RTL swaps left/right styles; the web build (dir="rtl" document) does not.
// Use these for the few absolutely-positioned details that must sit on a physical side.
const swapSides = Platform.OS !== 'web' && I18nManager.isRTL;
export const PHYS_RIGHT = (swapSides ? 'left' : 'right') as 'left' | 'right';
export const PHYS_LEFT = (swapSides ? 'right' : 'left') as 'left' | 'right';

const LIGHT = {
  red: '#C02E2C',
  redDark: '#9E2322',
  redTint: '#FBEFEE',
  ink: '#1C1917',
  text2: '#57534E',
  muted: '#78716C',
  bg: '#FFFFFF',
  card: '#FFFFFF',
  soft: '#F5F5F4',
  soft2: '#E7E5E4',
  border: '#ECEAE8',
  borderStrong: '#D6D3D1',
  track: '#E7E5E4',
  hero: '#F5F5F4',
  tabBar: 'rgba(255,255,255,0.96)',
  tabBorder: '#E7E5E4',
  coverBg: '#E7E5E4',
  overlay: 'rgba(12,10,9,0.5)',
  ebook: '#1D5FBF',
  ebookTint: '#EEF3FA',
  audio: '#6B3FC0',
  audioTint: '#F4F1F9',
  print: '#9A4A12',
  printTint: '#F8F3EE',
  promo: '#1C1917',
  ok: '#1E7A46',
  okTint: '#EAF4EE',
  gold: '#D99A0E',
  dark: '#1C1917',
  onDark: '#FFFFFF',
  onDark2: '#A8A29E',
};

export type Palette = typeof LIGHT;

const DARK: Palette = {
  red: '#EF5A55',
  redDark: '#C02E2C',
  redTint: '#2E1A19',
  ink: '#F5F5F4',
  text2: '#A8A29E',
  muted: '#8F8984',
  bg: '#0F0E0D',
  card: '#1A1817',
  soft: '#1C1A19',
  soft2: '#292524',
  border: '#292524',
  borderStrong: '#3A3532',
  track: '#292524',
  hero: '#1A1817',
  tabBar: 'rgba(15,14,13,0.96)',
  tabBorder: '#292524',
  coverBg: '#292524',
  overlay: 'rgba(0,0,0,0.62)',
  ebook: '#7AA9F0',
  ebookTint: '#16202E',
  audio: '#AE90EE',
  audioTint: '#1F1A2B',
  print: '#E0955A',
  printTint: '#2A2018',
  promo: '#1C1A19',
  ok: '#4CC27E',
  okTint: '#13241A',
  gold: '#F0B53A',
  dark: '#1C1A19',
  onDark: '#FFFFFF',
  onDark2: '#A8A29E',
};

/** Type scale (pt). Use these instead of ad-hoc sizes. */
export const type = { caption: 12, footnote: 13, subhead: 14, body: 15, callout: 16, headline: 17, title3: 19, title2: 22, title1: 26, large: 30 };
/** 4-pt spacing rhythm. */
export const space = { xs: 4, sm: 8, md: 12, lg: 16, xl: 24, xxl: 32 };

export const colors: Palette = { ...LIGHT };
export let isDark = false;

/** Swap the palette in place. Call before rendering the (re-mounted) tree. */
export function applyScheme(dark: boolean) {
  isDark = dark;
  Object.assign(colors, dark ? DARK : LIGHT);
}

export const radius = { sm: 8, md: 12, lg: 16, xl: 20, pill: 999 };

export const FONT_FILES = {
  'HK-Regular': require('../assets/fonts/Vazirmatn-Regular.ttf'),
  'HK-Medium': require('../assets/fonts/Vazirmatn-Medium.ttf'),
  'HK-Bold': require('../assets/fonts/Vazirmatn-Bold.ttf'),
  'HK-ExtraBold': require('../assets/fonts/Vazirmatn-ExtraBold.ttf'),
};

export type Weight = 'regular' | 'medium' | 'bold' | 'extrabold';
export const family: Record<Weight, string> = {
  regular: 'HK-Regular',
  medium: 'HK-Medium',
  bold: 'HK-Bold',
  extrabold: 'HK-ExtraBold',
};

const FA = '۰۱۲۳۴۵۶۷۸۹';
/** Latin digits → Persian digits */
export const fa = (v: string | number) => String(v).replace(/[0-9]/g, (d) => FA[+d]);
/** Persian / Arabic digits → Latin digits (for parsing user input) */
export const en = (v: string) => v.replace(/[۰-۹]/g, (d) => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d))).replace(/[٠-٩]/g, (d) => String('٠١٢٣٤٥٦٧٨٩'.indexOf(d)));
/** 32000 → ۳۲٬۰۰۰ */
export const price = (n: number) => fa(Math.round(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '٬'));
/** 09121234567 → ۰۹۱۲ ••• ۴۵۶۷ */
export const maskPhone = (p: string) => (p.length >= 11 ? fa(`${p.slice(0, 4)} ••• ${p.slice(-4)}`) : fa(p));
/** Jalali date, e.g. «۲۳ آبان ۱۴۰۵» */
export const faDate = (ts: number, withTime = false) => {
  try {
    return new Date(ts).toLocaleDateString('fa-IR', withTime ? { day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit' } : { day: 'numeric', month: 'long', year: 'numeric' });
  } catch {
    return fa(new Date(ts).toISOString().slice(0, 10));
  }
};
/** seconds → «۰۱:۲۳:۴۵» or «۲۳:۴۵» */
export const clock = (sec: number) => {
  const s = Math.max(0, Math.floor(sec)), h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), r = s % 60;
  const p = (n: number) => String(n).padStart(2, '0');
  return fa(h ? `${p(h)}:${p(m)}:${p(r)}` : `${p(m)}:${p(r)}`);
};
/** minutes → «۳ ساعت ۴۵ دقیقه» */
export const duration = (min: number) => {
  const h = Math.floor(min / 60), m = Math.round(min % 60);
  return fa([h ? `${h} ساعت` : '', m ? `${m} دقیقه` : ''].filter(Boolean).join(' ') || '۰ دقیقه');
};
