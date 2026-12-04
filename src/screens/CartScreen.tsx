import React, { useState } from 'react';
import { Pressable, ScrollView, View } from 'react-native';
import { useNavigation } from '@react-navigation/native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, fa, price } from '../theme';
import { byId, formatOf } from '../data/books';
import { Button, Card, Cover, Empty, FormatBadge, Icon, IconButton, Input, Progress, s, T, useToast } from '../components/ui';
import { CartItem, useStore } from '../state/store';
import { offerStatus } from '../data/shipping';
import { api, ApiError } from '../api';
import { Appear } from '../components/motion';

function Row({ it }: { it: CartItem }) {
  const nav = useNavigation<any>();
  const { remove, setQty } = useStore();
  const b = byId(it.bookId), f = formatOf(b, it.format)!;
  return (
    <View style={[s.row, { gap: 12, paddingVertical: 12, borderTopWidth: 1, borderTopColor: colors.soft2 }]}>
      <Pressable accessibilityRole="link" accessibilityLabel={b.title} onPress={() => nav.navigate('Book', { id: b.id })}><Cover book={b} width={56} square={it.format === 'audio'} /></Pressable>
      <View style={{ flex: 1, gap: 4 }}>
        <T w="bold" size={14} numberOfLines={1}>{b.title}</T>
        <FormatBadge k={it.format} />
        <View style={[s.row, { gap: 6 }]}>
          <T w="extrabold" size={14}>{price(f.price * it.qty)} <T size={11} color={colors.text2}>تومان</T></T>
          {f.oldPrice ? <T size={11.5} color={colors.text2} style={{ textDecorationLine: 'line-through' }}>{price(f.oldPrice * it.qty)}</T> : null}
        </View>
      </View>
      {it.format === 'print' ? (
        <View style={[s.row, { backgroundColor: colors.card, borderRadius: 12, height: 40 }]}>
          <IconButton name="plus" label="افزایش تعداد" size={38} color={colors.red} disabled={it.qty >= 10} onPress={() => setQty(it.bookId, it.format, it.qty + 1)} />
          <T w="bold" style={{ minWidth: 20, textAlign: 'center' }}>{fa(it.qty)}</T>
          <IconButton name={it.qty > 1 ? 'minus' : 'trash'} label={it.qty > 1 ? 'کاهش تعداد' : 'حذف از سبد'} size={38} color={colors.text2} onPress={() => setQty(it.bookId, it.format, it.qty - 1)} />
        </View>
      ) : (
        <IconButton name="trash" label="حذف از سبد" color={colors.text2} onPress={() => remove(it.bookId, it.format)} />
      )}
    </View>
  );
}

export default function CartScreen() {
  const nav = useNavigation<any>();
  const toast = useToast();
  const { cart, totals, coupon, setCoupon, loggedIn, shippingRules } = useStore();
  const [code, setCode] = useState('');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<string | null>(null);
  const digital = cart.filter((c) => c.format !== 'print');
  const physical = cart.filter((c) => c.format === 'print');
  const offer = offerStatus(shippingRules, totals.physical, totals.physicalCount);

  const apply = async () => {
    setBusy(true); setErr(null);
    try {
      const lines = cart.map((c) => {
        const f = formatOf(byId(c.bookId), c.format);
        return { format: c.format, amount: (f?.price ?? 0) * c.qty, sale: !!f?.oldPrice };
      });
      const r = await api.validateCoupon(code, lines);
      setCoupon(r.coupon.code);
      setCode('');
      toast(`کد ${r.coupon.code} اعمال شد: ${price(r.off)} تومان تخفیف`, 'tag');
    } catch (e) {
      setErr(e instanceof ApiError ? e.message : 'خطایی رخ داد.');
    } finally { setBusy(false); }
  };

  const checkout = () => {
    if (!loggedIn) { toast('برای ادامه خرید وارد حساب خود شوید', 'user'); nav.navigate('Login', { next: 'Checkout' }); return; }
    nav.navigate('Checkout');
  };

  return (
    <SafeAreaView style={s.screen} edges={['top']}>
      <View style={{ paddingHorizontal: 16, paddingTop: 8, paddingBottom: 4 }}><T w="extrabold" size={26} accessibilityRole="header">سبد خرید {cart.length ? <T size={15} color={colors.text2}>{'  '}{fa(totals.items)} کتاب</T> : null}</T></View>
      {cart.length === 0 ? (
        <Empty icon="bag" title="سبد خرید خالی است" sub="کتاب‌های الکترونیک، صوتی و چاپی را از فروشگاه به سبد اضافه کنید." action="مشاهده کتاب‌ها" onAction={() => nav.navigate('Tabs', { screen: 'Home' })} />
      ) : (
        <>
          <ScrollView keyboardShouldPersistTaps="handled" contentContainerStyle={{ padding: 16, gap: 14, paddingBottom: 24 }}>
            {digital.length ? (
              <Card style={{ paddingBottom: 2 }}>
                <View style={[s.row, { gap: 10, paddingBottom: 12 }]}>
                  <Icon name="zap" size={20} color={colors.text2} />
                  <View><T w="bold">کتاب‌های دیجیتال</T><T size={11.5} color={colors.text2}>تحویل فوری در کتابخانه، بدون هزینه ارسال</T></View>
                </View>
                {digital.map((it, i) => <Appear key={it.bookId + it.format} delay={i * 50} from={8}><Row it={it} /></Appear>)}
              </Card>
            ) : null}
            {physical.length ? (
              <Card style={{ paddingBottom: 2 }}>
                <View style={[s.row, { gap: 10, paddingBottom: 12 }]}>
                  <Icon name="truck" size={20} color={colors.text2} />
                  <View><T w="bold">کتاب‌های چاپی</T><T size={11.5} color={colors.text2}>ارسال پستی · ۲ تا ۴ روز کاری</T></View>
                </View>
                <View style={{ backgroundColor: colors.card, borderRadius: 12, padding: 12, gap: 8, marginBottom: 12 }}>
                  <T w="medium" size={13} color={offer.unlocked ? colors.ok : colors.ink} style={{ lineHeight: 23 }}>{offer.available ? offer.message : 'هزینه چاپ، بسته‌بندی و ارسال در مرحله بعد محاسبه می‌شود.'}</T>
                  {offer.available ? <View style={s.row}><Progress value={offer.progress} color={offer.unlocked ? colors.ok : colors.ink} /></View> : null}
                </View>
                {physical.map((it, i) => <Appear key={it.bookId + it.format} delay={i * 50} from={8}><Row it={it} /></Appear>)}
              </Card>
            ) : null}

            {coupon ? (
              <View style={[s.row, { gap: 10, padding: 12, borderRadius: 12, backgroundColor: totals.couponError ? colors.printTint : colors.okTint }]}>
                <Icon name="tag" size={20} color={totals.couponError ? colors.print : colors.ok} />
                <View style={{ flex: 1 }}>
                  <T w="bold" color={totals.couponError ? colors.print : colors.ok}>کد {coupon}</T>
                  <T size={12} color={totals.couponError ? colors.print : colors.ok}>{totals.couponError ?? `${price(totals.couponOff)} تومان تخفیف اعمال شد`}</T>
                </View>
                <IconButton name="x" label="حذف کد تخفیف" color={colors.text2} onPress={() => setCoupon(null)} />
              </View>
            ) : (
              <View style={{ gap: 6 }}>
                <View style={[s.row, { gap: 8 }]}>
                  <View style={[s.row, { flex: 1, gap: 8, height: 50, paddingHorizontal: 14, borderRadius: 14, backgroundColor: colors.soft, borderWidth: err ? 1 : 0, borderColor: colors.red }]}>
                    <Icon name="tag" size={18} color={colors.text2} />
                    <Input accessibilityLabel="کد تخفیف" placeholder="کد تخفیف دارید؟" value={code} onChangeText={(v) => { setCode(v); setErr(null); }} autoCapitalize="characters" autoCorrect={false} onSubmitEditing={apply} returnKeyType="done" style={{ fontSize: 14 }} />
                  </View>
                  <Button variant="dark" title="اعمال" style={{ height: 50, minWidth: 84 }} loading={busy} disabled={!code.trim()} onPress={apply} />
                </View>
                {err ? <T size={12} color={colors.red}>{err}</T> : (
                  <Pressable accessibilityRole="link" onPress={() => nav.navigate('Coupons')}><T size={12} color={colors.text2}>کدهای تخفیف من <T w="bold" size={12} color={colors.red}>مشاهده</T></T></Pressable>
                )}
              </View>
            )}

            <Card style={{ gap: 12 }}>
              <View style={[s.row, { justifyContent: 'space-between' }]}><T color={colors.text2}>مبلغ کتاب‌ها ({fa(totals.items)})</T><T w="bold">{price(totals.subtotal)} تومان</T></View>
              {totals.discount ? <View style={[s.row, { justifyContent: 'space-between' }]}><T color={colors.red}>تخفیف کتاب‌ها</T><T w="bold" color={colors.red}>{price(totals.discount)} تومان</T></View> : null}
              {totals.couponOff ? <View style={[s.row, { justifyContent: 'space-between' }]}><T color={colors.red}>کد تخفیف</T><T w="bold" color={colors.red}>{price(totals.couponOff)} تومان</T></View> : null}
              <View style={{ height: 1, backgroundColor: colors.border }} />
              <View style={[s.row, { justifyContent: 'space-between' }]}><T w="bold" size={16}>جمع سبد خرید</T><T w="bold" size={16}>{price(totals.payable)} تومان</T></View>
              {totals.discount + totals.couponOff ? <T size={12} color={colors.ok} style={{ textAlign: 'left' }}>سود شما از این خرید: {price(totals.discount + totals.couponOff)} تومان</T> : null}
            </Card>
          </ScrollView>
          <View style={[s.row, { gap: 14, paddingHorizontal: 16, paddingVertical: 12, borderTopWidth: 1, borderTopColor: colors.border, backgroundColor: colors.card }]}>
            <View><T size={11.5} color={colors.text2}>مبلغ قابل پرداخت</T><T w="extrabold" size={18}>{price(totals.payable)} <T size={12} color={colors.text2}>تومان</T></T></View>
            <Button title="ادامه فرایند خرید" style={{ flex: 1 }} onPress={checkout} />
          </View>
        </>
      )}
    </SafeAreaView>
  );
}
