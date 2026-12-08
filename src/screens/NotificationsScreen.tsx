import React, { useEffect } from 'react';
import { Linking, Platform, Pressable, ScrollView, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, fa, faDate } from '../theme';
import { Button, Empty, Icon, s, T, TopBar, useToast } from '../components/ui';
import { Notif, useStore } from '../state/store';
import { api, API } from '../api';
import { PUSH_DENIED, turnOnPush, usePushPermission } from '../push/PushBridge';
import type { ScreenProps } from '../navigation';

const MIN = 60000, HOUR = 3600000, DAY = 86400000;
function ago(ts: number) {
  const d = Date.now() - ts;
  if (d < MIN) return 'همین الان';
  if (d < HOUR) return `${fa(Math.floor(d / MIN))} دقیقه پیش`;
  if (d < DAY) return `${fa(Math.floor(d / HOUR))} ساعت پیش`;
  if (d < 2 * DAY) return 'دیروز';
  if (d < 7 * DAY) return `${fa(Math.floor(d / DAY))} روز پیش`;
  return faDate(ts);
}

export default function NotificationsScreen({ navigation }: ScreenProps<'Notifications'>) {
  const { notifs, markRead, settings, setSetting, loggedIn, sync } = useStore();
  const toast = useToast();
  const [perm, readPerm] = usePushPermission();
  const list = [...notifs].sort((a, b) => b.at - a.at);
  const unread = list.filter((n) => !n.read).length;
  // live: the shop's latest messages
  useEffect(() => { if (!API.mock && loggedIn) sync(); }, [loggedIn, sync]);

  const open = (n: Notif) => {
    markRead(n.id);
    if (n.cid) api.inboxOpened(n.cid).catch(() => {});
    if (n.to) (navigation as any).navigate(n.to.screen, n.to.params);
  };
  // notifications are on in the app, but the phone/browser hasn't allowed them yet
  const needsOs = settings.push && !API.mock && loggedIn && (perm === 'default' || perm === 'denied');

  return (
    <SafeAreaView style={s.screen}>
      <TopBar title="اعلان‌ها" onBack={() => navigation.goBack()}
        right={unread ? (
          <Pressable accessibilityRole="button" accessibilityLabel="علامت‌گذاری همه به‌عنوان خوانده‌شده" onPress={() => markRead()} hitSlop={6}
            style={({ pressed }) => ({ minHeight: 44, justifyContent: 'center', paddingHorizontal: 10, opacity: pressed ? 0.6 : 1 })}>
            <T w="bold" size={13.5} color={colors.red}>خواندن همه</T>
          </Pressable>
        ) : null} />
      {list.length === 0 ? (
        <Empty icon="bell" title="اعلانی ندارید" sub="خبر سفارش‌ها، کتاب‌های تازه و تخفیف‌ها اینجا نمایش داده می‌شوند." />
      ) : (
        <ScrollView contentContainerStyle={{ padding: 16, gap: 10, paddingBottom: 32 }}>
          {!settings.push ? (
            <View style={[s.row, { gap: 10, padding: 12, borderRadius: 14, backgroundColor: colors.soft }]}>
              <Icon name="bell" size={20} color={colors.text2} />
              <T size={12.5} color={colors.text2} style={{ flex: 1 }}>اعلان‌های فوری خاموش است؛ خبرها فقط اینجا نمایش داده می‌شوند.</T>
              <Button small variant="ghost" title="روشن کردن" onPress={() => navigation.navigate('Settings')} />
            </View>
          ) : needsOs ? (
            <View style={[s.row, { gap: 10, padding: 12, borderRadius: 14, backgroundColor: colors.soft }]}>
              <Icon name="bell" size={20} color={colors.text2} />
              <T size={12.5} color={colors.text2} style={{ flex: 1 }}>
                {perm === 'denied' ? PUSH_DENIED : 'اعلان‌ها هنوز اجازه ندارند؛ خبرها فقط اینجا نمایش داده می‌شوند.'}
              </T>
              {perm === 'default' ? (
                <Button small variant="ghost" title="روشن کردن" onPress={() => turnOnPush((r) => {
                  readPerm();
                  if (r === 'granted') { setSetting('push', true); toast('اعلان‌ها روشن شد', 'check'); } else if (r === 'denied') toast(PUSH_DENIED);
                })} />
              ) : Platform.OS !== 'web' ? (
                <Button small variant="ghost" title="تنظیمات گوشی" onPress={() => Linking.openSettings().catch(() => {})} />
              ) : null}
            </View>
          ) : null}
          {unread ? <T w="medium" size={12.5} color={colors.text2}>{fa(unread)} اعلان خوانده‌نشده</T> : null}
          {list.map((n) => (
            <Pressable key={n.id} accessibilityRole={n.to ? 'link' : 'button'} accessibilityLabel={`${n.read ? '' : 'خوانده‌نشده، '}${n.title}، ${n.body}، ${ago(n.at)}`} onPress={() => open(n)}
              style={({ pressed }) => [{ flexDirection: 'row', gap: 12, padding: 14, borderRadius: 16, borderWidth: 1, borderColor: n.read ? colors.border : colors.redTint, backgroundColor: n.read ? colors.card : colors.redTint, opacity: pressed ? 0.8 : 1 }]}>
              <View style={{ width: 42, height: 42, borderRadius: 13, backgroundColor: n.read ? colors.soft : colors.card, alignItems: 'center', justifyContent: 'center' }}>
                <Icon name={n.icon} size={20} color={n.read ? colors.text2 : colors.red} />
              </View>
              <View style={{ flex: 1, gap: 2 }}>
                <T w={n.read ? 'medium' : 'bold'} size={14.5}>{n.title}</T>
                <T size={12.5} color={colors.text2} style={{ lineHeight: 22 }}>{n.body}</T>
                <T size={11.5} color={colors.muted}>{ago(n.at)}</T>
              </View>
              <View style={{ alignItems: 'center', justifyContent: 'space-between', paddingVertical: 4 }}>
                {!n.read ? <View accessibilityElementsHidden style={{ width: 9, height: 9, borderRadius: 5, backgroundColor: colors.red }} /> : <View style={{ width: 9, height: 9 }} />}
                {n.to ? <Icon name="cl" size={16} color={colors.muted} /> : null}
              </View>
            </Pressable>
          ))}
        </ScrollView>
      )}
    </SafeAreaView>
  );
}
