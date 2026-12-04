import React, { useEffect, useState } from 'react';
import { Pressable, ScrollView, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, fa, maskPhone, price } from '../theme';
import { byId } from '../data/books';
import { Button, Card, Cover, Empty, Icon, Progress, s, T, TopBar, useToast } from '../components/ui';
import { useStore } from '../state/store';
import { methodsFor, quoteShipping } from '../data/shipping';
import { Appear } from '../components/motion';
import { api, API, ApiError } from '../api';
import { openPayment } from '../api/pay';
import type { ScreenProps } from '../navigation';

function Radio({ on, title, sub, right, icon, onPress, disabled }: { on: boolean; title: string; sub: string; right?: string; icon: string; onPress: () => void; disabled?: boolean }) {
  return (
    <Pressable accessibilityRole="radio" accessibilityState={{ checked: on, disabled }} onPress={onPress} disabled={disabled}
      style={({ pressed }) => [s.row, { gap: 12, padding: 14, borderRadius: 14, borderWidth: on ? 1.5 : 1, borderColor: on ? colors.ink : colors.border, backgroundColor: pressed ? colors.soft : colors.card, opacity: disabled ? 0.45 : 1 }]}>
      <View style={{ width: 20, height: 20, borderRadius: 10, borderWidth: on ? 6 : 1.5, borderColor: on ? colors.ink : colors.borderStrong }} />
      <Icon name={icon} size={22} color={on ? colors.ink : colors.text2} />
      <View style={{ flex: 1 }}><T w="bold">{title}</T><T size={12} color={colors.text2}>{sub}</T></View>
      {right ? <T w="bold" size={13}>{right}</T> : null}
    </Pressable>
  );
}

export default function CheckoutScreen({ navigation }: ScreenProps<'Checkout'>) {
  const toast = useToast();
  const { totals, cart, addresses, defaultAddress, wallet, loggedIn, placeOrder, applyOrder, coupon, shippingRules, sync } = useStore();
  const hasPrint = cart.some((c) => c.format === 'print');
  const address = addresses.find((a) => a.id === defaultAddress) ?? addresses[0];
  const methods = methodsFor(shippingRules, address?.city);
  const [shipPick, setShip] = useState<string>('post');
  const ship = methods.some((m) => m.key === shipPick) ? shipPick : methods[0]?.key ?? 'post';
  const [pay, setPay] = useState<'wallet' | 'gateway'>('gateway');
  const [busy, setBusy] = useState(false);
  useEffect(() => { if (!loggedIn) navigation.replace('Login', { next: 'Checkout' }); }, [loggedIn, navigation]);

  const quote = quoteShipping(shippingRules, totals.physical, totals.physicalCount, ship, address?.city);
  const { packaging, shipping, offer } = quote;
  const total = totals.payable + quote.total;
  const walletShort = wallet < total;

  if (!cart.length) {
    return (
      <SafeAreaView style={s.screen}>
        <TopBar title="تکمیل خرید" onBack={() => navigation.goBack()} />
        <Empty icon="bag" title="سبد خرید خالی است" action="بازگشت به فروشگاه" onAction={() => navigation.navigate('Tabs', { screen: 'Home' })} />
      </SafeAreaView>
    );
  }

  const submit = async () => {
    if (hasPrint && !address) { toast('برای ارسال کتاب چاپی یک آدرس اضافه کنید', 'pin'); navigation.navigate('AddressForm'); return; }
    if (pay === 'wallet' && walletShort) { toast('موجودی کیف پول کافی نیست', 'wallet'); return; }
    setBusy(true);
    try {
      const r = await api.createOrder({
        items: cart, coupon, ship: hasPrint ? ship : undefined, address: hasPrint ? address : undefined, pay, expected: { packaging, shipping, total },
      });
      if (!API.mock) {
        if (r.paymentUrl) {
          // the cart stays until the bank confirms; PayResult clears it
          toast('در حال انتقال به درگاه پرداخت…', 'card');
          await openPayment(r.paymentUrl);
          return;
        }
        const o = r.order ? applyOrder(r.order) : null;
        navigation.reset({ index: 1, routes: [{ name: 'Tabs', params: { screen: 'Library' } }, { name: 'PayResult', params: { ok: true, kind: 'order', orderId: o?.id ?? r.orderId, amount: o?.total ?? total, ref: 'WALLET' } }] });
        return;
      }
      const { orderId } = r;
      if (pay === 'wallet') {
        const o = placeOrder({ id: orderId, ship, shipping, packaging, pay, address });
        navigation.reset({ index: 1, routes: [{ name: 'Tabs', params: { screen: 'Library' } }, { name: 'PayResult', params: { ok: true, kind: 'order', orderId: o.id, amount: o.total, ref: 'WALLET' } }] });
      } else {
        // mock build: the labelled gateway simulator
        navigation.navigate('Gateway', { kind: 'order', amount: total, orderId, payload: { ship, shipping, packaging, addressId: address?.id } });
      }
    } catch (e) {
      // 502 payment_pending: the wallet couldn't confirm in time — the server settles it; refresh orders and balance
      if (e instanceof ApiError && e.status === 502) sync();
      toast(e instanceof ApiError ? e.message : 'ثبت سفارش ممکن نشد. دوباره تلاش کنید.');
    } finally { setBusy(false); }
  };

  return (
    <SafeAreaView style={s.screen}>
      <TopBar title="تکمیل خرید" onBack={() => navigation.goBack()} />
      <ScrollView contentContainerStyle={{ padding: 16, gap: 18, paddingBottom: 24 }}>
        <View style={[s.row, { gap: 6 }]}>
          {cart.slice(0, 6).map((c) => <Cover key={c.bookId + c.format} book={byId(c.bookId)} width={40} square={c.format === 'audio'} />)}
          {cart.length > 6 ? <T w="bold" color={colors.text2}>+{fa(cart.length - 6)}</T> : null}
          <View style={{ flex: 1 }} />
          <T size={12.5} color={colors.text2}>{fa(totals.items)} کتاب</T>
        </View>

        {hasPrint ? (
          <View style={{ gap: 10 }}>
            <T w="extrabold" size={16}>آدرس تحویل کتاب‌های چاپی</T>
            {address ? (
              <Card style={[s.row, { gap: 12, alignItems: 'flex-start' }]}>
                <Icon name="pin" color={colors.red} />
                <View style={{ flex: 1 }}>
                  <T w="bold">{address.title}</T>
                  <T size={13} style={{ lineHeight: 24 }}>{`${address.province}، ${address.city}، ${address.line}، پلاک ${fa(address.plaque)}${address.unit ? `، واحد ${fa(address.unit)}` : ''}`}</T>
                  <T size={12} color={colors.text2}>{address.receiver} – {maskPhone(address.phone)}</T>
                </View>
                <Pressable accessibilityRole="button" onPress={() => navigation.navigate('Addresses', { pick: true })} hitSlop={10}><T w="bold" size={13} color={colors.red}>تغییر</T></Pressable>
              </Card>
            ) : (
              <Button variant="outline" icon="plus" title="افزودن آدرس تحویل" onPress={() => navigation.navigate('AddressForm')} />
            )}
            {offer.available ? (
              <Appear style={{ borderRadius: 18, padding: 16, gap: 10, backgroundColor: offer.unlocked ? colors.okTint : colors.soft }}>
                <View style={[s.row, { gap: 10, alignItems: 'flex-start' }]}>
                  <Icon name={offer.unlocked ? 'check' : 'truck'} size={22} color={offer.unlocked ? colors.ok : colors.ink} duo={!offer.unlocked} />
                  <View style={{ flex: 1, gap: 2 }}>
                    <T w="bold" size={15} color={offer.unlocked ? colors.ok : colors.ink}>{offer.unlocked ? 'ارسال و بسته‌بندی رایگان شد' : 'پیشنهاد ارسال رایگان'}</T>
                    <T size={13} color={offer.unlocked ? colors.ok : colors.text2} style={{ lineHeight: 23 }}>{offer.message}</T>
                  </View>
                </View>
                {!offer.unlocked ? (
                  <>
                    <View style={s.row}><Progress value={offer.progress} color={colors.ok} /></View>
                    <Button small variant="dark" icon="bag" title="بازگشت و خرید بیشتر"
                      onPress={() => navigation.navigate('Tabs', { screen: 'Categories', params: { fmt: 'print' } })} />
                  </>
                ) : null}
              </Appear>
            ) : null}
            <T w="extrabold" size={16}>روش ارسال</T>
            {shippingRules.methods.map((m) => {
              const allowed = methods.some((x) => x.key === m.key);
              const q = quoteShipping(shippingRules, totals.physical, totals.physicalCount, m.key, address?.city);
              return (
                <Radio key={m.key} on={ship === m.key} onPress={() => setShip(m.key)} disabled={!allowed} icon={m.key === 'courier' ? 'zap' : 'truck'} title={m.title}
                  sub={allowed ? m.eta : 'برای این آدرس در دسترس نیست'} right={offer.unlocked ? 'رایگان' : allowed ? `${price(q.shipping)} تومان` : undefined} />
              );
            })}
          </View>
        ) : null}
        {cart.some((c) => c.format !== 'print') ? (
          <View style={[s.row, { gap: 8, padding: 10, borderRadius: 12, backgroundColor: colors.ebookTint }]}>
            <Icon name="zap" size={16} color={colors.ebook} />
            <T w="medium" size={12.5} color={colors.ebook} style={{ flex: 1 }}>کتاب‌های الکترونیک و صوتی پس از پرداخت، فوراً در کتابخانه شما هستند.</T>
          </View>
        ) : null}
        <View style={{ gap: 10 }}>
          <T w="extrabold" size={16}>روش پرداخت</T>
          <Radio on={pay === 'wallet'} onPress={() => setPay('wallet')} icon="wallet" title="کیف پول هایپر" sub={`موجودی: ${price(wallet)} تومان${walletShort ? ' · کافی نیست' : ''}`} />
          {pay === 'wallet' && walletShort ? (
            <Pressable accessibilityRole="link" onPress={() => navigation.navigate('Wallet')} style={[s.row, { gap: 6, paddingHorizontal: 4 }]}>
              <Icon name="plus" size={16} color={colors.red} /><T w="bold" size={13} color={colors.red}>افزایش موجودی ({price(total - wallet)} تومان کم است)</T>
            </Pressable>
          ) : null}
          <Radio on={pay === 'gateway'} onPress={() => setPay('gateway')} icon="card" title="پرداخت اینترنتی" sub="درگاه شاپرک · همه کارت‌های بانکی" />
        </View>
        <Card style={{ gap: 12 }}>
          <View style={[s.row, { justifyContent: 'space-between' }]}><T color={colors.text2}>مبلغ کتاب‌ها</T><T w="bold">{price(totals.subtotal)} تومان</T></View>
          {totals.discount ? <View style={[s.row, { justifyContent: 'space-between' }]}><T color={colors.red}>تخفیف</T><T w="bold" color={colors.red}>−{price(totals.discount)} تومان</T></View> : null}
          {totals.couponOff ? <View style={[s.row, { justifyContent: 'space-between' }]}><T color={colors.red}>کد تخفیف {coupon}</T><T w="bold" color={colors.red}>−{price(totals.couponOff)} تومان</T></View> : null}
          {hasPrint ? <View style={[s.row, { justifyContent: 'space-between' }]}><T color={colors.text2}>هزینه چاپ و بسته‌بندی ({fa(totals.physicalCount)} کتاب)</T><T w="bold" color={packaging ? colors.ink : colors.ok}>{packaging ? price(packaging) + ' تومان' : 'رایگان'}</T></View> : null}
          {hasPrint ? <View style={[s.row, { justifyContent: 'space-between' }]}><T color={colors.text2}>هزینه ارسال</T><T w="bold" color={shipping ? colors.ink : colors.ok}>{shipping ? price(shipping) + ' تومان' : 'رایگان'}</T></View> : null}
          <View style={{ height: 1, backgroundColor: colors.border }} />
          <View style={[s.row, { justifyContent: 'space-between' }]}><T w="bold" size={16}>مبلغ قابل پرداخت</T><T w="bold" size={16}>{price(total)} تومان</T></View>
        </Card>
        <T size={11.5} color={colors.text2} style={{ lineHeight: 22 }}>با پرداخت، <T size={11.5} w="bold" color={colors.text2}>قوانین خرید و حریم خصوصی</T> هایپر کتاب را می‌پذیرید. خرید {byId(cart[0].bookId).title}{cart.length > 1 ? ` و ${fa(cart.length - 1)} کتاب دیگر` : ''}.</T>
      </ScrollView>
      <View style={{ padding: 16, borderTopWidth: 1, borderTopColor: colors.border, backgroundColor: colors.card }}>
        <Button title={`پرداخت ${price(total)} تومان`} icon="shield" loading={busy} disabled={pay === 'wallet' && walletShort} onPress={submit} />
      </View>
    </SafeAreaView>
  );
}
