// What the Android and web push modules share: the message shape and where tapping one goes.
import type { PushData } from '../api';

export type PushPermission = 'granted' | 'denied' | 'default' | 'unsupported';
/** A «پیام گروهی» from the admin panel, as a push brings it (title/body may be empty when only a link is known). */
export type PushMessage = { title: string; body: string; data: PushData };
export type PushHandlers = {
  /** arrived while the app was open */
  received: (m: PushMessage) => void;
  /** the user tapped it (also on a cold start from the notification) */
  opened: (m: PushMessage) => void;
  /** the device got a new push address: register again */
  token: () => void;
};

/** The push's `data` (or a bell row's): {cid, link, id, cat, mid}; Android may hand it over still as a JSON string. */
export function parsePushData(raw: unknown): PushData {
  let d = raw as Record<string, unknown> | null | undefined;
  if (d && typeof d.body === 'string' && d.cid === undefined) {
    try { d = JSON.parse(d.body); } catch {}
  }
  if (!d || typeof d !== 'object') return {};
  const str = (v: unknown) => (typeof v === 'string' || typeof v === 'number' ? String(v) : undefined);
  return {
    cid: str(d.cid),
    link: d.link === 'book' || d.link === 'category' || d.link === 'ticket' ? d.link : undefined,
    id: str(d.id),
    cat: typeof d.cat === 'string' ? d.cat : undefined,
    mid: str(d.mid),
  };
}

/** Where a message opens: the book, the category's list, a support ticket, or nothing (it stays in the bell). */
export function pushRoute(d: PushData): { screen: string; params?: any } | undefined {
  if (d.link === 'book' && d.id) return { screen: 'Book', params: { id: d.id } };
  if (d.link === 'category' && d.cat) return { screen: 'Tabs', params: { screen: 'Categories', params: { cat: d.cat } } };
  if (d.link === 'ticket' && d.id) return { screen: 'Ticket', params: { id: d.id } };
  return undefined;
}

/** The bell row of a support reply: one per reply ("tm33"), the same id GET /me/notifications uses. */
export const ticketNotifId = (mid: string) => `tm${mid}`;

/** The bell row of a campaign: one per campaign ("c12"), so the push and the server's list never double up. */
export const campaignNotifId = (cid: string) => `c${cid}`;
