// Mock catalogue — replaced later by the WooCommerce + hyperketab-api endpoints (see src/api).
export type FormatKey = 'ebook' | 'audio' | 'print';

export type Format = {
  key: FormatKey;
  price: number;
  oldPrice?: number;
  meta: string;
};

/** A digital edition the website prices (BookFix) that the app can't sell yet — its file isn't uploaded, or it is a
 *  summary. Shown on the book page as «به‌زودی»; never in prices, filters or the cart. */
export type UpcomingKey = 'ebook' | 'audio' | 'summary';
export type Upcoming = { key: UpcomingKey; price: number };

export type Chapter = { n: number; title: string; sec: number };

export type Book = {
  id: string;
  title: string;
  author: string;
  translator?: string;
  narrator?: string;
  publisher: string;
  year: number;
  pages?: number;
  rating: number;
  reviews: number;
  sales: number;
  addedAt: number;
  category: string;
  tags: string[];
  description: string;
  formats: Format[];
  upcoming?: Upcoming[];
  /** the website's WooCommerce product id (its «ادامه و خرید در اپلیکیشن» links open the book by it) */
  wcId?: string;
  audioMinutes?: number;
  audioDuration?: string;
  chapters?: Chapter[];
  /** Cover image URL from the server; without it a designed cover is drawn. */
  cover?: string;
};

export const COVER = require('../../assets/cover.jpg');

/** The book's page on the website, for sharing: WordPress sends ?p=<product id> on to the product's own address.
 *  A book with no website product gets a product search for its title there. */
export const siteUrl = (b: Pick<Book, 'wcId' | 'title'>) =>
  b.wcId ? `https://hyperketab.com/?p=${encodeURIComponent(b.wcId)}` : `https://hyperketab.com/?post_type=product&s=${encodeURIComponent(b.title)}`;

const FA = '۰۱۲۳۴۵۶۷۸۹';
const fa = (v: string | number) => String(v).replace(/[0-9]/g, (d) => FA[+d]);
const dur = (min: number) => {
  const h = Math.floor(min / 60), m = min % 60;
  return fa([h ? `${h} ساعت` : '', m ? `${m} دقیقه` : ''].filter(Boolean).join(' '));
};
const ORDINAL = ['یکم', 'دوم', 'سوم', 'چهارم', 'پنجم', 'ششم', 'هفتم', 'هشتم', 'نهم', 'دهم', 'یازدهم', 'دوازدهم'];
function makeChapters(min: number): Chapter[] {
  const n = Math.max(3, Math.min(12, Math.round(min / 45)));
  const total = min * 60;
  const out: Chapter[] = [];
  let used = 0;
  for (let i = 0; i < n; i++) {
    const w = 0.8 + ((i * 37) % 9) / 20; // deterministic, slightly uneven lengths
    out.push({ n: i + 1, title: `فصل ${ORDINAL[i]}`, sec: w });
    used += w;
  }
  return out.map((c) => ({ ...c, sec: Math.round((c.sec / used) * total) }));
}

const DAY = 86400000;
const NOW = Date.UTC(2026, 10, 20);

type Seed = Omit<Book, 'reviews' | 'sales' | 'addedAt' | 'audioDuration' | 'chapters'> & { sales?: number; ageDays?: number };
const b = (x: Seed): Book => {
  const n = Number(x.id);
  const audioMinutes = x.audioMinutes;
  return {
    ...x,
    reviews: 300 + n * 137,
    sales: x.sales ?? 1000 - n * 41,
    addedAt: NOW - (x.ageDays ?? n * 9) * DAY,
    audioDuration: audioMinutes ? dur(audioMinutes) : undefined,
    chapters: audioMinutes ? makeChapters(audioMinutes) : undefined,
  };
};

export const BOOKS: Book[] = [
  b({ id: '1', title: 'بیشعوری', author: 'خاویر کرمنت', translator: 'محمود فرجامی', narrator: 'آرمان سلطان‌زاده', publisher: 'نشر نو', year: 1398, pages: 224, rating: 4.6, category: 'روانشناسی', tags: ['طنز', 'روانشناسی اجتماعی', 'ترجمه'], sales: 1480, ageDays: 40,
    description: 'کتابی طنز و بی‌پرده درباره رفتارهای خودخواهانه و بی‌ملاحظه‌ای که هر روز در خیابان، محل کار و خانواده می‌بینیم. نویسنده «بیشعوری» را مثل یک بیماری توصیف می‌کند؛ نشانه‌هایش را برمی‌شمارد، شیوه سرایتش را توضیح می‌دهد و راه‌هایی برای شناخت و درمانش پیشنهاد می‌کند.',
    audioMinutes: 225, formats: [
      { key: 'ebook', price: 32000, oldPrice: 40000, meta: 'PDF – ۲۲۴ صفحه' },
      { key: 'audio', price: 48000, meta: '۳ ساعت ۴۵ دقیقه' },
      { key: 'print', price: 75000, meta: 'رقعی · شومیز' },
    ] }),
  b({ id: '2', title: 'سووشون', author: 'سیمین دانشور', publisher: 'خوارزمی', year: 1349, pages: 394, rating: 4.7, category: 'رمان', tags: ['رمان ایرانی', 'کلاسیک', 'شیراز'],
    description: 'روایت زری، زنی در شیراز سال‌های جنگ جهانی دوم، که می‌کوشد خانواده‌اش را از آشوب بیرون نگه دارد. رمانی درباره شجاعت، وفاداری و هزینه ایستادگی که از ماندگارترین آثار ادبیات فارسی است.',
    formats: [
      { key: 'ebook', price: 89000, meta: 'EPUB – ۳۹۴ صفحه' },
      { key: 'print', price: 165000, meta: 'رقعی · گالینگور' },
    ] }),
  b({ id: '3', title: 'کلیدر', author: 'محمود دولت‌آبادی', publisher: 'فرهنگ معاصر', year: 1363, pages: 2836, rating: 4.8, category: 'رمان', tags: ['رمان ایرانی', 'حماسی', 'خراسان'], ageDays: 3,
    description: 'حماسه‌ای ده‌جلدی از زندگی ایل‌های کرد خراسان و قهرمانی به نام گل‌محمد. دولت‌آبادی با نثری غنی، تصویری کم‌نظیر از طبیعت، فقر و مقاومت روستاییان ایران می‌سازد.',
    formats: [
      { key: 'ebook', price: 120000, meta: 'EPUB – ۱۰ جلد' },
      { key: 'print', price: 980000, meta: 'وزیری – ۱۰ جلد' },
    ] }),
  b({ id: '4', title: 'شازده کوچولو', author: 'آنتوان دو سنت‌اگزوپری', translator: 'احمد شاملو', narrator: 'مهتاب نوری', publisher: 'نگاه', year: 1323, pages: 96, rating: 4.9, category: 'کودک', tags: ['کودک و نوجوان', 'فلسفی', 'ترجمه'], sales: 1320,
    description: 'خلبانی در صحرا با شاهزاده‌ای کوچک از سیاره‌ای دوردست آشنا می‌شود. قصه‌ای ساده و عمیق درباره دوستی، مسئولیت و چیزهایی که فقط با دل دیده می‌شوند؛ برای کودکان و بزرگ‌ترهایی که کودکی‌شان را فراموش نکرده‌اند.',
    audioMinutes: 130, formats: [
      { key: 'ebook', price: 25000, oldPrice: 35000, meta: 'PDF – ۹۶ صفحه' },
      { key: 'audio', price: 39000, meta: '۲ ساعت ۱۰ دقیقه' },
      { key: 'print', price: 95000, meta: 'خشتی · گالینگور' },
    ] }),
  b({ id: '5', title: 'صد سال تنهایی', author: 'گابریل گارسیا مارکز', translator: 'بهمن فرزانه', narrator: 'فرهاد صبوری', publisher: 'امیرکبیر', year: 1346, pages: 448, rating: 4.7, category: 'رمان', tags: ['رئالیسم جادویی', 'ترجمه', 'کلاسیک'],
    description: 'هفت نسل از خاندان بوئندیا در دهکده خیالی ماکوندو. مارکز واقعیت و افسانه را چنان در هم می‌بافد که تاریخ یک خانواده به تاریخ یک قاره بدل می‌شود.',
    audioMinutes: 1100, formats: [
      { key: 'ebook', price: 78000, meta: 'EPUB – ۴۴۸ صفحه' },
      { key: 'audio', price: 95000, meta: '۱۸ ساعت ۲۰ دقیقه' },
      { key: 'print', price: 190000, meta: 'رقعی · شومیز' },
    ] }),
  b({ id: '6', title: 'ملت عشق', author: 'الیف شافاک', translator: 'ارسلان فصیحی', narrator: 'سارا رضایی', publisher: 'ققنوس', year: 1391, pages: 512, rating: 4.5, category: 'رمان', tags: ['عرفانی', 'ترجمه', 'پرفروش'], sales: 1650,
    description: 'دو داستان موازی: اللا، زنی در آمریکای امروز، و دیدار شمس و مولانا در قونیه قرن هفتم. رمانی درباره عشق، تحول و چهل قاعده‌ای که مسیر زندگی را عوض می‌کنند.',
    audioMinutes: 840, formats: [
      { key: 'ebook', price: 58000, oldPrice: 72000, meta: 'EPUB – ۵۱۲ صفحه' },
      { key: 'audio', price: 85000, meta: '۱۴ ساعت' },
      { key: 'print', price: 210000, meta: 'رقعی · شومیز' },
    ] }),
  b({ id: '7', title: 'کیمیاگر', author: 'پائولو کوئیلو', translator: 'آرش حجازی', narrator: 'علی همت', publisher: 'کاروان', year: 1377, pages: 184, rating: 4.4, category: 'رمان', tags: ['الهام‌بخش', 'ترجمه'],
    description: 'سانتیاگو، چوپانی جوان از اندلس، به دنبال گنجی که در خواب دیده راهی مصر می‌شود. سفری درباره گوش دادن به دل و دنبال کردن «افسانه شخصی».',
    audioMinutes: 290, formats: [
      { key: 'ebook', price: 29000, meta: 'EPUB – ۱۸۴ صفحه' },
      { key: 'audio', price: 45000, meta: '۴ ساعت ۵۰ دقیقه' },
    ] }),
  b({ id: '8', title: 'عادت‌های اتمی', author: 'جیمز کلیر', translator: 'هادی بهمنی', narrator: 'کامران ملکی', publisher: 'نشر نوین', year: 1398, pages: 320, rating: 4.6, category: 'کسب‌وکار', tags: ['خودسازی', 'بهره‌وری', 'ترجمه'], sales: 1550,
    description: 'تغییرهای کوچک، نتیجه‌های بزرگ. کلیر نشان می‌دهد چطور با چهار قانون ساده می‌توان عادت خوب ساخت، عادت بد را کنار گذاشت و یک درصد بهتر شدن در روز را به تحولی ماندگار تبدیل کرد.',
    audioMinutes: 395, formats: [
      { key: 'ebook', price: 65000, oldPrice: 81000, meta: 'PDF – ۳۲۰ صفحه' },
      { key: 'audio', price: 79000, meta: '۶ ساعت ۳۵ دقیقه' },
      { key: 'print', price: 185000, meta: 'رقعی · شومیز' },
    ] }),
  b({ id: '9', title: 'انسان در جستجوی معنا', author: 'ویکتور فرانکل', translator: 'نهضت صالحیان', narrator: 'حسین پاکدل', publisher: 'درسا', year: 1354, pages: 200, rating: 4.8, category: 'روانشناسی', tags: ['معنادرمانی', 'خاطرات', 'ترجمه'],
    description: 'روان‌پزشکی که از اردوگاه‌های کار اجباری جان به در برد، از تجربه‌اش می‌گوید و معنادرمانی را معرفی می‌کند: انسان می‌تواند هر رنجی را تاب بیاورد اگر برای آن معنایی بیابد.',
    audioMinutes: 315, formats: [
      { key: 'ebook', price: 45000, meta: 'EPUB – ۲۰۰ صفحه' },
      { key: 'audio', price: 69000, meta: '۵ ساعت ۱۵ دقیقه' },
      { key: 'print', price: 110000, meta: 'رقعی · شومیز' },
    ] }),
  b({ id: '10', title: 'قلعه حیوانات', author: 'جورج اورول', translator: 'امیر امیرشاهی', narrator: 'بهروز رضوی', publisher: 'جامی', year: 1324, pages: 144, rating: 4.6, category: 'رمان', tags: ['تمثیلی', 'سیاسی', 'ترجمه'], ageDays: 6,
    description: 'حیوانات مزرعه‌ای علیه صاحبشان شورش می‌کنند تا جامعه‌ای برابر بسازند؛ اما خیلی زود «همه برابرند، ولی بعضی برابرترند». تمثیلی کوتاه و تلخ درباره قدرت.',
    audioMinutes: 235, formats: [
      { key: 'ebook', price: 35000, meta: 'EPUB – ۱۴۴ صفحه' },
      { key: 'audio', price: 49000, meta: '۳ ساعت ۵۵ دقیقه' },
      { key: 'print', price: 70000, meta: 'رقعی · شومیز' },
    ] }),
  b({ id: '11', title: 'جای خالی سلوچ', author: 'محمود دولت‌آبادی', narrator: 'محمود دولت‌آبادی', publisher: 'چشمه', year: 1358, pages: 432, rating: 4.7, category: 'رمان', tags: ['رمان ایرانی', 'روستایی'], ageDays: 8,
    description: 'سلوچ یک روز بی‌خبر از روستا می‌رود و مرگان با سه فرزندش تنها می‌ماند. رمانی درباره ایستادگی زنی در برابر فقر و تحقیر، با روایتی که نفس خواننده را بند می‌آورد.',
    audioMinutes: 760, formats: [
      { key: 'audio', price: 85000, meta: '۱۲ ساعت ۴۰ دقیقه' },
      { key: 'print', price: 145000, meta: 'رقعی · شومیز' },
    ] }),
  b({ id: '12', title: 'هنر شفاف اندیشیدن', author: 'رولف دوبلی', translator: 'عادل فردوسی‌پور', narrator: 'نیما حسینی', publisher: 'چشمه', year: 1395, pages: 304, rating: 4.3, category: 'روانشناسی', tags: ['خطاهای شناختی', 'تفکر', 'ترجمه'], ageDays: 2,
    description: 'نود و نه خطای ذهنی که همه ما مرتکب می‌شویم، در فصل‌هایی کوتاه و خواندنی. کتابی برای تصمیم‌گیری بهتر در کار، پول و زندگی روزمره.',
    audioMinutes: 420, formats: [
      { key: 'ebook', price: 49000, oldPrice: 65000, meta: 'EPUB – ۳۰۴ صفحه' },
      { key: 'audio', price: 59000, meta: '۷ ساعت' },
      { key: 'print', price: 150000, meta: 'رقعی · شومیز' },
    ] }),
  b({ id: '13', title: 'دیوان حافظ', author: 'حافظ شیرازی', publisher: 'زوار', year: 1320, pages: 620, rating: 4.9, category: 'شعر', tags: ['شعر کلاسیک', 'غزل'], sales: 1200,
    description: 'غزلیات خواجه شمس‌الدین محمد حافظ شیرازی بر اساس نسخه علامه قزوینی و دکتر غنی؛ همراه با فهرست الفبایی و توضیح واژه‌های دشوار.',
    audioMinutes: 540, narrator: 'استاد خوش‌خوان', formats: [
      { key: 'ebook', price: 22000, meta: 'PDF – ۶۲۰ صفحه' },
      { key: 'audio', price: 55000, oldPrice: 70000, meta: '۹ ساعت' },
      { key: 'print', price: 240000, meta: 'وزیری · گالینگور' },
    ] }),
  b({ id: '14', title: 'انسان خردمند', author: 'یووال نوح هراری', translator: 'نیک گرگین', narrator: 'مهدی شفیعی', publisher: 'فرهنگ نشر نو', year: 1394, pages: 520, rating: 4.6, category: 'تاریخ', tags: ['تاریخ بشر', 'علمی‌عمومی', 'ترجمه'], ageDays: 4,
    description: 'از شکارچی‌ـ‌گردآورنده تا انقلاب علمی: هراری داستان گونه‌ای را روایت می‌کند که با قصه‌گویی، پول و امپراتوری بر زمین چیره شد.',
    audioMinutes: 930, formats: [
      { key: 'ebook', price: 69000, oldPrice: 86000, meta: 'EPUB – ۵۲۰ صفحه' },
      { key: 'audio', price: 99000, meta: '۱۵ ساعت ۳۰ دقیقه' },
      { key: 'print', price: 260000, meta: 'رقعی · شومیز' },
    ] }),
  b({ id: '15', title: 'دنیای سوفی', author: 'یوستین گردر', translator: 'حسن کامشاد', publisher: 'نیلوفر', year: 1374, pages: 580, rating: 4.5, category: 'فلسفه', tags: ['تاریخ فلسفه', 'رمان', 'ترجمه'],
    description: 'سوفی چهارده‌ساله نامه‌هایی مرموز دریافت می‌کند که او را به سفری در تاریخ فلسفه، از سقراط تا سارتر، می‌برند. فلسفه به زبانی که هر نوجوانی بفهمد.',
    formats: [
      { key: 'ebook', price: 59000, meta: 'EPUB – ۵۸۰ صفحه' },
      { key: 'print', price: 220000, meta: 'رقعی · شومیز' },
    ] }),
  b({ id: '16', title: 'تاریخچه زمان', author: 'استیون هاوکینگ', translator: 'محمدرضا محجوب', narrator: 'رضا عمرانی', publisher: 'شرکت سهامی انتشار', year: 1367, pages: 256, rating: 4.4, category: 'علمی', tags: ['کیهان‌شناسی', 'فیزیک', 'ترجمه'], ageDays: 1,
    description: 'از مهبانگ تا سیاه‌چاله‌ها؛ هاوکینگ بزرگ‌ترین پرسش‌های کیهان را بدون فرمول‌های پیچیده و با زبانی ساده پیش روی خواننده می‌گذارد.',
    audioMinutes: 370, formats: [
      { key: 'ebook', price: 39000, meta: 'PDF – ۲۵۶ صفحه' },
      { key: 'audio', price: 59000, meta: '۶ ساعت ۱۰ دقیقه' },
      { key: 'print', price: 130000, meta: 'رقعی · شومیز' },
    ] }),
];

/** Fills the derived fields of a book that came from the server. */
export const finishBook = (x: Omit<Book, 'audioDuration'> & { audioDuration?: string }): Book => ({
  ...x,
  audioDuration: x.audioDuration ?? (x.audioMinutes ? dur(x.audioMinutes) : undefined),
  chapters: x.chapters?.length ? x.chapters : x.audioMinutes ? makeChapters(x.audioMinutes) : undefined,
});

/**
 * Cafe Bazaar build (EXPO_PUBLIC_STORE=bazaar, `build-android-release.sh --bazaar`): Bazaar requires its own
 * in-app billing for digital goods, so e-book and audiobook editions are not sold there — they show as «به‌زودی»
 * like editions without a file. Printed books (physical goods) are paid as everywhere else; books bought on the
 * website still open from the library.
 */
export const PRINT_ONLY = process.env.EXPO_PUBLIC_STORE === 'bazaar';

/** In the Bazaar build: digital editions move from the editions on sale to «به‌زودی». */
function forSale(b: Book): Book {
  const digital = b.formats.filter((f) => f.key !== 'print');
  if (!PRINT_ONLY || !digital.length) return b;
  const soon = b.upcoming ?? [];
  const upcoming: Upcoming[] = [...soon, ...digital.filter((f) => !soon.some((u) => u.key === f.key)).map((f) => ({ key: f.key as UpcomingKey, price: f.price }))];
  return { ...b, formats: b.formats.filter((f) => f.key === 'print'), upcoming };
}

/**
 * Replaces the catalogue with the server's (live mode). The array is updated in place so every
 * `BOOKS` import sees the new list; the store bumps `catalogRev` so screens re-render.
 * In the Bazaar build only books with a printed edition are listed.
 */
export function setCatalog(list: Book[], cats?: { key: string; name: string }[]) {
  if (list.length) BOOKS.splice(0, BOOKS.length, ...(PRINT_ONLY ? list.map(forSale).filter((b) => b.formats.length) : list));
  if (cats?.length) CATEGORIES.splice(0, CATEGORIES.length, ...cats);
}

export const byId = (id: string) => BOOKS.find((x) => x.id === id) ?? BOOKS[0];
export const pick = (...ids: string[]) => ids.map(byId);
export const hasFormat = (book: Book, k: FormatKey) => book.formats.some((f) => f.key === k);
export const formatOf = (book: Book, k: FormatKey) => book.formats.find((f) => f.key === k);
/** Formats the catalogue actually sells (the live shop may have only print books for now). */
export const catalogFormats = (): FormatKey[] => (['ebook', 'audio', 'print'] as FormatKey[]).filter((k) => BOOKS.some((b) => hasFormat(b, k)));

export const FORMAT_LABEL: Record<FormatKey, string> = { ebook: 'الکترونیک', audio: 'صوتی', print: 'چاپی' };
export const UPCOMING_LABEL: Record<UpcomingKey, string> = { ebook: FORMAT_LABEL.ebook, audio: FORMAT_LABEL.audio, summary: 'خلاصه کتاب' };

export const CATEGORIES: { key: string; name: string }[] = [
  { key: 'novel', name: 'رمان' },
  { key: 'psy', name: 'روانشناسی' },
  { key: 'kids', name: 'کودک' },
  { key: 'history', name: 'تاریخ' },
  { key: 'poetry', name: 'شعر' },
  { key: 'business', name: 'کسب‌وکار' },
  { key: 'philo', name: 'فلسفه' },
  { key: 'science', name: 'علمی' },
];

export const lowestPrice = (book: Book) => book.formats.reduce((m, f) => (f.price < m.price ? f : m), book.formats[0]);

/* ---------- search & lists ---------- */
const norm = (s: string) => s.replace(/[يى]/g, 'ی').replace(/ك/g, 'ک').replace(/‌/g, ' ').replace(/\s+/g, ' ').trim().toLowerCase();
export function searchBooks(q: string) {
  const n = norm(q);
  if (!n) return [];
  return BOOKS.filter((bk) => [bk.title, bk.author, bk.translator, bk.narrator, bk.publisher, bk.category, ...bk.tags].some((f) => f && norm(f).includes(n)));
}
export const similarTo = (book: Book, n = 6) =>
  BOOKS.filter((x) => x.id !== book.id).sort((a, c) => Number(c.category === book.category) - Number(a.category === book.category) || c.sales - a.sales).slice(0, n);
export const bestsellers = (n = 5) => [...BOOKS].sort((a, c) => c.sales - a.sales).slice(0, n);
export const newest = (n = 6) => [...BOOKS].sort((a, c) => c.addedAt - a.addedAt).slice(0, n);
export const discounted = () => BOOKS.filter((x) => x.formats.some((f) => f.oldPrice));

export type SortKey = 'popular' | 'newest' | 'cheap' | 'expensive' | 'rating';
export const SORTS: { k: SortKey; label: string }[] = [
  { k: 'popular', label: 'پرفروش‌ترین' },
  { k: 'newest', label: 'جدیدترین' },
  { k: 'rating', label: 'محبوب‌ترین' },
  { k: 'cheap', label: 'ارزان‌ترین' },
  { k: 'expensive', label: 'گران‌ترین' },
];
export function sortBooks(list: Book[], k: SortKey) {
  const a = [...list];
  switch (k) {
    case 'newest': return a.sort((x, y) => y.addedAt - x.addedAt);
    case 'rating': return a.sort((x, y) => y.rating - x.rating);
    case 'cheap': return a.sort((x, y) => lowestPrice(x).price - lowestPrice(y).price);
    case 'expensive': return a.sort((x, y) => lowestPrice(y).price - lowestPrice(x).price);
    default: return a.sort((x, y) => y.sales - x.sales);
  }
}

/* ---------- reviews ---------- */
export type Review = { id: string; bookId: string; name: string; stars: number; text: string; at: number; mine?: boolean };
const REVIEW_POOL: [string, number, string][] = [
  ['سارا م.', 5, 'نسخه صوتی را در مسیر کار گوش دادم؛ کیفیت صدا عالی بود و راوی لحن کتاب را خیلی خوب درآورده بود.'],
  ['امیر ر.', 5, 'نسخه الکترونیک تمیز و بدون غلط است. حالت متنی و تنظیم فونت اپ، خواندن طولانی را راحت کرده.'],
  ['نگار ک.', 4, 'ترجمه روان است و صفحه‌آرایی چشم را خسته نمی‌کند. فقط ای کاش فهرست مطالب کامل‌تر بود.'],
  ['حمید س.', 4, 'نسخه چاپی سالم و سریع رسید. بسته‌بندی هم خوب بود.'],
  ['مریم ج.', 5, 'یکی از بهترین کتاب‌هایی که امسال خواندم. به همه پیشنهادش می‌کنم.'],
];
export const reviewsFor = (bookId: string): Review[] => {
  const n = Number(bookId) || 1;
  return [0, 1, 2].map((i) => {
    const [name, stars, text] = REVIEW_POOL[(n + i) % REVIEW_POOL.length];
    return { id: `${bookId}-${i}`, bookId, name, stars, text, at: NOW - (i + 1) * 5 * DAY };
  });
};

/* ---------- coupons (mock; real: WooCommerce coupons via /cart/coupon) ---------- */
export type Coupon = {
  code: string; title: string; percent?: number; amount?: number; max?: number; min?: number; format?: FormatKey; expires: number;
  /** WooCommerce maximum_amount: not valid on carts above this */
  maxSpend?: number;
  /** WooCommerce exclude_sale_items: discounted (struck-through) lines don't count */
  excludeSale?: boolean;
};
export const COUPONS: Coupon[] = [
  { code: 'HYPER10', title: '۱۰٪ تخفیف همه کتاب‌ها', percent: 10, max: 50000, expires: NOW + 30 * DAY },
  { code: 'AUDIO20', title: '۲۰٪ تخفیف کتاب‌های صوتی', percent: 20, format: 'audio', expires: NOW + 14 * DAY },
  { code: 'WELCOME', title: '۲۵ هزار تومان هدیه خرید اول', amount: 25000, min: 100000, expires: NOW + 60 * DAY },
];

/* ---------- support FAQ ---------- */
export const FAQ: [string, string][] = [
  ['کتاب الکترونیک را کجا بخوانم؟', 'بعد از خرید، کتاب در «کتابخانه من» است. فقط داخل اپ یا وب‌اپ هایپر کتاب باز می‌شود و فایل آن رمزنگاری‌شده است.'],
  ['روی چند دستگاه می‌توانم کتاب بخوانم؟', 'هر حساب حداکثر روی ۳ دستگاه فعال است. از «دانلودهای آفلاین › دستگاه‌های فعال» می‌توانید دستگاه قدیمی را حذف کنید.'],
  ['کتاب چاپی چند روزه می‌رسد؟', 'با پست پیشتاز ۲ تا ۴ روز کاری و با پیک فوری در تهران همان روز. کد رهگیری در «سفارش‌های من» است.'],
  ['چطور کتاب را آفلاین بخوانم؟', 'یک بار کتاب را آنلاین باز کنید؛ نسخه رمزشده برای ۳۰ روز روی دستگاه می‌ماند و هر بار آنلاین شوید تمدید می‌شود.'],
  ['امکان مرجوع کردن خرید هست؟', 'کتاب چاپی آسیب‌دیده را تا ۷ روز پس از تحویل مرجوع کنید. کتاب دیجیتال پس از باز شدن قابل مرجوع نیست.'],
];

export const SUPPORT = { phone: '021-91000000', email: 'support@hyperketab.com', hours: 'شنبه تا پنجشنبه، ۹ تا ۲۱' };
