// «تیکت‌های پشتیبانی»: how the app names the server's categories and statuses (backend/app/Models/Ticket.php).
import type { TicketCategory, TicketStatus } from '../api';

export const TICKET_CATEGORIES: { key: TicketCategory; label: string; icon: string; hint: string }[] = [
  { key: 'order', label: 'سفارش و ارسال', icon: 'truck', hint: 'سفارش چاپی، ارسال، مرجوعی' },
  { key: 'payment', label: 'پرداخت و کیف پول', icon: 'wallet', hint: 'پرداخت ناموفق، شارژ کیف پول' },
  { key: 'reading', label: 'مطالعه و مشکل فنی', icon: 'ebook', hint: 'باز نشدن کتاب، پخش صوتی، اپ' },
  { key: 'account', label: 'حساب کاربری', icon: 'user', hint: 'ورود، شماره موبایل، دستگاه‌ها' },
  { key: 'other', label: 'سایر', icon: 'chat', hint: 'پیشنهاد، همکاری و موارد دیگر' },
];

export const categoryLabel = (k: TicketCategory) => TICKET_CATEGORIES.find((c) => c.key === k)?.label ?? 'سایر';
export const categoryIcon = (k: TicketCategory) => TICKET_CATEGORIES.find((c) => c.key === k)?.icon ?? 'chat';

/** as the customer sees them */
export const TICKET_STATUS: Record<TicketStatus, { label: string; tone: 'ok' | 'print' | 'red' | 'muted' | 'ebook' }> = {
  open: { label: 'در حال بررسی', tone: 'print' },
  answered: { label: 'پاسخ داده شد', tone: 'ok' },
  waiting: { label: 'منتظر پاسخ شما', tone: 'red' },
  closed: { label: 'بسته شده', tone: 'muted' },
};
