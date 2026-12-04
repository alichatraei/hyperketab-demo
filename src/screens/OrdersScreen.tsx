import React, { useState } from 'react';
import { Pressable, ScrollView, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, fa, faDate, price } from '../theme';
import { byId } from '../data/books';
import { Cover, Empty, Icon, Pill, s, Segmented, T, TopBar } from '../components/ui';
import { Order, ORDER_STATUS, OrderStatus, useStore } from '../state/store';
import type { ScreenProps } from '../navigation';

export const STEPS: { n: string; at: OrderStatus[] }[] = [
  { n: 'ثبت شد', at: ['processing', 'shipped', 'delivered'] },
  { n: 'آماده‌سازی', at: ['shipped', 'delivered'] },
  { n: 'تحویل به پست', at: ['shipped', 'delivered'] },
  { n: 'تحویل', at: ['delivered'] },
];

export function Tracker({ status }: { status: OrderStatus }) {
  const current = STEPS.findIndex((x) => !x.at.includes(status));
  return (
    <View style={[s.row, { alignItems: 'flex-start' }]}>
      {STEPS.map((x, i) => {
        const done = x.at.includes(status), now = i === current;
        return (
          <React.Fragment key={x.n}>
            <View style={{ alignItems: 'center', gap: 6, width: 62 }}>
              <View style={{ width: 28, height: 28, borderRadius: 14, alignItems: 'center', justifyContent: 'center', backgroundColor: done ? colors.ok : now ? colors.print : colors.soft2 }}>
                {done ? <Icon name="check" size={14} color="#fff" /> : now ? <Icon name={i === 3 ? 'truck' : 'clock'} size={14} color="#fff" /> : null}
              </View>
              <T w={now ? 'bold' : 'medium'} size={11} color={done || now ? colors.ink : colors.text2} style={{ textAlign: 'center' }}>{x.n}</T>
            </View>
            {i < STEPS.length - 1 ? <View style={{ flex: 1, height: 3, borderRadius: 3, marginTop: 13, backgroundColor: STEPS[i + 1].at.includes(status) ? colors.ok : colors.soft2 }} /> : null}
          </React.Fragment>
        );
      })}
    </View>
  );
}

const summary = (o: Order) => {
  const p = o.items.filter((i) => i.format === 'print').reduce((n, i) => n + i.qty, 0);
  const d = o.items.filter((i) => i.format !== 'print').length;
  return [p ? `${fa(p)} کتاب چاپی` : '', d ? `${fa(d)} کتاب دیجیتال` : ''].filter(Boolean).join(' و ');
};

export default function OrdersScreen({ navigation }: ScreenProps<'Orders'>) {
  const { orders } = useStore();
  const groups = {
    current: orders.filter((o) => o.status === 'processing' || o.status === 'shipped'),
    done: orders.filter((o) => o.status === 'delivered'),
    back: orders.filter((o) => o.status === 'returned' || o.status === 'cancelled'),
  };
  const labels = [`جاری (${fa(groups.current.length)})`, `تحویل‌شده (${fa(groups.done.length)})`, `مرجوعی (${fa(groups.back.length)})`];
  const [tab, setTab] = useState(groups.current.length ? 0 : 1);
  const list = [groups.current, groups.done, groups.back][tab];

  return (
    <SafeAreaView style={s.screen}>
      <TopBar title="سفارش‌های من" onBack={() => (navigation.canGoBack() ? navigation.goBack() : navigation.navigate('Tabs'))} />
      <ScrollView contentContainerStyle={{ padding: 16, gap: 14, flexGrow: 1 }}>
        <Segmented items={labels} value={labels[tab]} onChange={(v) => setTab(labels.indexOf(v))} />
        {list.length ? list.map((o) => {
          const st = ORDER_STATUS[o.status];
          return (
            <Pressable key={o.id} accessibilityRole="link" accessibilityLabel={`سفارش ${o.id}`} onPress={() => navigation.navigate('OrderDetail', { id: o.id })}
              style={({ pressed }) => ({ backgroundColor: colors.soft, borderRadius: 18, padding: 16, gap: 16, opacity: pressed ? 0.85 : 1 })}>
              <View style={[s.row, { justifyContent: 'space-between', alignItems: 'flex-start' }]}>
                <View><T w="bold" size={15}>سفارش {o.id}</T><T size={12} color={colors.text2}>{faDate(o.at)} – {summary(o)}</T></View>
                <Pill label={st.label} tone={st.tone} />
              </View>
              {o.items.some((i) => i.format === 'print') && (o.status === 'processing' || o.status === 'shipped') ? <Tracker status={o.status} /> : null}
              <View style={[s.row, { gap: 6 }]}>
                {o.items.slice(0, 4).map((i) => <Cover key={i.bookId + i.format} book={byId(i.bookId)} width={40} square={i.format === 'audio'} />)}
                <View style={{ flex: 1 }} />
                <View style={{ alignItems: 'flex-end' }}><T size={11.5} color={colors.text2}>مبلغ کل</T><T w="bold" size={15}>{price(o.total)} تومان</T></View>
                <Icon name="cl" size={18} color={colors.text2} />
              </View>
            </Pressable>
          );
        }) : (
          <Empty icon="bag" title={tab === 0 ? 'سفارش جاری ندارید' : tab === 1 ? 'سفارش تحویل‌شده‌ای نیست' : 'سفارش مرجوعی ندارید'} action={tab === 0 ? 'رفتن به فروشگاه' : undefined} onAction={() => navigation.navigate('Tabs', { screen: 'Home' })} />
        )}
      </ScrollView>
    </SafeAreaView>
  );
}
