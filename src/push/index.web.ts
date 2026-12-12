// Push notifications in the web app (PWA): the Push API with the server's VAPID key (GET /app/config → push.webKey).
// public/sw.js shows each push and tells open windows about it; a tap focuses the app (or opens it with ?push=…).
// iPhone/iPad: iOS 16.4+, only once the app is on the home screen, and the permission request must come straight from
// a tap: call enablePush() first thing in a press handler, with no await before it.
import { api } from '../api';
import { desktopApp } from '../web/install';
import { parsePushData, PushHandlers, PushMessage, PushPermission } from './shared';

export * from './shared';

const has = () => typeof window !== 'undefined' && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
// The desktop app (Electron) has the Push API but no push service behind it, so subscribing would only fail.
export const pushSupported = has() && !desktopApp();

let webKey: string | null = null;
/** The server's VAPID public key; without it the web app can't subscribe (push not set up on the server). */
export function configurePush(cfg: { webKey?: string | null }) { webKey = cfg.webKey || null; }

export async function pushPermission(): Promise<PushPermission> {
  if (!pushSupported || !webKey) return 'unsupported';
  return Notification.permission as PushPermission;
}

export async function enablePush(): Promise<PushPermission> {
  if (!pushSupported || !webKey) return 'unsupported';
  let p: NotificationPermission;
  try { p = await Notification.requestPermission(); } catch { return 'unsupported'; }
  if (p !== 'granted') return p as PushPermission;
  await registerPush();
  return 'granted';
}

function keyBytes(b64url: string): Uint8Array<ArrayBuffer> {
  const b64 = (b64url + '==='.slice((b64url.length + 3) % 4)).replace(/-/g, '+').replace(/_/g, '/');
  const raw = atob(b64);
  const out = new Uint8Array(new ArrayBuffer(raw.length));
  for (let i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
  return out;
}
const sameKey = (a: ArrayBuffer | null, b: Uint8Array) => !!a && a.byteLength === b.length && new Uint8Array(a).every((x, i) => x === b[i]);

/** the service worker, or null when it isn't running (e.g. a dev server without it) */
async function worker(): Promise<ServiceWorkerRegistration | null> {
  const t = new Promise<null>((r) => setTimeout(() => r(null), 8000));
  return Promise.race([navigator.serviceWorker.ready, t]);
}

/** Permission already given: (re)subscribe and send the subscription (every start). Never asks. */
export async function registerPush(): Promise<boolean> {
  if (!pushSupported || !webKey || Notification.permission !== 'granted') return false;
  try {
    const reg = await worker();
    if (!reg) return false;
    const key = keyBytes(webKey);
    let sub = await reg.pushManager.getSubscription();
    // the server's key changed: the old subscription can't be used any more
    if (sub && !sameKey(sub.options.applicationServerKey, key)) { await sub.unsubscribe().catch(() => false); sub = null; }
    sub ??= await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key });
    const j = sub.toJSON();
    if (!j.endpoint || !j.keys?.p256dh || !j.keys?.auth) return false;
    await api.pushRegister('webpush', { endpoint: j.endpoint, keys: { p256dh: j.keys.p256dh, auth: j.keys.auth } });
    return true;
  } catch {
    return false;
  }
}

/** Turned off in the app: the server forgets this browser, and the browser drops the subscription. */
export async function disablePush(): Promise<void> {
  await api.pushUnregister().catch(() => {});
  if (!pushSupported) return;
  try { await (await worker())?.pushManager.getSubscription().then((s) => s?.unsubscribe()); } catch {}
}

// Opened from a notification while the app was closed: sw.js opens …/?push=<campaign>&link=book&id=12 (or &cat=…).
function launchMessage(): PushMessage | null {
  if (typeof window === 'undefined') return null;
  try {
    const q = new URLSearchParams(window.location.search);
    if (!q.has('push')) return null;
    const data = parsePushData({ cid: q.get('push') || undefined, link: q.get('link') ?? undefined, id: q.get('id') ?? undefined, cat: q.get('cat') ?? undefined });
    for (const k of ['push', 'link', 'id', 'cat']) q.delete(k);
    const rest = q.toString();
    window.history.replaceState(null, '', window.location.pathname + (rest ? `?${rest}` : ''));
    return { title: '', body: '', data };
  } catch {
    return null;
  }
}
let launch = launchMessage();

export function listenPush(on: PushHandlers): () => void {
  if (launch) { const m = launch; launch = null; setTimeout(() => on.opened(m), 0); }
  if (!pushSupported) return () => {};
  const onMessage = (e: MessageEvent) => {
    const m = e.data;
    if (!m || m.type !== 'hk-push') return;
    const msg: PushMessage = { title: String(m.title ?? ''), body: String(m.body ?? ''), data: parsePushData(m.data) };
    if (m.kind === 'received') on.received(msg);
    else if (m.kind === 'opened') on.opened(msg);
  };
  navigator.serviceWorker.addEventListener('message', onMessage);
  return () => navigator.serviceWorker.removeEventListener('message', onMessage);
}
