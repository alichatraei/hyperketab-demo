import React, { useEffect, useState } from 'react';
import { KeyboardAvoidingView, Platform, ScrollView, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, en, faDate, price } from '../theme';
import { Button, Card, Chip, Empty, Field, Icon, Input, s, T, TopBar } from '../components/ui';
import { useStore } from '../state/store';
import { api, API, ApiError } from '../api';
import { openPayment } from '../api/pay';
import type { ScreenProps } from '../navigation';

const PRESETS = [50000, 100000, 200000, 500000];
const PRESET_LABEL: Record<number, string> = { 50000: '۵۰ هزار تومان', 100000: '۱۰۰ هزار تومان', 200000: '۲۰۰ هزار تومان', 500000: '۵۰۰ هزار تومان' };
const MIN = 10000;
const MAX = 50000000;

export default function WalletScreen({ navigation }: ScreenProps<'Wallet'>) {
  const { loggedIn, wallet, txns, sync } = useStore();
  const [preset, setPreset] = useState<number | null>(100000);
  const [custom, setCustom] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  // live: the balance is the website's TeraWallet — refresh it whenever the screen opens
  useEffect(() => { if (loggedIn) sync(); }, [loggedIn, sync]);

  if (!loggedIn) {
    return (
      <SafeAreaView style={s.screen}>
        <TopBar title="کیف پول" onBack={() => navigation.goBack()} />
        <Empty icon="wallet" title="وارد حساب نشده‌اید" sub="برای استفاده از کیف پول، ابتدا وارد حساب کاربری شوید." action="ورود یا ثبت‌نام" onAction={() => navigation.navigate('Login')} />
      </SafeAreaView>
    );
  }

  const amount = preset ?? (custom ? Number(custom) : 0);

  const pick = (v: number) => { setPreset(v); setCustom(''); setError(null); };
  const onCustom = (t: string) => {
    const d = en(t).replace(/\D/g, '').replace(/^0+/, '').slice(0, 9);
    setCustom(d);
    setPreset(null);
    setError(null);
  };
  const pay = async () => {
    if (!amount || amount < MIN) { setError(`حداقل مبلغ افزایش موجودی ${price(MIN)} تومان است.`); return; }
    if (amount > MAX) { setError(`حداکثر مبلغ هر بار افزایش موجودی ${price(MAX)} تومان است.`); return; }
    if (API.mock) { navigation.navigate('Gateway', { kind: 'wallet', amount }); return; }
    setBusy(true);
    try {
      const r = await api.topUp(amount);
      if (!r.paymentUrl) throw new ApiError('درگاه پرداخت در دسترس نیست.');
      await openPayment(r.paymentUrl);
    } catch (e) {
      setError(e instanceof ApiError ? e.message : 'اتصال به درگاه ممکن نشد. دوباره تلاش کنید.');
    } finally { setBusy(false); }
  };

  const sorted = [...txns].sort((a, b) => b.at - a.at);

  return (
    <SafeAreaView style={s.screen}>
      <TopBar title="کیف پول" onBack={() => navigation.goBack()} />
      <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} style={{ flex: 1 }}>
        <ScrollView keyboardShouldPersistTaps="handled" contentContainerStyle={{ padding: 16, gap: 16, paddingBottom: 32 }}>
          <View style={{ padding: 18, borderRadius: 16, backgroundColor: colors.red, gap: 10 }}>
            <View style={[s.row, { gap: 8 }]}>
              <Icon name="wallet" color="#fff" size={20} />
              <T w="bold" size={13} color="#fff">موجودی کیف پول هایپر</T>
            </View>
            <T w="extrabold" size={30} color="#fff" accessibilityLabel={`موجودی ${price(wallet)} تومان`}>
              {price(wallet)} <T size={13} color="#fff">تومان</T>
            </T>
            <T size={12} color="#fff" style={{ opacity: 0.85 }}>با موجودی کیف پول، خرید را بدون رفتن به درگاه بانکی و در یک لمس کامل کنید.</T>
          </View>

          <View style={{ gap: 10 }}>
            <T w="extrabold" size={16}>افزایش موجودی</T>
            <View style={[s.row, { flexWrap: 'wrap', gap: 8 }]}>
              {PRESETS.map((v) => (
                <Chip key={v} label={PRESET_LABEL[v]} active={preset === v} onPress={() => pick(v)} />
              ))}
            </View>
            <Field label="یا مبلغ دلخواه" error={error} hint={`حداقل ${price(MIN)} تومان`}>
              <Input value={custom ? price(Number(custom)) : ''} onChangeText={onCustom} placeholder="مبلغ به تومان" keyboardType="number-pad" ltr
                accessibilityLabel="مبلغ دلخواه به تومان" returnKeyType="done" onSubmitEditing={pay} />
              <T size={13} color={colors.text2}>تومان</T>
            </Field>
            <Button title={amount >= MIN ? `پرداخت ${price(amount)} تومان` : 'پرداخت'} icon="card" loading={busy} disabled={busy} onPress={pay} />
          </View>

          <View style={{ gap: 10 }}>
            <T w="extrabold" size={16}>تراکنش‌ها</T>
            {sorted.length ? (
              <Card style={{ paddingVertical: 4 }}>
                {sorted.map((t, i) => {
                  const credit = t.amount >= 0;
                  return (
                    <View key={t.id} accessible accessibilityLabel={`${t.title}، ${credit ? 'واریز' : 'برداشت'} ${price(Math.abs(t.amount))} تومان، ${faDate(t.at)}`}
                      style={[s.row, { gap: 12, paddingVertical: 12, borderTopWidth: i ? 1 : 0, borderTopColor: colors.border }]}>
                      <View style={{ width: 38, height: 38, borderRadius: 12, backgroundColor: credit ? colors.okTint : colors.redTint, alignItems: 'center', justifyContent: 'center' }}>
                        <Icon name={credit ? 'plus' : 'minus'} size={18} color={credit ? colors.ok : colors.red} />
                      </View>
                      <View style={{ flex: 1 }}>
                        <T w="medium" size={14} numberOfLines={1}>{t.title}</T>
                        <T size={12} color={colors.text2}>{faDate(t.at, true)}</T>
                      </View>
                      <T w="bold" size={14} color={credit ? colors.ok : colors.red}>
                        {credit ? '+' : '−'}{price(Math.abs(t.amount))} <T size={11} color={colors.text2}>تومان</T>
                      </T>
                    </View>
                  );
                })}
              </Card>
            ) : (
              <Card><Empty icon="clock" title="هنوز تراکنشی ندارید" sub="واریزها و خریدهای کیف پول اینجا نمایش داده می‌شوند." /></Card>
            )}
          </View>
        </ScrollView>
      </KeyboardAvoidingView>
    </SafeAreaView>
  );
}
