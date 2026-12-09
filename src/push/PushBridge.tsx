// Connects push notifications to the app: registers this device while the user is signed in with notifications on,
// puts arriving messages in the bell, opens the linked book/category on a tap, and offers once (after signing in)
// to turn notifications on.
import React, { useCallback, useEffect, useRef, useState } from 'react';
import { AppState, Platform, View } from 'react-native';
import { api, API } from '../api';
import { useAppConfig } from '../api/config';
import { colors } from '../theme';
import { Button, Icon, Sheet, T, useToast } from '../components/ui';
import { isStandalone } from '../web/install';
import { campaignNotif, ticketNotif, useStore } from '../state/store';
import { campaignNotifId, configurePush, enablePush, listenPush, PushMessage, PushPermission, pushPermission, pushRoute, pushSupported, registerPush, ticketNotifId } from './index';

type Target = { screen: string; params?: any };

/** The OS permission for notifications, re-read when the app comes back (the user may have changed it). */
export function usePushPermission(): [PushPermission, () => void] {
  const cfg = useAppConfig();
  const webKey = cfg.push?.webKey ?? null;
  const [perm, setPerm] = useState<PushPermission>('unsupported');
  const read = useCallback(() => { pushPermission().then(setPerm).catch(() => {}); }, []);
  useEffect(() => {
    configurePush({ webKey });
    read();
    const sub = AppState.addEventListener('change', (a) => { if (a === 'active') read(); });
    return () => sub.remove();
  }, [read, webKey]);
  return [perm, read];
}

/** Turning notifications on from a tap — call first thing in the press handler (iPhone web apps need that). */
export function turnOnPush(after: (r: PushPermission) => void) {
  enablePush().then(after).catch(() => after('unsupported'));
}

export const PUSH_DENIED = Platform.OS === 'web'
  ? 'اجازه اعلان داده نشد؛ از تنظیمات مرورگر برای این سایت روشنش کنید.'
  : 'اجازه اعلان داده نشد؛ از تنظیمات گوشی › برنامه‌ها › هایپر کتاب روشنش کنید.';

export default function PushBridge({ ready, open }: { ready: boolean; open: (to: Target) => void }) {
  const store = useStore();
  const { hydrated, loggedIn, settings, pushAsked, addNotif, markRead, setPushAsked, refreshTickets } = store;
  const userKey = store.user?.token;
  const toast = useToast();
  const [perm, readPerm] = usePushPermission(); // web: 'unsupported' until the server's key has loaded

  // this device's push address → server (every start while signed in with notifications on)
  useEffect(() => {
    if (API.mock || !hydrated || !userKey || !settings.push || perm !== 'granted') return;
    registerPush();
  }, [hydrated, userKey, settings.push, perm]);

  // a tap opens its target once the navigator is ready (cold start: the store loads first)
  const pending = useRef<Target | null>(null);
  const flush = useCallback(() => {
    if (!ready || !pending.current) return;
    const to = pending.current;
    pending.current = null;
    open(to);
  }, [ready, open]);
  useEffect(flush, [flush]);

  const latest = useRef({ addNotif, markRead, flush, settings, refreshTickets });
  useEffect(() => { latest.current = { addNotif, markRead, flush, settings, refreshTickets }; });
  useEffect(() => listenPush({
    received: (m: PushMessage) => {
      const cid = m.data.cid;
      if (cid && m.title) latest.current.addNotif(campaignNotif({ cid, at: Date.now(), title: m.title, body: m.body, data: m.data, read: false }));
      // a support reply: into the bell, and the tickets' badge (an open thread reloads when it changes)
      if (m.data.link === 'ticket' && m.data.id) {
        if (m.title) latest.current.addNotif(ticketNotif({ at: Date.now(), title: m.title, body: m.body, data: m.data, read: false }));
        latest.current.refreshTickets();
      }
    },
    opened: (m: PushMessage) => {
      const cid = m.data.cid;
      if (m.data.link === 'ticket' && m.data.id) {
        if (m.title) latest.current.addNotif(ticketNotif({ at: Date.now(), title: m.title, body: m.body, data: m.data, read: true }));
        else if (m.data.mid) latest.current.markRead(ticketNotifId(m.data.mid));
      } else if (cid) {
        if (m.title) latest.current.addNotif(campaignNotif({ cid, at: Date.now(), title: m.title, body: m.body, data: m.data, read: true }));
        else latest.current.markRead(campaignNotifId(cid));
        api.inboxOpened(cid).catch(() => {});
      }
      pending.current = pushRoute(m.data) ?? { screen: 'Notifications' };
      latest.current.flush();
    },
    token: () => { if (latest.current.settings.push) registerPush(); },
  }), []);

  // offer notifications once, a moment after signing in (web: only in the installed app, where iOS allows push)
  const [ask, setAsk] = useState(false);
  const canOffer = !API.mock && pushSupported && hydrated && loggedIn && settings.push && !pushAsked && perm === 'default'
    && (Platform.OS !== 'web' || __DEV__ || isStandalone());
  useEffect(() => {
    if (!canOffer || !ready) return;
    const t = setTimeout(() => setAsk(true), 2500);
    return () => clearTimeout(t);
  }, [canOffer, ready]);
  const close = () => { setAsk(false); setPushAsked(); };

  return (
    <Sheet visible={ask} onClose={close}
      footer={(
        <View style={{ gap: 8 }}>
          <Button title="روشن کردن اعلان‌ها" icon="bell" onPress={() => {
            turnOnPush((r) => {
              readPerm();
              if (r === 'granted') toast('اعلان‌ها روشن شد', 'check');
              else if (r === 'denied') toast(PUSH_DENIED);
            });
            close();
          }} />
          <Button title="بعداً" variant="ghost" onPress={close} />
        </View>
      )}>
      <View style={{ alignItems: 'center', gap: 10, paddingVertical: 8 }}>
        <View style={{ width: 64, height: 64, borderRadius: 20, backgroundColor: colors.redTint, alignItems: 'center', justifyContent: 'center' }}>
          <Icon name="bell" size={30} color={colors.red} />
        </View>
        <T w="extrabold" size={18} style={{ textAlign: 'center' }}>از کتاب‌های تازه جا نمانید</T>
        <T size={13.5} color={colors.text2} style={{ textAlign: 'center', lineHeight: 25 }}>
          با روشن کردن اعلان‌ها، خبر کتاب‌های تازه و تخفیف‌ها همان لحظه به دستتان می‌رسد. هر وقت خواستید از تنظیمات خاموشش کنید.
        </T>
      </View>
    </Sheet>
  );
}
