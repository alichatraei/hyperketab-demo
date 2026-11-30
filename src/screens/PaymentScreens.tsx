// Payment.
// Real build: the order/top-up API returns a Shaparak URL, the app opens it in the system browser
// (Linking.openURL) and the bank redirects back to hyperketab://pay/result?… which lands on PayResult.
// Mock build: GatewayScreen is a clearly-labelled simulator — it never asks for card details.
import React, { useEffect, useState } from 'react';
import { View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, fa, price } from '../theme';
import { Button, Card, Icon, Logo, s, T, TopBar } from '../components/ui';
import { useStore } from '../state/store';
import { API } from '../api';
import type { ScreenProps } from '../navigation';

export function GatewayScreen({ navigation, route }: ScreenProps<'Gateway'>) {
  const { kind, amount, orderId, payload } = route.params;
  const { placeOrder, topUp, addresses } = useStore();
  const [busy, setBusy] = useState<'ok' | 'fail' | null>(null);
  const ref = () => String(Math.floor(100000000 + Math.random() * 899999999));

  const finish = (ok: boolean) => {
    setBusy(ok ? 'ok' : 'fail');
    setTimeout(() => {
      const r = ref();
      if (!ok) {
        navigation.replace('PayResult', { ok: false, kind, orderId, amount });
        return;
      }
      if (kind === 'wallet') {
        topUp(amount, r);
        navigation.reset({ index: 2, routes: [{ name: 'Tabs', params: { screen: 'Profile' } }, { name: 'Wallet' }, { name: 'PayResult', params: { ok: true, kind, amount, ref: r } }] });
      } else {
        const o = placeOrder({ id: orderId!, ship: payload?.ship, shipping: payload?.shipping ?? 0, pay: 'gateway', address: addresses.find((a) => a.id === payload?.addressId) });
        navigation.reset({ index: 1, routes: [{ name: 'Tabs', params: { screen: 'Library' } }, { name: 'PayResult', params: { ok: true, kind, orderId: o.id, amount: o.total, ref: r } }] });
      }
    }, 900);
  };

  return (
    <SafeAreaView style={[s.screen, { backgroundColor: colors.soft }]}>
      <TopBar title="درگاه پرداخت" onBack={() => finish(false)} />
      <View style={{ padding: 16, gap: 14, flex: 1 }}>
        <View style={[s.row, { gap: 8, padding: 12, borderRadius: 12, backgroundColor: colors.printTint }]}>
          <Icon name="shield" size={18} color={colors.print} />
          <T w="medium" size={12.5} color={colors.print} style={{ flex: 1 }}>شبیه‌ساز درگاه (نسخه نمایشی) — هیچ پرداخت واقعی انجام نمی‌شود و اطلاعات کارتی پرسیده نمی‌شود.</T>
        </View>
        <Card style={{ gap: 14, alignItems: 'center', paddingVertical: 24 }}>
          <Logo size={52} />
          <T w="bold" size={15}>پذیرنده: فروشگاه هایپر کتاب</T>
          <T size={12.5} color={colors.text2}>{kind === 'wallet' ? 'افزایش موجودی کیف پول' : `پرداخت سفارش ${orderId}`}</T>
          <View style={{ height: 1, alignSelf: 'stretch', backgroundColor: colors.border }} />
          <T size={12.5} color={colors.text2}>مبلغ قابل پرداخت</T>
          <T w="extrabold" size={28}>{price(amount)} <T size={14} color={colors.text2}>تومان</T></T>
          <T size={12} color={colors.muted}>{price(amount * 10)} ریال</T>
        </Card>
        <View style={{ flex: 1 }} />
        <Button title="پرداخت موفق (شبیه‌سازی)" icon="check" loading={busy === 'ok'} disabled={!!busy} onPress={() => finish(true)} />
        <Button title="انصراف از پرداخت" variant="outline" loading={busy === 'fail'} disabled={!!busy} onPress={() => finish(false)} />
      </View>
    </SafeAreaView>
  );
}

export function PayResultScreen({ navigation, route }: ScreenProps<'PayResult'>) {
  // from the app (params as typed) or from the bank via hyperketab://pay/result?ok=1&kind=topup&order=…
  const p = route.params as ScreenProps<'PayResult'>['route']['params'] & { order?: string };
  const ok = p.ok === true || String(p.ok) === '1' || String(p.ok) === 'true';
  const kind = (p.kind as string) === 'topup' || p.kind === 'wallet' ? 'wallet' : 'order';
  const orderId = p.orderId ?? p.order;
  const amount = Number(p.amount) || 0;
  const ref = p.ref;
  const { orders, wallet, sync, clearCart } = useStore();
  // live: once per result — the bank confirmed (or not); pull the new balance / library / order
  useEffect(() => {
    if (API.mock) return;
    if (ok && kind === 'order') clearCart();
    sync();
  }, [ok, kind, sync, clearCart]);
  const order = orders.find((o) => o.id === orderId);
  const hasDigital = !!order?.items.some((i) => i.format !== 'print');
  const hasPrint = !!order?.items.some((i) => i.format === 'print');
  const close = () => (navigation.canGoBack() ? navigation.goBack() : navigation.navigate('Tabs', { screen: 'Home' }));

  return (
    <SafeAreaView style={s.screen}>
      <View style={{ flex: 1, padding: 24, alignItems: 'center', justifyContent: 'center', gap: 12 }}>
        <View style={{ width: 96, height: 96, borderRadius: 48, backgroundColor: ok ? colors.okTint : colors.redTint, alignItems: 'center', justifyContent: 'center' }}>
          <Icon name={ok ? 'check' : 'x'} size={48} color={ok ? colors.ok : colors.red} stroke={2.4} />
        </View>
        <T w="extrabold" size={22}>{ok ? 'پرداخت موفق بود' : 'پرداخت انجام نشد'}</T>
        <T color={colors.text2} style={{ textAlign: 'center', lineHeight: 26 }}>
          {ok
            ? kind === 'wallet'
              ? `${price(amount)} تومان به کیف پول شما اضافه شد. موجودی فعلی: ${price(wallet)} تومان`
              : hasPrint && hasDigital ? 'کتاب‌های دیجیتال در کتابخانه شما هستند و کتاب‌های چاپی به‌زودی ارسال می‌شوند.'
                : hasPrint ? 'سفارش ثبت شد و کتاب‌ها به‌زودی ارسال می‌شوند.' : 'کتاب‌ها به کتابخانه شما اضافه شدند.'
            : `مبلغی از حساب شما کم نشد. اگر کم شده باشد، تا ۷۲ ساعت به حساب برمی‌گردد.${kind === 'wallet' ? ' موجودی کیف پول تغییری نکرد.' : ' سبد خرید شما دست‌نخورده باقی مانده است.'}`}
        </T>
        <Card style={{ alignSelf: 'stretch', gap: 10, marginTop: 8 }}>
          <View style={[s.row, { justifyContent: 'space-between' }]}><T color={colors.text2}>مبلغ</T><T w="bold">{price(amount)} تومان</T></View>
          {orderId ? <View style={[s.row, { justifyContent: 'space-between' }]}><T color={colors.text2}>شماره سفارش</T><T w="bold">{orderId}</T></View> : null}
          {ok && ref ? <View style={[s.row, { justifyContent: 'space-between' }]}><T color={colors.text2}>کد پیگیری</T><T w="bold">{ref === 'WALLET' ? 'کیف پول' : fa(ref)}</T></View> : null}
        </Card>
      </View>
      <View style={{ padding: 16, gap: 10 }}>
        {ok && kind === 'order' ? (
          <>
            {hasDigital ? <Button title="رفتن به کتابخانه" icon="library" onPress={() => navigation.navigate('Tabs', { screen: 'Library' })} /> : null}
            <Button title="جزئیات سفارش" variant={hasDigital ? 'outline' : 'primary'} onPress={() => navigation.replace('OrderDetail', { id: orderId! })} />
          </>
        ) : ok ? (
          <Button title="بازگشت به کیف پول" onPress={close} />
        ) : (
          <>
            <Button title="تلاش دوباره" icon="card" onPress={close} />
            {kind === 'order' ? <Button title="بازگشت به سبد خرید" variant="outline" onPress={() => navigation.navigate('Tabs', { screen: 'Cart' })} /> : null}
          </>
        )}
      </View>
    </SafeAreaView>
  );
}
