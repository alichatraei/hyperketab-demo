import React, { useCallback, useState } from 'react';
import { ActivityIndicator, Pressable, RefreshControl, ScrollView, View } from 'react-native';
import { useFocusEffect } from '@react-navigation/native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, fa } from '../theme';
import { Button, Empty, Icon, Pill, s, Segmented, T, TopBar } from '../components/ui';
import { useStore } from '../state/store';
import { api, ApiError, Ticket } from '../api';
import { categoryIcon, categoryLabel, TICKET_STATUS } from '../data/tickets';
import type { ScreenProps } from '../navigation';

const MIN = 60000, HOUR = 3600000, DAY = 86400000;
export function ago(ts: number) {
  const d = Date.now() - ts;
  if (d < MIN) return 'همین الان';
  if (d < HOUR) return `${fa(Math.floor(d / MIN))} دقیقه پیش`;
  if (d < DAY) return `${fa(Math.floor(d / HOUR))} ساعت پیش`;
  if (d < 2 * DAY) return 'دیروز';
  if (d < 30 * DAY) return `${fa(Math.floor(d / DAY))} روز پیش`;
  return new Date(ts).toLocaleDateString('fa-IR', { day: 'numeric', month: 'long' });
}

export function TicketRow({ t, onPress }: { t: Ticket; onPress: () => void }) {
  const st = TICKET_STATUS[t.status];
  const fresh = t.unread > 0;
  return (
    <Pressable accessibilityRole="link" accessibilityLabel={`${fresh ? 'پاسخ تازه، ' : ''}${t.subject}، ${st.label}`} onPress={onPress}
      style={({ pressed }) => ({ backgroundColor: fresh ? colors.redTint : colors.soft, borderRadius: 18, padding: 14, gap: 10, opacity: pressed ? 0.85 : 1 })}>
      <View style={[s.row, { gap: 12, alignItems: 'flex-start' }]}>
        <View style={{ width: 40, height: 40, borderRadius: 12, backgroundColor: colors.card, alignItems: 'center', justifyContent: 'center' }}>
          <Icon name={categoryIcon(t.category)} size={20} duo />
        </View>
        <View style={{ flex: 1, gap: 2 }}>
          <T w="bold" size={14.5} numberOfLines={2}>{t.subject}</T>
          <T size={12} color={colors.text2} numberOfLines={1}>{categoryLabel(t.category)}{t.order ? ` · سفارش ${fa(t.order)}` : ''}</T>
        </View>
        <Pill label={st.label} tone={st.tone} />
      </View>
      {t.last ? (
        <T size={13} color={colors.text2} numberOfLines={2} style={{ lineHeight: 23 }}>
          <T w="bold" size={13} color={t.last.from === 'staff' ? colors.red : colors.text2}>{t.last.from === 'staff' ? 'پشتیبانی: ' : 'شما: '}</T>
          {t.last.text}
        </T>
      ) : null}
      <View style={[s.row, { justifyContent: 'space-between' }]}>
        <T size={11.5} color={colors.muted}>تیکت {fa(`#${t.id}`)} · {ago(t.lastAt)}</T>
        {fresh ? (
          <View style={[s.row, { gap: 6 }]}>
            <T w="bold" size={12} color={colors.red}>پاسخ تازه</T>
            <View style={{ minWidth: 20, paddingHorizontal: 6, borderRadius: 99, backgroundColor: colors.red, alignItems: 'center' }}>
              <T w="bold" size={11} color="#fff" style={{ lineHeight: 20 }}>{fa(t.unread)}</T>
            </View>
          </View>
        ) : <Icon name="cl" size={16} color={colors.muted} />}
      </View>
    </Pressable>
  );
}

export default function TicketsScreen({ navigation }: ScreenProps<'Tickets'>) {
  const { loggedIn, refreshTickets } = useStore();
  const [items, setItems] = useState<Ticket[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [refreshing, setRefreshing] = useState(false);
  const [tab, setTab] = useState(0);

  const load = useCallback(async (pull = false) => {
    if (!loggedIn) return;
    if (pull) setRefreshing(true);
    try {
      setItems(await api.tickets());
      setError(null);
    } catch (e) {
      setError(e instanceof ApiError ? e.message : 'دریافت تیکت‌ها ممکن نشد.');
    } finally {
      setRefreshing(false);
    }
    refreshTickets();
  }, [loggedIn, refreshTickets]);
  // every time the list comes back into view (after reading or writing a ticket)
  useFocusEffect(useCallback(() => { load(); }, [load]));

  const back = () => (navigation.canGoBack() ? navigation.goBack() : navigation.navigate('Support'));
  const newTicket = () => navigation.navigate('NewTicket');

  if (!loggedIn) {
    return (
      <SafeAreaView style={s.screen}>
        <TopBar title="تیکت‌های پشتیبانی" onBack={back} />
        <Empty icon="chat" title="برای ارسال تیکت وارد شوید" sub="تیکت‌ها به حساب کاربری شما وصل‌اند تا پاسخ پشتیبانی را همین‌جا و با اعلان ببینید."
          action="ورود یا ثبت‌نام" onAction={() => navigation.navigate('Login', { next: 'Tickets' })} />
      </SafeAreaView>
    );
  }

  const current = (items ?? []).filter((t) => t.status !== 'closed');
  const closed = (items ?? []).filter((t) => t.status === 'closed');
  const labels = [`جاری (${fa(current.length)})`, `بسته‌شده (${fa(closed.length)})`];
  const list = tab === 0 ? current : closed;

  return (
    <SafeAreaView style={s.screen}>
      <TopBar title="تیکت‌های پشتیبانی" onBack={back} />
      {items === null && !error ? (
        <View style={{ flex: 1, alignItems: 'center', justifyContent: 'center' }}><ActivityIndicator color={colors.red} /></View>
      ) : (
        <ScrollView contentContainerStyle={{ padding: 16, gap: 12, flexGrow: 1, paddingBottom: 28 }}
          refreshControl={<RefreshControl refreshing={refreshing} onRefresh={() => load(true)} tintColor={colors.red} colors={[colors.red]} />}>
          <View style={[s.row, { gap: 12, padding: 14, borderRadius: 16, backgroundColor: colors.soft }]}>
            <View style={{ flex: 1, gap: 2 }}>
              <T w="bold" size={14.5}>مشکلی پیش آمده؟</T>
              <T size={12.5} color={colors.text2}>تیکت بفرستید؛ پاسخ را اینجا و با اعلان می‌بینید.</T>
            </View>
            <Button small title="تیکت جدید" icon="plus" onPress={newTicket} />
          </View>

          {error ? (
            <View style={[s.row, { gap: 8, padding: 12, borderRadius: 12, backgroundColor: colors.redTint }]} accessibilityRole="alert">
              <Icon name="x" size={16} color={colors.red} />
              <T size={12.5} color={colors.red} style={{ flex: 1 }}>{error}</T>
              <Button small variant="ghost" title="تلاش دوباره" onPress={() => load()} />
            </View>
          ) : null}

          {items && items.length ? (
            <>
              <Segmented items={labels} value={labels[tab]} onChange={(v) => setTab(labels.indexOf(v))} />
              {list.length ? list.map((t) => (
                <TicketRow key={t.id} t={t} onPress={() => navigation.navigate('Ticket', { id: t.id })} />
              )) : (
                <Empty icon="chat" title={tab === 0 ? 'تیکت جاری ندارید' : 'تیکت بسته‌شده‌ای نیست'}
                  sub={tab === 0 ? 'تیکت‌هایی که پاسخشان تمام شده در «بسته‌شده» هستند.' : undefined} />
              )}
            </>
          ) : items ? (
            <Empty icon="chat" title="هنوز تیکتی نفرستاده‌اید" sub="سؤال یا مشکلی درباره سفارش، پرداخت یا مطالعه دارید؟ برای پشتیبانی بنویسید." action="ارسال تیکت" onAction={newTicket} />
          ) : null}
        </ScrollView>
      )}
    </SafeAreaView>
  );
}
