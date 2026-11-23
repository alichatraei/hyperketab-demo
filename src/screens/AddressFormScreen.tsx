import React, { useMemo, useRef, useState } from 'react';
import { KeyboardAvoidingView, Platform, Pressable, ScrollView, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, en, fa } from '../theme';
import { Button, Chip, Empty, Field, Icon, Input, s, Sheet, T, TopBar, useToast } from '../components/ui';
import type { InputRef } from '../components/ui';
import { useStore } from '../state/store';
import { isPhone } from '../api';
import type { ScreenProps } from '../navigation';

const TITLES = ['خانه', 'محل کار', 'سایر'] as const;
type TitleKind = (typeof TITLES)[number];

const PROVINCES = [
  'تهران', 'البرز', 'اصفهان', 'فارس', 'خراسان رضوی', 'آذربایجان شرقی', 'آذربایجان غربی', 'اردبیل', 'ایلام', 'بوشهر',
  'چهارمحال و بختیاری', 'خراسان جنوبی', 'خراسان شمالی', 'خوزستان', 'زنجان', 'سمنان', 'سیستان و بلوچستان', 'قزوین', 'قم',
  'کردستان', 'کرمان', 'کرمانشاه', 'کهگیلویه و بویراحمد', 'گلستان', 'گیلان', 'لرستان', 'مازندران', 'مرکزی', 'هرمزگان', 'همدان', 'یزد',
];

const digits = (t: string, max: number) => en(t).replace(/\D/g, '').slice(0, max);

type Errors = Partial<Record<'title' | 'province' | 'city' | 'line' | 'plaque' | 'postal' | 'receiver' | 'phone', string>>;

export default function AddressFormScreen({ navigation, route }: ScreenProps<'AddressForm'>) {
  const id = route.params?.id;
  const { addresses, saveAddress, setDefaultAddress, user } = useStore();
  const toast = useToast();
  const editing = id ? addresses.find((a) => a.id === id) : undefined;

  const initKind: TitleKind = editing ? ((TITLES as readonly string[]).includes(editing.title) ? (editing.title as TitleKind) : 'سایر') : 'خانه';
  const [kind, setKind] = useState<TitleKind>(initKind);
  const [customTitle, setCustomTitle] = useState(editing && initKind === 'سایر' && editing.title !== 'سایر' ? editing.title : '');
  const [province, setProvince] = useState(editing?.province ?? '');
  const [city, setCity] = useState(editing?.city ?? '');
  const [line, setLine] = useState(editing?.line ?? '');
  const [plaque, setPlaque] = useState(editing ? en(editing.plaque) : '');
  const [unit, setUnit] = useState(editing ? en(editing.unit) : '');
  const [postal, setPostal] = useState(editing ? digits(editing.postal, 10) : '');
  const [receiver, setReceiver] = useState(editing?.receiver ?? user?.name ?? '');
  const [phone, setPhone] = useState(editing ? digits(editing.phone, 11) : digits(user?.phone ?? '', 11));
  const [submitted, setSubmitted] = useState(false);
  const [provOpen, setProvOpen] = useState(false);

  const lineRef = useRef<InputRef>(null);
  const plaqueRef = useRef<InputRef>(null);
  const unitRef = useRef<InputRef>(null);
  const postalRef = useRef<InputRef>(null);
  const receiverRef = useRef<InputRef>(null);
  const phoneRef = useRef<InputRef>(null);

  const errors = useMemo<Errors>(() => {
    const e: Errors = {};
    if (kind === 'سایر' && customTitle.trim().length > 0 && customTitle.trim().length < 2) e.title = 'عنوان آدرس دست‌کم ۲ حرف است.';
    if (!province.trim()) e.province = 'استان را انتخاب کنید.';
    if (city.trim().length < 2) e.city = 'نام شهر را وارد کنید.';
    if (line.trim().length < 10) e.line = 'نشانی کامل را بنویسید (خیابان، کوچه، …).';
    if (!plaque.trim()) e.plaque = 'پلاک را وارد کنید.';
    if (postal.length !== 10) e.postal = 'کد پستی ۱۰ رقمی است.';
    if (receiver.trim().length < 2) e.receiver = 'نام گیرنده را وارد کنید.';
    if (!isPhone(phone)) e.phone = 'شماره موبایل معتبر نیست. مثال: ۰۹۱۲۳۴۵۶۷۸۹';
    return e;
  }, [kind, customTitle, province, city, line, plaque, postal, receiver, phone]);

  if (id && !editing) {
    return (
      <SafeAreaView style={s.screen}>
        <TopBar title="ویرایش آدرس" onBack={() => navigation.goBack()} />
        <Empty icon="pin" title="آدرس پیدا نشد" sub="ممکن است این آدرس حذف شده باشد." action="بازگشت به آدرس‌ها" onAction={() => navigation.goBack()} />
      </SafeAreaView>
    );
  }

  const err = (k: keyof Errors) => (submitted ? errors[k] : null);

  const save = () => {
    setSubmitted(true);
    if (Object.keys(errors).length) {
      toast('لطفاً خطاهای فرم را برطرف کنید', 'x');
      return;
    }
    const first = addresses.length === 0;
    const title = kind === 'سایر' ? customTitle.trim() || 'سایر' : kind;
    const addr = saveAddress({
      id: editing?.id, title, province: province.trim(), city: city.trim(), line: line.trim().replace(/\s+/g, ' '),
      plaque: plaque.trim(), unit: unit.trim(), postal, receiver: receiver.trim(), phone,
    });
    if (first) setDefaultAddress(addr.id);
    toast(editing ? 'آدرس ویرایش شد' : 'آدرس جدید ذخیره شد', 'check');
    navigation.goBack();
  };

  return (
    <SafeAreaView style={s.screen}>
      <TopBar title={editing ? 'ویرایش آدرس' : 'آدرس جدید'} onBack={() => navigation.goBack()} />
      <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} style={{ flex: 1 }}>
        <ScrollView keyboardShouldPersistTaps="handled" contentContainerStyle={{ padding: 16, gap: 16, paddingBottom: 32 }}>
          <View style={{ gap: 8 }}>
            <T w="bold" size={13.5}>عنوان آدرس</T>
            <View style={[s.row, { gap: 8, flexWrap: 'wrap' }]}>
              {TITLES.map((t) => (
                <Chip key={t} label={t} icon={t === 'خانه' ? 'home' : t === 'محل کار' ? 'bag' : 'pin'} active={kind === t} onPress={() => setKind(t)} />
              ))}
            </View>
            {kind === 'سایر' ? (
              <Field error={err('title')}>
                <Input value={customTitle} onChangeText={setCustomTitle} placeholder="مثلاً خانه مادربزرگ" maxLength={30} accessibilityLabel="عنوان دلخواه آدرس" />
              </Field>
            ) : null}
          </View>

          <View style={{ gap: 6 }}>
            <T w="bold" size={13.5}>استان</T>
            <Pressable accessibilityRole="button" accessibilityLabel={province ? `استان: ${province}` : 'انتخاب استان'} onPress={() => setProvOpen(true)}
              style={[s.row, { minHeight: 52, borderWidth: err('province') ? 1.5 : 1, borderColor: err('province') ? colors.red : colors.borderStrong, borderRadius: 12, paddingHorizontal: 14, gap: 8, backgroundColor: colors.card }]}>
              <T w="medium" size={15.5} color={province ? colors.ink : colors.muted} style={{ flex: 1 }}>{province || 'انتخاب استان'}</T>
              <Icon name="cd" size={18} color={colors.text2} />
            </Pressable>
            {err('province') ? <T size={12} color={colors.red}>{err('province')}</T> : null}
          </View>

          <Field label="شهر" error={err('city')}>
            <Input value={city} onChangeText={setCity} placeholder="مثلاً تهران" accessibilityLabel="شهر" returnKeyType="next" onSubmitEditing={() => lineRef.current?.focus()} />
          </Field>

          <Field label="نشانی" error={err('line')}>
            <Input ref={lineRef} value={line} onChangeText={setLine} placeholder="خیابان، کوچه، ساختمان…" multiline numberOfLines={3} accessibilityLabel="نشانی کامل"
              style={{ minHeight: 84, textAlignVertical: 'top' }} />
          </Field>

          <View style={[s.row, { gap: 12, alignItems: 'flex-start' }]}>
            <View style={{ flex: 1 }}>
              <Field label="پلاک" error={err('plaque')}>
                <Input ref={plaqueRef} value={fa(plaque)} onChangeText={(t) => setPlaque(en(t).slice(0, 10))} placeholder="۱۲" accessibilityLabel="پلاک" returnKeyType="next" onSubmitEditing={() => unitRef.current?.focus()} />
              </Field>
            </View>
            <View style={{ flex: 1 }}>
              <Field label="واحد (اختیاری)">
                <Input ref={unitRef} value={fa(unit)} onChangeText={(t) => setUnit(en(t).slice(0, 10))} placeholder="۴" accessibilityLabel="واحد" returnKeyType="next" onSubmitEditing={() => postalRef.current?.focus()} />
              </Field>
            </View>
          </View>

          <Field label="کد پستی" error={err('postal')} hint="۱۰ رقم، بدون خط تیره">
            <Input ref={postalRef} value={fa(postal)} onChangeText={(t) => setPostal(digits(t, 10))} placeholder="۱۴۳۵۹۱۳۴۱۱" keyboardType="number-pad" ltr maxLength={10}
              accessibilityLabel="کد پستی" textContentType="postalCode" autoComplete="postal-code" returnKeyType="next" onSubmitEditing={() => receiverRef.current?.focus()} />
          </Field>

          <Field label="نام گیرنده" error={err('receiver')}>
            <Input ref={receiverRef} value={receiver} onChangeText={setReceiver} placeholder="نام و نام خانوادگی" accessibilityLabel="نام گیرنده" autoComplete="name" textContentType="name"
              returnKeyType="next" onSubmitEditing={() => phoneRef.current?.focus()} />
          </Field>

          <Field label="موبایل گیرنده" error={err('phone')}>
            <Input ref={phoneRef} value={fa(phone)} onChangeText={(t) => setPhone(digits(t, 11))} placeholder="۰۹۱۲۳۴۵۶۷۸۹" keyboardType="phone-pad" ltr maxLength={11}
              accessibilityLabel="موبایل گیرنده" textContentType="telephoneNumber" autoComplete="tel" returnKeyType="done" onSubmitEditing={save} />
          </Field>

          <Button title={editing ? 'ذخیره تغییرات' : 'ثبت آدرس'} icon="check" onPress={save} style={{ marginTop: 4 }} />
        </ScrollView>
      </KeyboardAvoidingView>

      <Sheet visible={provOpen} onClose={() => setProvOpen(false)} title="انتخاب استان">
        <View>
          {PROVINCES.map((p, i) => {
            const on = p === province;
            return (
              <Pressable key={p} accessibilityRole="radio" accessibilityState={{ checked: on }} onPress={() => { setProvince(p); setProvOpen(false); }}
                style={({ pressed }) => [s.row, { minHeight: 50, borderTopWidth: i ? 1 : 0, borderTopColor: colors.border, opacity: pressed ? 0.6 : 1 }]}>
                <T w={on ? 'bold' : 'medium'} size={15} color={on ? colors.red : colors.ink} style={{ flex: 1 }}>{p}</T>
                {on ? <Icon name="check" size={18} color={colors.red} /> : null}
              </Pressable>
            );
          })}
        </View>
      </Sheet>
    </SafeAreaView>
  );
}
