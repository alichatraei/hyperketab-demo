// Push notifications on Android: the admin's «پیام‌های گروهی» through Firebase Cloud Messaging (expo-notifications).
// The device's FCM token goes to PUT /push/token; the backend (Services/Push/Fcm.php) sends data messages that
// expo-notifications shows on the «default» channel. Web: index.web.ts (Push API + public/sw.js).
// Not in Expo Go (no remote push there since SDK 53), nor on iOS (the iPhone app isn't published; the backend has no APNs).
import { Platform } from 'react-native';
import { isRunningInExpoGo } from 'expo';
import * as Notifications from 'expo-notifications';
import { AndroidImportance } from 'expo-notifications';
import { api } from '../api';
import { parsePushData, PushHandlers, PushMessage, PushPermission } from './shared';

export * from './shared';

const CHANNEL = 'default';
export const pushSupported = Platform.OS === 'android' && !isRunningInExpoGo();

if (pushSupported) {
  // arriving while the app is open: into the notification list quietly (the bell shows it too)
  Notifications.setNotificationHandler({
    handleNotification: async () => ({ shouldShowBanner: true, shouldShowList: true, shouldPlaySound: false, shouldSetBadge: false }),
  });
}

/** The web needs the server's VAPID key; Android needs nothing. */
export function configurePush(_cfg: { webKey?: string | null }) {}

/** Android 13+: a channel must exist before asking for permission (else the system prompt never shows). */
let channel: Promise<unknown> | null = null;
const ensureChannel = () => (channel ??= Notifications.setNotificationChannelAsync(CHANNEL, {
  name: 'پیام‌های هایپر کتاب',
  description: 'کتاب‌های تازه، تخفیف‌ها و خبرهای فروشگاه',
  importance: AndroidImportance.DEFAULT,
  lightColor: '#C02E2C',
}).catch(() => null));

export async function pushPermission(): Promise<PushPermission> {
  if (!pushSupported) return 'unsupported';
  try {
    const p = await Notifications.getPermissionsAsync();
    if (p.granted) return 'granted';
    return p.canAskAgain ? 'default' : 'denied';
  } catch {
    return 'unsupported';
  }
}

/** Asks for permission (from a tap), then registers this phone. */
export async function enablePush(): Promise<PushPermission> {
  if (!pushSupported) return 'unsupported';
  try {
    await ensureChannel();
    const p = await Notifications.requestPermissionsAsync();
    if (!p.granted) return p.canAskAgain ? 'default' : 'denied';
  } catch {
    return 'unsupported';
  }
  await registerPush();
  return 'granted';
}

/** Permission already given: send the current FCM token (every start, and when it changes). Never asks. */
export async function registerPush(): Promise<boolean> {
  if (!pushSupported) return false;
  try {
    if (!(await Notifications.getPermissionsAsync()).granted) return false;
    await ensureChannel();
    const t = await Notifications.getDevicePushTokenAsync();
    if (t.type !== 'android' || typeof t.data !== 'string' || !t.data) return false;
    await api.pushRegister('fcm', t.data);
    return true;
  } catch {
    return false; // a build without google-services.json, no Google Play services, or offline
  }
}

/** Turned off in the app: the server stops sending to this phone (the FCM token itself stays valid). */
export async function disablePush(): Promise<void> {
  await api.pushUnregister().catch(() => {});
}

const toMessage = (n: Notifications.Notification): PushMessage => ({
  title: n.request.content.title ?? '',
  body: n.request.content.body ?? '',
  data: parsePushData(n.request.content.data),
});

// a tap is handled once, even when the listeners are attached again (sign-in, settings change)
const handled = new Set<string>();

export function listenPush(on: PushHandlers): () => void {
  if (!pushSupported) return () => {};
  const open = (r: Notifications.NotificationResponse | null) => {
    if (!r || r.actionIdentifier !== Notifications.DEFAULT_ACTION_IDENTIFIER) return;
    const id = r.notification.request.identifier;
    if (handled.has(id)) return;
    handled.add(id);
    Notifications.clearLastNotificationResponseAsync().catch(() => {});
    on.opened(toMessage(r.notification));
  };
  const subs = [
    Notifications.addNotificationReceivedListener((n) => on.received(toMessage(n))),
    Notifications.addNotificationResponseReceivedListener(open),
    Notifications.addPushTokenListener(() => on.token()),
  ];
  // the app was started by tapping a notification
  Notifications.getLastNotificationResponseAsync().then(open).catch(() => {});
  return () => subs.forEach((s) => s.remove());
}
