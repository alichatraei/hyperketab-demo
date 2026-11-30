// Printing/packaging + shipping rules for print books, and the free-shipping offers.
// Same JSON shape as the backend's GET /api/v1/shipping/rules (backend/app/Services/ShippingCalculator.php),
// so the app and the server always compute the same numbers. In mock mode DEFAULT_RULES is used.

/** Cost of printing + packaging by number of printed books in the order. */
export type PackagingTier = { min: number; max: number | null; cost: number; perExtra?: number };
export type ShippingMethod = { key: string; title: string; eta: string; cost: number; perExtra?: number; cities?: string[] };
/** amount: physical-book subtotal ≥ threshold (toman) · count: number of printed books ≥ threshold */
export type ShippingOffer = { type: 'amount' | 'count'; threshold: number; active: boolean };
export type ShippingRules = { packaging: PackagingTier[]; methods: ShippingMethod[]; offers: ShippingOffer[]; offerNote?: string };

export const DEFAULT_RULES: ShippingRules = {
  packaging: [
    { min: 1, max: 1, cost: 15000 },
    { min: 2, max: 2, cost: 22000 },
    { min: 3, max: 5, cost: 30000 },
    { min: 6, max: null, cost: 30000, perExtra: 4000 },
  ],
  methods: [
    { key: 'post', title: 'پست پیشتاز', eta: '۲ تا ۴ روز کاری', cost: 45000, perExtra: 5000 },
    { key: 'courier', title: 'پیک فوری', eta: 'تحویل همان روز · فقط تهران', cost: 65000, cities: ['تهران'] },
  ],
  offers: [
    { type: 'amount', threshold: 300000, active: true },
    { type: 'count', threshold: 3, active: true },
  ],
};

/** Cost for `n` items from a min/max tier table; the open-ended last tier adds perExtra per item above its min. */
function tierCost(tiers: PackagingTier[], n: number) {
  if (n <= 0) return 0;
  const t = tiers.find((x) => n >= x.min && (x.max == null || n <= x.max)) ?? tiers[tiers.length - 1];
  if (!t) return 0;
  return t.cost + (t.perExtra && n > t.min ? (n - t.min) * t.perExtra : 0);
}

export type OfferStatus = {
  /** at least one offer is active */
  available: boolean;
  /** an active offer is met → packaging and shipping are free */
  unlocked: boolean;
  /** what is still missing for the nearest offer (whichever needs less) */
  remainingAmount?: number;
  remainingCount?: number;
  /** 0–100 progress toward the nearest offer */
  progress: number;
  /** ready-to-show sentence */
  message: string;
};

export type ShippingQuote = { packaging: number; shipping: number; total: number; method?: ShippingMethod; offer: OfferStatus };

const faNum = (n: number) => String(Math.round(n)).replace(/\B(?=(\d{3})+(?!\d))/g, '٬').replace(/[0-9]/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[+d]);

export function offerStatus(rules: ShippingRules, physicalAmount: number, physicalCount: number): OfferStatus {
  const offers = rules.offers.filter((o) => o.active && o.threshold > 0);
  if (!offers.length) return { available: false, unlocked: false, progress: 0, message: '' };
  const met = offers.find((o) => (o.type === 'amount' ? physicalAmount : physicalCount) >= o.threshold);
  if (met) {
    return { available: true, unlocked: true, progress: 100, message: 'ارسال و بسته‌بندی این سفارش رایگان است.' };
  }
  // nearest offer = the one with the highest progress
  const scored = offers.map((o) => ({ o, p: ((o.type === 'amount' ? physicalAmount : physicalCount) / o.threshold) * 100 })).sort((a, b) => b.p - a.p);
  const amt = offers.find((o) => o.type === 'amount');
  const cnt = offers.find((o) => o.type === 'count');
  const remainingAmount = amt ? Math.max(0, amt.threshold - physicalAmount) : undefined;
  const remainingCount = cnt ? Math.max(0, cnt.threshold - physicalCount) : undefined;
  const parts = [
    remainingAmount != null ? `${faNum(remainingAmount)} تومان کتاب چاپی دیگر` : '',
    remainingCount != null ? `${faNum(remainingCount)} کتاب چاپی دیگر` : '',
  ].filter(Boolean);
  return {
    available: true, unlocked: false, remainingAmount, remainingCount,
    progress: Math.min(99, Math.round(scored[0].p)),
    message: `با خرید ${parts.join(' یا ')}، ارسال و بسته‌بندی رایگان می‌شود.` + (rules.offerNote ? ` ${rules.offerNote}` : ''),
  };
}

export const methodsFor = (rules: ShippingRules, city?: string) =>
  rules.methods.filter((m) => !m.cities?.length || (city != null && m.cities.includes(city.trim())));

export function quoteShipping(rules: ShippingRules, physicalAmount: number, physicalCount: number, methodKey?: string, city?: string): ShippingQuote {
  const offer = offerStatus(rules, physicalAmount, physicalCount);
  if (physicalCount <= 0) return { packaging: 0, shipping: 0, total: 0, offer };
  const methods = methodsFor(rules, city);
  const method = methods.find((m) => m.key === methodKey) ?? methods[0];
  const packaging = offer.unlocked ? 0 : tierCost(rules.packaging, physicalCount);
  const shipping = offer.unlocked || !method ? 0 : method.cost + (method.perExtra && physicalCount > 1 ? (physicalCount - 1) * method.perExtra : 0);
  return { packaging, shipping, total: packaging + shipping, method, offer };
}
