// Demo mode (API.mock): support tickets kept in memory, with two sample conversations. A new ticket gets an
// automatic «support» reply a few seconds later so the whole flow (badge, bell, thread) can be tried without a server.
import type { NewTicket, PickedFile, Ticket, TicketAttachment, TicketMessage, TicketSummary } from './index';

const HOUR = 3600000, DAY = 86400000;
let seq = 1043;
let mseq = 9000;
const t0 = Date.now();

type Row = Omit<Ticket, 'messages' | 'unread' | 'last'> & { messages: TicketMessage[] };

const rows: Row[] = [
  {
    id: '1042', subject: 'کتاب صوتی بعد از دانلود پخش نمی‌شود', category: 'reading', status: 'answered', priority: 'normal',
    at: t0 - 2 * DAY, lastAt: t0 - 3 * HOUR, order: null, book: { id: '9', title: 'ملت عشق' },
    messages: [
      { id: '8990', from: 'customer', at: t0 - 2 * DAY, seen: true, attachment: null,
        body: 'سلام، کتاب صوتی را برای گوش دادن آفلاین دانلود کردم ولی وقتی اینترنت را خاموش می‌کنم پخش نمی‌شود.' },
      { id: '8991', from: 'staff', at: t0 - 3 * HOUR, seen: false, attachment: null,
        body: 'سلام، وقت بخیر. لطفاً یک بار از «دانلودهای آفلاین» کتاب را حذف و دوباره دانلود کنید. اگر باز هم پخش نشد، از صفحه پخش یک تصویر بفرستید تا بررسی کنیم.' },
    ],
  },
  {
    id: '1031', subject: 'سفارش HK-248193 کی می‌رسد؟', category: 'order', status: 'closed', priority: 'normal',
    at: t0 - 6 * DAY, lastAt: t0 - 5 * DAY, order: 'HK-248193', book: null,
    messages: [
      { id: '8950', from: 'customer', at: t0 - 6 * DAY, seen: true, attachment: null, body: 'سلام، سفارش چاپی من هنوز ارسال نشده. کی به دستم می‌رسد؟' },
      { id: '8951', from: 'staff', at: t0 - 5 * DAY - 2 * HOUR, seen: true, attachment: null,
        body: 'سلام، سفارش شما امروز تحویل پست شد. کد رهگیری: ۲۴۵۸۷۷۰۱۹۸۳۲. معمولاً ۲ تا ۴ روز کاری می‌رسد.' },
      { id: '8952', from: 'customer', at: t0 - 5 * DAY, seen: true, attachment: null, body: 'ممنون از پیگیری‌تان 🌷' },
    ],
  },
];

const listeners = new Set<() => void>();
/** the thread screen listens, so the demo reply shows up while it is open */
export function onMockTicketsChange(fn: () => void) { listeners.add(fn); return () => { listeners.delete(fn); }; }
const changed = () => listeners.forEach((fn) => fn());

function view(r: Row, withMessages: boolean): Ticket {
  const last = r.messages[r.messages.length - 1];
  const text = last ? (last.body || (last.attachment ? (last.attachment.image ? 'تصویر پیوست' : 'فایل پیوست') : '')) : '';
  return {
    id: r.id, subject: r.subject, category: r.category, status: r.status, priority: r.priority, at: r.at, lastAt: r.lastAt, order: r.order, book: r.book,
    unread: r.messages.filter((m) => m.from === 'staff' && !m.seen).length,
    last: last ? { from: last.from, text, at: last.at } : null,
    ...(withMessages ? { messages: r.messages.map((m) => ({ ...m })) } : {}),
  };
}
function find(id: string): Row {
  const r = rows.find((x) => x.id === id);
  if (!r) throw new Error('موردی پیدا نشد.');
  return r;
}
const attachment = (f?: PickedFile | null): TicketAttachment | null =>
  f ? { name: f.name, mime: f.mime, size: f.size ?? null, image: f.mime.startsWith('image/'), url: f.uri } : null;

function message(r: Row, from: 'customer' | 'staff', body: string, file?: PickedFile | null): TicketMessage {
  const m: TicketMessage = { id: String(++mseq), from, body: body.trim(), at: Date.now(), seen: false, attachment: attachment(file) };
  r.messages.push(m);
  r.lastAt = m.at;
  return m;
}

function autoReply(r: Row) {
  setTimeout(() => {
    if (r.status === 'closed') return;
    r.messages.forEach((m) => { if (m.from === 'customer') m.seen = true; });
    message(r, 'staff', 'سلام، پیامتان رسید و همکاران ما در حال بررسی‌اند. (این پاسخ نمایشی است؛ در نسخه واقعی، پشتیبانی از پنل مدیریت پاسخ می‌دهد.)');
    r.status = 'answered';
    changed();
  }, 6000);
}

export const mockTickets = {
  list(): Ticket[] {
    return [...rows].sort((a, b) => b.lastAt - a.lastAt).map((r) => view(r, false));
  },
  get(id: string): Ticket {
    const r = find(id);
    r.messages.forEach((m) => { if (m.from === 'staff') m.seen = true; });
    return view(r, true);
  },
  open(t: NewTicket): Ticket {
    const now = Date.now();
    const r: Row = { id: String(++seq), subject: t.subject.trim(), category: t.category, status: 'open', priority: 'normal', at: now, lastAt: now, order: t.order ?? null, book: null, messages: [] };
    message(r, 'customer', t.body, t.file);
    rows.unshift(r);
    autoReply(r);
    return view(r, true);
  },
  reply(id: string, body: string, file?: PickedFile | null): Ticket {
    const r = find(id);
    message(r, 'customer', body, file);
    r.status = 'open';
    return view(r, true);
  },
  close(id: string): Ticket {
    const r = find(id);
    r.status = 'closed';
    return view(r, true);
  },
  summary(): TicketSummary {
    return {
      unread: rows.reduce((n, r) => n + r.messages.filter((m) => m.from === 'staff' && !m.seen).length, 0),
      answered: rows.filter((r) => r.status === 'answered' || r.status === 'waiting').length,
      open: rows.filter((r) => r.status === 'open').length,
    };
  },
};
