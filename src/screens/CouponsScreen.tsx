import React from 'react';
import { ScrollView, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import * as Clipboard from 'expo-clipboard';
import { colors, fa, faDate, price } from '../theme';
import { Button, Empty, Icon, IconButton, Pill, s, T, TopBar, useNow, useToast } from '../components/ui';
import { useStore } from '../state/store';
import { Coupon, COUPONS, FORMAT_LABEL } from '../data/books';
import type { ScreenProps } from '../navigation';

const conditions = (c: Coupon) => [
  c.format ? `فقط کتاب‌های ${FORMAT_LABEL[c.format]}` : 'برای همه کتاب‌ها',
  c.min ? `حداقل خرید ${price(c.min)} تومان` : null,
  c.max ? `سقف تخفیف ${price(c.max)} تومان` : null,
].filter(Boolean) as string[];

const value = (c: Coupon) => (c.percent ? `${fa(c.percent)}٪` : c.amount ? `${price(c.amount / 1000)} هزار` : '');

export default function CouponsScreen({ navigation }: ScreenProps<'Coupons'>) {
  const { coupon, setCoupon, totals } = useStore();
  const toast = useToast();
  const now = useNow();

  const copy = async (code: string) => {
    try {
      await Clipboard.setStringAsync(code);
      toast(`کد ${code} کپی شد`, 'copy');
    } catch {
      toast('کپی انجام نشد؛ کد را دستی یادداشت کنید', 'x');
    }
  };

  const apply = (c: Coupon) => {
    setCoupon(c.code);
    toast(totals.items ? `کد ${c.code} روی سبد خرید اعمال شد` : `کد ${c.code} ذخیره شد؛ سبد خرید هنوز خالی است`, 'tag');
    navigation.navigate('Tabs', { screen: 'Cart' });
  };

  const removeApplied = () => {
    setCoupon(null);
    toast('کد تخفیف از سبد خرید برداشته شد', 'x');
  };

  return (
    <SafeAreaView style={s.screen}>
      <TopBar title="کدهای تخفیف" onBack={() => navigation.goBack()} />
      {COUPONS.length === 0 ? (
        <Empty icon="tag" title="فعلاً کد تخفیفی ندارید" sub="کدهای تخفیف جشنواره‌ها و هدیه‌ها اینجا نمایش داده می‌شوند." />
      ) : (
        <ScrollView contentContainerStyle={{ padding: 16, gap: 14, paddingBottom: 32 }}>
          <T size={13} color={colors.text2} style={{ lineHeight: 24 }}>کد را کپی کنید و هنگام پرداخت وارد کنید، یا مستقیم روی سبد خرید اعمال کنید. در هر سفارش یک کد قابل استفاده است.</T>
          {COUPONS.map((c) => {
            const expired = c.expires < now;
            const applied = coupon === c.code;
            return (
              <View key={c.code} accessible={false}
                style={{ flexDirection: 'row', borderRadius: 16, borderWidth: applied ? 1.5 : 1, borderColor: applied ? colors.ok : colors.border, backgroundColor: colors.card, overflow: 'hidden', opacity: expired ? 0.6 : 1 }}>
                {/* stub */}
                <View style={{ width: 88, backgroundColor: expired ? colors.soft : colors.redTint, alignItems: 'center', justifyContent: 'center', paddingVertical: 16, gap: 2 }}>
                  <Icon name="tag" size={20} color={expired ? colors.muted : colors.red} />
                  <T w="extrabold" size={18} color={expired ? colors.muted : colors.red}>{value(c)}</T>
                  <T size={11} color={expired ? colors.muted : colors.red}>تخفیف</T>
                </View>
                {/* perforation */}
                <View style={{ width: 2, paddingVertical: 8, justifyContent: 'space-evenly', alignItems: 'center' }}>
                  {Array.from({ length: 9 }, (_, i) => <View key={i} style={{ width: 1.5, height: 7, borderRadius: 1, backgroundColor: colors.borderStrong }} />)}
                </View>
                {/* body */}
                <View style={{ flex: 1, padding: 14, gap: 8 }}>
                  <View style={[s.row, { justifyContent: 'space-between', gap: 8 }]}>
                    <T w="bold" size={14.5} style={{ flex: 1 }}>{c.title}</T>
                    {applied ? <Pill label="اعمال‌شده" tone="ok" /> : expired ? <Pill label="منقضی" tone="muted" /> : null}
                  </View>
                  <View style={[s.row, { gap: 8, backgroundColor: colors.soft, borderRadius: 10, paddingHorizontal: 10, minHeight: 44 }]}>
                    <T w="extrabold" size={16} style={{ flex: 1, letterSpacing: 1.5, textAlign: 'left', writingDirection: 'ltr' }} selectable accessibilityLabel={`کد ${c.code}`}>{c.code}</T>
                    <IconButton name="copy" label={`کپی کد ${c.code}`} size={38} onPress={() => copy(c.code)} />
                  </View>
                  <View style={{ gap: 2 }}>
                    {conditions(c).map((t) => (
                      <View key={t} style={[s.row, { gap: 6 }]}>
                        <Icon name="check" size={13} color={colors.text2} />
                        <T size={12} color={colors.text2}>{t}</T>
                      </View>
                    ))}
                    <View style={[s.row, { gap: 6 }]}>
                      <Icon name="clock" size={13} color={expired ? colors.red : colors.text2} />
                      <T size={12} color={expired ? colors.red : colors.text2}>{expired ? `منقضی شده در ${faDate(c.expires)}` : `اعتبار تا ${faDate(c.expires)}`}</T>
                    </View>
                  </View>
                  {applied ? (
                    <View style={[s.row, { gap: 8 }]}>
                      <Button small variant="soft" icon="bag" title="رفتن به سبد" style={{ flex: 1 }} onPress={() => navigation.navigate('Tabs', { screen: 'Cart' })} />
                      <Button small variant="outline" title="برداشتن کد" onPress={removeApplied} />
                    </View>
                  ) : (
                    <Button small variant={expired ? 'outline' : 'dark'} icon="bag" title={expired ? 'منقضی شده' : 'اعمال در سبد'} disabled={expired} onPress={() => apply(c)} />
                  )}
                </View>
              </View>
            );
          })}
        </ScrollView>
      )}
    </SafeAreaView>
  );
}
