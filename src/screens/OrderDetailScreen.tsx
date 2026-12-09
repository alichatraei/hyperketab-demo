import React, { useState } from 'react';
import { Pressable, ScrollView, View } from 'react-native';
import * as Clipboard from 'expo-clipboard';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, fa, faDate, maskPhone, price } from '../theme';
import { byId } from '../data/books';
import { Button, Card, Confirm, Cover, Empty, FormatBadge, IconButton, Pill, s, T, TopBar, useNow, useToast } from '../components/ui';
import { ORDER_STATUS, useStore } from '../state/store';
import { Tracker } from './OrdersScreen';
import type { ScreenProps } from '../navigation';

const DAY = 86400000;

export default function OrderDetailScreen({ navigation, route }: ScreenProps<'OrderDetail'>) {
  const toast = useToast();
  const { orders, add, owns, returnOrder } = useStore();
  const [ask, setAsk] = useState(false);
  const now = useNow();
  const o = orders.find((x) => x.id === route.params.id);
  const back = () => (navigation.canGoBack() ? navigation.goBack() : navigation.navigate('Orders'));
  if (!o) {
    return (
      <SafeAreaView style={s.screen}>
        <TopBar title="جزئیات سفارش" onBack={back} />
        <Empty icon="bag" title="این سفارش پیدا نشد" action="همه سفارش‌ها" onAction={() => navigation.replace('Orders')} />
      </SafeAreaView>
    );
  }
  const st = ORDER_STATUS[o.status];
  const print = o.items.filter((i) => i.format === 'print');
  const canReturn = o.status === 'delivered' && print.length > 0 && now - o.at < 11 * DAY;
  const copy = async () => { await Clipboard.setStringAsync(o.tracking!); toast('کد رهگیری کپی شد', 'copy'); };
  const again = () => {
    let n = 0;
    for (const i of o.items) if (!owns(i.bookId, i.format)) { add(i.bookId, i.format); n++; }
    if (n) { toast(`${fa(n)} کتاب به سبد اضافه شد`, 'bag'); navigation.navigate('Tabs', { screen: 'Cart' }); }
    else toast('همه کتاب‌های این سفارش در کتابخانه شما هستند');
  };

  return (
    <SafeAreaView style={s.screen}>
      <TopBar title={`سفارش ${o.id}`} onBack={back} />
      <ScrollView contentContainerStyle={{ padding: 16, gap: 14 }}>
        <Card style={{ gap: 14 }}>
          <View style={[s.row, { justifyContent: 'space-between' }]}>
            <View><T w="bold" size={15}>وضعیت سفارش</T><T size={12} color={colors.text2}>{faDate(o.at, true)}</T></View>
            <Pill label={st.label} tone={st.tone} />
          </View>
          {print.length && o.status !== 'returned' && o.status !== 'cancelled' ? <Tracker status={o.status} /> : null}
          {o.tracking ? (
            <View style={[s.row, { backgroundColor: colors.soft, borderRadius: 12, padding: 10, gap: 10 }]}>
              <View style={{ flex: 1 }}><T size={11.5} color={colors.text2}>کد رهگیری پست</T><T w="bold" size={14} style={{ letterSpacing: 1 }}>{o.tracking.replace(/(\d{4})(?=\d)/g, '$1 ')}</T></View>
              <IconButton name="copy" label="کپی کد رهگیری" onPress={copy} />
            </View>
          ) : null}
        </Card>

        <Card style={{ paddingVertical: 4 }}>
          {o.items.map((i, k) => {
            const b = byId(i.bookId);
            const open = i.format === 'print' ? () => navigation.navigate('Book', { id: b.id }) : () => navigation.navigate(i.format === 'audio' ? 'Player' : 'Reader', { id: b.id });
            return (
              <Pressable key={i.bookId + i.format} accessibilityRole="link" onPress={open} style={[s.row, { gap: 12, paddingVertical: 10, borderTopWidth: k ? 1 : 0, borderTopColor: colors.border }]}>
                <Cover book={b} width={46} square={i.format === 'audio'} />
                <View style={{ flex: 1, gap: 3 }}>
                  <T w="bold" numberOfLines={1}>{b.title}</T>
                  <View style={[s.row, { gap: 6 }]}><FormatBadge k={i.format} />{i.qty > 1 ? <T size={12} color={colors.text2}>× {fa(i.qty)}</T> : null}</View>
                </View>
                <View style={{ alignItems: 'flex-end' }}>
                  <T w="bold" size={13}>{price(i.price * i.qty)}</T>
                  {i.format !== 'print' && o.status === 'delivered' ? <T w="bold" size={11.5} color={colors.red}>{i.format === 'audio' ? 'شنیدن' : 'خواندن'}</T> : null}
                </View>
              </Pressable>
            );
          })}
        </Card>

        {o.address ? (
          <Card style={{ gap: 4 }}>
            <T w="bold">ارسال به {o.address.title} · {o.ship === 'courier' ? 'پیک فوری' : 'پست پیشتاز'}</T>
            <T size={13} style={{ lineHeight: 24 }}>{`${o.address.province}، ${o.address.city}، ${o.address.line}، پلاک ${fa(o.address.plaque)}${o.address.unit ? `، واحد ${fa(o.address.unit)}` : ''}`}</T>
            <T size={12} color={colors.text2}>{o.address.receiver} – {maskPhone(o.address.phone)} – کد پستی {fa(o.address.postal)}</T>
          </Card>
        ) : null}

        <Card style={{ gap: 10 }}>
          <View style={[s.row, { justifyContent: 'space-between' }]}><T color={colors.text2}>مبلغ کتاب‌ها</T><T w="bold">{price(o.subtotal)} تومان</T></View>
          {o.discount ? <View style={[s.row, { justifyContent: 'space-between' }]}><T color={colors.red}>تخفیف</T><T w="bold" color={colors.red}>−{price(o.discount)} تومان</T></View> : null}
          {o.couponOff ? <View style={[s.row, { justifyContent: 'space-between' }]}><T color={colors.red}>کد {o.coupon}</T><T w="bold" color={colors.red}>−{price(o.couponOff)} تومان</T></View> : null}
          {print.length ? <View style={[s.row, { justifyContent: 'space-between' }]}><T color={colors.text2}>هزینه ارسال</T><T w="bold">{o.shipping ? `${price(o.shipping)} تومان` : 'رایگان'}</T></View> : null}
          <View style={{ height: 1, backgroundColor: colors.border }} />
          <View style={[s.row, { justifyContent: 'space-between' }]}><T w="bold" size={15}>پرداخت‌شده</T><T w="bold" size={15}>{price(o.total)} تومان</T></View>
          <T size={12} color={colors.text2}>روش پرداخت: {o.pay === 'wallet' ? 'کیف پول هایپر' : 'درگاه اینترنتی'}</T>
        </Card>

        <View style={{ gap: 10 }}>
          <Button title="خرید دوباره" icon="bag" variant="soft" onPress={again} />
          {canReturn ? <Button title="درخواست مرجوعی کتاب چاپی" variant="outline" onPress={() => setAsk(true)} /> : null}
          <Button title="تیکت پشتیبانی برای این سفارش" variant="ghost" icon="chat" onPress={() => navigation.navigate('NewTicket', { category: 'order', order: o.id })} />
        </View>
      </ScrollView>
      <Confirm visible={ask} onClose={() => setAsk(false)} title="مرجوع کردن سفارش" danger confirm="ثبت درخواست"
        body="کتاب‌های چاپی این سفارش را تا ۷ روز پس از تحویل می‌توانید مرجوع کنید. مأمور پست برای دریافت بسته با شما تماس می‌گیرد و مبلغ کتاب‌های چاپی به کیف پولتان برمی‌گردد."
        onConfirm={() => { returnOrder(o.id); toast('درخواست مرجوعی ثبت شد', 'check'); }} />
    </SafeAreaView>
  );
}
