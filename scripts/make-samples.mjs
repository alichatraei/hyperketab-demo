#!/usr/bin/env node
// Builds a small sample PDF for every book that has an 'ebook' format in src/data/books.ts,
// encrypts each one with its own random key (AAD = book id) and writes
//   public/books/<id>.enc.json + public/license/<id>.json
//
//   npm run make-samples                 # all ebook books
//   npm run make-samples -- 2 5 13       # only these ids
//   npm run make-samples -- --keep-pdf   # also keep the plain PDFs (path is printed)
//
// Template: scripts/sample-book.html (A5, Vazirmatn from node_modules). Book 1 keeps the chapters written
// in the template; the other books get short ORIGINAL placeholder chapters chosen by category below.
// Needs Google Chrome / Chromium for headless printing (override with CHROME_PATH=/path/to/chrome).
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { encryptBook } from './encrypt-book.mjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const EXPIRES = process.env.HK_LICENSE_EXPIRES || '2027-12-31T23:59:59Z';

/* ---------------- catalogue (parsed from the TS source, no build step needed) ---------------- */
function readBooks() {
  const src = fs.readFileSync(path.join(ROOT, 'src/data/books.ts'), 'utf8');
  const chunks = src.split(/\bb\(\{\s*id:\s*'/).slice(1);
  return chunks.map((c) => {
    const field = (k) => (c.match(new RegExp(`\\b${k}:\\s*'([^']*)'`)) || [])[1];
    return {
      id: c.slice(0, c.indexOf("'")),
      title: field('title'),
      author: field('author'),
      translator: field('translator'),
      category: field('category'),
      ebook: /key:\s*'ebook'/.test(c),
    };
  });
}

/* ---------------- placeholder chapters (original text, not taken from any real book) ---------------- */
const END = (t) => `این نسخه نمونه همین‌جا تمام می‌شود. نسخه کامل «${t}» را می‌توانید به‌صورت الکترونیک از هایپر کتاب تهیه کنید.`;

const SETS = {
  fiction: (t) => [
    ['فصل یکم: صبحی معمولی', [
      'آن روز هم مثل روزهای دیگر با صدای گاری نان‌فروش شروع شد. کوچه هنوز خواب‌آلود بود و نور کم‌رنگ آفتاب از لای شاخه‌های چنار روی دیوارهای کاهگلی می‌لغزید. هیچ‌کس گمان نمی‌کرد این صبح با صبح‌های دیگر فرقی داشته باشد.',
      'پیرمرد سر کوچه مثل همیشه چایش را در استکان کمرباریک می‌ریخت و به رهگذرها سلام می‌کرد. بچه‌ها با کیف‌های سنگین از کنارش می‌دویدند و او هر بار، بی‌آنکه چیزی بگوید، لبخند می‌زد؛ انگار رازی می‌دانست که هنوز وقت گفتنش نرسیده بود.',
      'در خانه آخر کوچه، کسی پشت پنجره ایستاده بود و نامه‌ای را برای بار چندم می‌خواند. نامه کوتاه بود، اما همان چند خط کافی بود تا همه‌چیز را عوض کند.',
    ]],
    ['فصل دوم: نامه', [
      'نامه از شهری دوردست آمده بود؛ از کسی که سال‌ها خبری از او نبود. خط‌ها کج و شتاب‌زده نوشته شده بودند و جوهر در چند جا پخش شده بود، گویی نویسنده‌اش میان نوشتن بارها مکث کرده و دوباره قلم را برداشته بود.',
      'خواندن نامه آسان بود، تصمیم گرفتن درباره‌اش نه. رفتن یعنی پشت سر گذاشتن هر آنچه آشنا بود؛ ماندن یعنی تا همیشه از خود پرسیدن که اگر رفته بودم چه می‌شد.',
      'شب که شد، چراغ‌های کوچه یکی‌یکی روشن شدند. باد در کوچه می‌پیچید و پنجره‌ها را آرام تکان می‌داد. تصمیم گرفته شده بود، حتی اگر هنوز کسی از آن خبر نداشت.',
    ]],
    ['فصل سوم: راه', [
      'جاده از میان دشت‌های زرد می‌گذشت و هر چند فرسنگ، قهوه‌خانه‌ای کوچک کنارش نشسته بود. مسافران در این قهوه‌خانه‌ها از هر دری سخن می‌گفتند: از باران دیررس، از قیمت گندم و از شهرهایی که هیچ‌کدامشان ندیده بودند.',
      'در یکی از همین توقف‌ها، زنی میانسال کنار پنجره نشسته بود و نقشه‌ای کهنه را روی میز صاف می‌کرد. وقتی فهمید مقصدشان یکی است، با انگشت مسیر را نشان داد و گفت راه همیشه کوتاه‌تر از آن است که از پشت پنجره به نظر می‌رسد.',
      END(t),
    ]],
  ],
  self: (t) => [
    ['فصل یکم: از کجا شروع کنیم؟', [
      'بیشتر ما تغییر را با تصمیم‌های بزرگ اشتباه می‌گیریم. فکر می‌کنیم باید یک روز صبح از خواب بیدار شویم و آدم دیگری باشیم. اما تجربه نشان می‌دهد تغییرهای ماندگار معمولاً بی‌سروصدا و در قدم‌های کوچک اتفاق می‌افتند.',
      'در این فصل به این پرسش می‌پردازیم که چرا شروع کردن این‌قدر سخت است و چطور می‌توان آن را آسان‌تر کرد. پاسخ، برخلاف انتظار، در اراده قوی‌تر نیست؛ در طراحی بهتر محیط و انتظارهای واقع‌بینانه‌تر است.',
      'پیشنهاد ما این است که هنگام خواندن، جمله‌هایی را که با تجربه خودتان جور درمی‌آیند هایلایت کنید و کنارشان یادداشت بگذارید. بعدها که به آن‌ها برگردید، می‌بینید چه مسیری را طی کرده‌اید.',
    ]],
    ['فصل دوم: ذهنی که میان‌بر می‌زند', [
      'ذهن ما برای صرفه‌جویی در انرژی ساخته شده است. هر جا بتواند، به‌جای فکر کردن از عادت استفاده می‌کند و به‌جای بررسی همه شواهد، به نخستین توضیحی که معقول به نظر می‌رسد بسنده می‌کند.',
      'این میان‌برها بیشتر وقت‌ها به کارمان می‌آیند؛ بدون آن‌ها حتی انتخاب صبحانه هم ساعت‌ها طول می‌کشید. اما گاهی همین میان‌برها ما را به نتیجه‌هایی می‌رسانند که اگر کمی آهسته‌تر فکر می‌کردیم، هرگز به آن‌ها نمی‌رسیدیم.',
      'شناختن این الگوها به معنای کنار گذاشتنشان نیست. هدف این است که بدانیم چه وقت می‌توان به آن‌ها اعتماد کرد و چه وقت بهتر است لحظه‌ای مکث کنیم و دوباره بپرسیم.',
    ]],
    ['فصل سوم: قدم‌های کوچک', [
      'قدمی کوچک که هر روز برداشته شود، در پایان سال به مسافتی تبدیل می‌شود که شاید در ابتدا باورکردنی نبود. راز کار در تکرار است، نه در شدت.',
      'برای شروع، کاری ساده انتخاب کنید که کمتر از دو دقیقه وقت بگیرد و آن را به کاری گره بزنید که همین حالا هر روز انجام می‌دهید. وقتی این زنجیره شکل گرفت، می‌توانید آرام‌آرام بر آن بیفزایید.',
      END(t),
    ]],
  ],
  knowledge: (t) => [
    ['فصل یکم: پرسیدن', [
      'هر دانشی با یک پرسش آغاز می‌شود. کودکی که برای نخستین بار می‌پرسد چرا آسمان آبی است، همان راهی را می‌رود که پژوهشگران قرن‌ها پیموده‌اند: راهی که از شگفتی شروع می‌شود و به جستجو می‌رسد.',
      'در این صفحه‌ها می‌کوشیم به چند پرسش قدیمی از زاویه‌ای تازه نگاه کنیم. لازم نیست پیش‌زمینه تخصصی داشته باشید؛ کنجکاوی و کمی حوصله کافی است.',
      'هر فصل با پرسشی ساده آغاز می‌شود و گام‌به‌گام به سوی پاسخ‌های پیچیده‌تر می‌رود. اگر جایی دشوار به نظر رسید، نگران نباشید؛ گاهی فهمیدن به زمان نیاز دارد، نه به تلاش بیشتر.',
    ]],
    ['فصل دوم: نگاه از دور', [
      'وقتی از نزدیک به چیزی نگاه می‌کنیم، جزئیات را می‌بینیم و تصویر کلی را از دست می‌دهیم. فاصله گرفتن، چه در زمان و چه در مکان، کمک می‌کند الگوهایی را ببینیم که از نزدیک پنهان‌اند.',
      'تاریخ‌نگار به گذشته‌ای دور نگاه می‌کند تا امروز را بهتر بفهمد؛ اخترشناس به آسمانی دوردست چشم می‌دوزد تا بداند زمین از کجا آمده است؛ و فیلسوف از خودش فاصله می‌گیرد تا بپرسد اصلاً دانستن یعنی چه.',
      'هر سه، به شیوه خود، یک کار می‌کنند: تصویر کوچک را در قابی بزرگ‌تر می‌گذارند و می‌پرسند این قاب را چه کسی و چرا ساخته است.',
    ]],
    ['فصل سوم: دانستن و ندانستن', [
      'یکی از مهم‌ترین گام‌های هر جستجو، پذیرفتن ندانستن است. تا وقتی گمان کنیم همه‌چیز را می‌دانیم، دلیلی برای پرسیدن نداریم؛ اما همین که مرز دانسته‌هایمان را ببینیم، راه تازه‌ای پیش رویمان باز می‌شود.',
      'هر پاسخ خوب، چند پرسش تازه با خود می‌آورد. این نه نشانه شکست، که نشانه پیشرفت است؛ نقشه‌ای که هر روز کامل‌تر می‌شود و هر بار مرزهای تازه‌ای را نشان می‌دهد.',
      END(t),
    ]],
  ],
  poetry: (t) => [
    ['فصل یکم: درباره این نسخه', [
      'این نسخه نمونه فقط برای نمایش کتاب‌خوان امن هایپر کتاب آماده شده و هیچ بیتی از متن اصلی در آن نیامده است. در نسخه کامل، متن با حروف‌چینی دقیق، اعراب‌گذاری و توضیح واژه‌های دشوار در اختیار شما قرار می‌گیرد.',
      'شعر کلاسیک فارسی را می‌توان بارها خواند و هر بار چیز تازه‌ای در آن یافت. پیشنهاد ما این است که آهسته بخوانید، گاهی بلند بخوانید و بیت‌هایی را که با شما سخن می‌گویند هایلایت کنید.',
    ]],
    ['فصل دوم: چگونه بخوانیم', [
      'پیش از هر چیز به آهنگ کلام گوش بسپارید. شعر کلاسیک برای شنیده شدن سروده شده و وزن، بخشی از معنای آن را با خود دارد. اگر در خواندن یک بیت مکث کردید، یک بار دیگر آن را با صدای بلند بخوانید.',
      'واژه‌هایی که امروز کمتر به کار می‌روند را با یادداشت مشخص کنید. کتاب‌خوان هایپر کتاب یادداشت‌ها را کنار همان سطر نگه می‌دارد تا هر وقت برگشتید، توضیح را همان‌جا ببینید.',
      'لازم نیست همه‌چیز را در نخستین خواندن بفهمید. بسیاری از خوانندگان، سال‌ها با یک بیت زندگی می‌کنند و هر بار معنای تازه‌ای در آن می‌یابند.',
    ]],
    ['فصل سوم: یادداشت‌های خواننده', [
      'برای هر غزلی که می‌خوانید، یکی دو جمله درباره حس‌وحال خودتان بنویسید. این یادداشت‌ها به‌مرور به دفتری شخصی تبدیل می‌شوند که نشان می‌دهد شعر چطور در زندگی‌تان جا باز کرده است.',
      'رنگ‌های هایلایت را هم می‌توانید معنادار کنید: یکی برای بیت‌های محبوب، یکی برای واژه‌های ناآشنا و یکی برای جاهایی که می‌خواهید دوباره به آن‌ها برگردید.',
      END(t),
    ]],
  ],
};
const SET_FOR = { 'رمان': 'fiction', 'کودک': 'fiction', 'روانشناسی': 'self', 'کسب‌وکار': 'self', 'شعر': 'poetry' };

/* ---------------- HTML from scripts/sample-book.html ---------------- */
const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));

function buildHtml(tpl, book) {
  const nmUrl = pathToFileURL(path.join(ROOT, 'node_modules')).href + '/';
  const head = tpl.slice(0, tpl.indexOf('<body>'))
    .split('../node_modules/').join(nmUrl)
    .replace(/<title>[\s\S]*?<\/title>/, `<title>${esc(book.title)} — نسخه نمونه</title>`);
  const note = (tpl.match(/<div class="note">([\s\S]*?)<\/div>/) || [])[1]
    || 'این فایل یک PDF نمونه برای نمایش کتاب‌خوان امن هایپر کتاب است. متن فصل‌ها نوشته تیم محصول است و از کتاب اصلی نقل نشده است.';
  let chapters;
  if (book.id === '1') {
    chapters = (tpl.match(/<section class="chapter">[\s\S]*?<\/section>/g) || []).join('\n\n');
  } else {
    const set = SETS[SET_FOR[book.category] || 'knowledge'](book.title);
    chapters = set.map(([h, ps]) => `<section class="chapter">\n<h2>${esc(h)}</h2>\n${ps.map((p) => `<p>${esc(p)}</p>`).join('\n')}\n</section>`).join('\n\n');
  }
  return `${head}<body>
<section class="title">
  <h1>${esc(book.title)}</h1>
  <div style="font-size:13pt">${esc(book.author)}</div>
${book.translator ? `  <div style="font-size:10.5pt;color:#555">ترجمه ${esc(book.translator)}</div>\n` : ''}  <div style="height:16pt"></div>
  <div class="note">${note}</div>
</section>

${chapters}
</body>
</html>
`;
}

/* ---------------- headless Chrome ---------------- */
function chromePath() {
  const cands = [
    process.env.CHROME_PATH,
    '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    '/Applications/Chromium.app/Contents/MacOS/Chromium',
    '/usr/bin/google-chrome', '/usr/bin/google-chrome-stable', '/usr/bin/chromium', '/usr/bin/chromium-browser',
  ].filter(Boolean);
  const hit = cands.find((p) => fs.existsSync(p));
  if (!hit) throw new Error('Chrome/Chromium not found; set CHROME_PATH');
  return hit;
}

function printPdf(chrome, htmlFile, pdfFile, profile) {
  const r = spawnSync(chrome, [
    '--headless', '--disable-gpu', '--no-first-run', '--no-default-browser-check', '--disable-extensions',
    `--user-data-dir=${profile}`, '--no-pdf-header-footer', '--print-to-pdf-no-header',
    '--run-all-compositor-stages-before-draw', '--virtual-time-budget=10000',
    `--print-to-pdf=${pdfFile}`, pathToFileURL(htmlFile).href,
  ], { encoding: 'utf8', timeout: 120000 });
  if (!fs.existsSync(pdfFile) || fs.statSync(pdfFile).size < 1000) {
    throw new Error(`Chrome did not produce ${pdfFile}\n${r.stderr || r.error || ''}`);
  }
  return fs.readFileSync(pdfFile);
}

/* ---------------- main ---------------- */
const argv = process.argv.slice(2);
const keepPdf = argv.includes('--keep-pdf');
const only = argv.filter((a) => /^\d+$/.test(a));
const books = readBooks().filter((b) => b.ebook && (!only.length || only.includes(b.id)));
if (!books.length) { console.error('no matching ebook books'); process.exit(1); }

const tpl = fs.readFileSync(path.join(ROOT, 'scripts/sample-book.html'), 'utf8');
const chrome = chromePath();
const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'hk-samples-'));
try {
  for (const book of books) {
    const html = path.join(tmp, `${book.id}.html`);
    const pdfFile = path.join(tmp, `${book.id}.pdf`);
    fs.writeFileSync(html, buildHtml(tpl, book));
    const pdf = printPdf(chrome, html, pdfFile, path.join(tmp, 'chrome-profile'));
    const r = encryptBook({ pdf, bookId: book.id, title: book.title, expiresAt: EXPIRES });
    console.log(`book ${book.id.padStart(2)}  ${book.title}  pdf ${(r.plainBytes / 1024).toFixed(1)} KB -> public/books/${book.id}.enc.json`);
  }
} finally {
  if (keepPdf) console.log('plain PDFs kept in', tmp);
  else fs.rmSync(tmp, { recursive: true, force: true });
}
console.log(`done: ${books.length} book(s), licences valid until ${EXPIRES}`);
