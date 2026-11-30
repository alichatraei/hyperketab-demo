import React, { useEffect, useRef, useState } from 'react';
import { Pressable, ScrollView, TextInput, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, en, fa } from '../theme';
import { Button, Field, Icon, Input, InputRef, Logo, s, Segmented, Sheet, T, TopBar, useToast } from '../components/ui';
import { useStore } from '../state/store';
import { api, API, ApiError, isEmail, isPhone, Session } from '../api';
import type { RootStack, ScreenProps } from '../navigation';

const errMsg = (e: unknown) => (e instanceof ApiError ? e.message : 'خطایی رخ داد. دوباره تلاش کنید.');

/** After a successful sign-in, go back to where the user was heading (e.g. Checkout) or to the tabs. */
function useFinish(navigation: any, next?: keyof RootStack) {
  const { signIn } = useStore();
  const toast = useToast();
  return (sess: Session) => {
    signIn({ ...sess.user, token: sess.token });
    toast(sess.isNew ? 'حساب شما ساخته شد؛ خوش آمدید!' : 'خوش آمدید!', 'check');
    if (next) navigation.reset({ index: 1, routes: [{ name: 'Tabs', params: { screen: 'Cart' } }, { name: next }] });
    else navigation.reset({ index: 0, routes: [{ name: 'Tabs' }] });
  };
}

function Terms() {
  const [open, setOpen] = useState(false);
  return (
    <>
      <T size={12} color={colors.text2} style={{ textAlign: 'center' }}>ورود شما به معنای پذیرش <T size={12} w="bold" color={colors.red} onPress={() => setOpen(true)} accessibilityRole="link">قوانین و حریم خصوصی</T> هایپر کتاب است.</T>
      <Sheet visible={open} onClose={() => setOpen(false)} title="قوانین و حریم خصوصی" footer={<Button title="متوجه شدم" onPress={() => setOpen(false)} />}>
        {[
          'کتاب‌های دیجیتال فقط برای استفاده شخصی خریدار است و انتشار، کپی یا فروش دوباره آن مجاز نیست.',
          'هر نسخه دیجیتال با شناسه خریدار واترمارک می‌شود و حداکثر روی ۳ دستگاه قابل استفاده است.',
          'شماره موبایل و ایمیل شما فقط برای ورود، اطلاع‌رسانی سفارش و پشتیبانی استفاده می‌شود و در اختیار دیگران قرار نمی‌گیرد.',
          'کتاب چاپی آسیب‌دیده تا ۷ روز پس از تحویل قابل مرجوع کردن است.',
        ].map((t) => <View key={t} style={[s.row, { gap: 8, alignItems: 'flex-start' }]}><Icon name="check" size={16} color={colors.ok} /><T size={13.5} style={{ flex: 1, lineHeight: 26 }}>{t}</T></View>)}
      </Sheet>
    </>
  );
}

export function LoginScreen({ navigation, route }: ScreenProps<'Login'>) {
  const next = route.params?.next;
  const finish = useFinish(navigation, next);
  const [mode, setMode] = useState('شماره موبایل');
  const [phone, setPhone] = useState('');
  const [email, setEmail] = useState('');
  const [pass, setPass] = useState('');
  const [show, setShow] = useState(false);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<{ phone?: string; email?: string; pass?: string }>({});
  const passRef = useRef<InputRef>(null);

  const sendCode = async () => {
    const p = en(phone).replace(/\D/g, '');
    if (!isPhone(p)) { setErr({ phone: 'شماره موبایل ۱۱ رقمی و با ۰۹ شروع می‌شود.' }); return; }
    setBusy(true); setErr({});
    try {
      await api.sendOtp(p);
      navigation.navigate('Otp', { phone: p, next });
    } catch (e) { setErr({ phone: errMsg(e) }); } finally { setBusy(false); }
  };

  const login = async () => {
    const e: typeof err = {};
    if (!isEmail(email)) e.email = 'ایمیل معتبر نیست.';
    if (pass.length < 6) e.pass = 'رمز عبور دست‌کم ۶ کاراکتر است.';
    setErr(e);
    if (e.email || e.pass) return;
    setBusy(true);
    try { finish(await api.login(email, pass)); } catch (x) { setErr({ pass: errMsg(x) }); } finally { setBusy(false); }
  };

  return (
    <SafeAreaView style={s.screen}>
      <TopBar title="" onBack={navigation.canGoBack() ? () => navigation.goBack() : undefined} />
      <ScrollView keyboardShouldPersistTaps="handled" contentContainerStyle={{ padding: 24, paddingTop: 0, gap: 20, flexGrow: 1 }}>
        <View style={{ alignItems: 'center', gap: 6 }}>
          <Logo size={80} />
          <T w="extrabold" size={24}>ورود به هایپر <T w="extrabold" size={24} color={colors.red}>کتاب</T></T>
          <T color={colors.text2}>بخوان، بشنو، ورق بزن.</T>
        </View>
        <Segmented items={['شماره موبایل', 'ایمیل و رمز عبور']} value={mode} onChange={(m) => { setMode(m); setErr({}); }} />
        {mode === 'شماره موبایل' ? (
          <View style={{ gap: 10 }}>
            <Field label="شماره موبایل" error={err.phone} hint="یک کد ۵ رقمی برای ورود یا ثبت‌نام به این شماره پیامک می‌شود.">
              <Input accessibilityLabel="شماره موبایل" keyboardType="phone-pad" textContentType="telephoneNumber" autoComplete="tel" ltr maxLength={11}
                value={phone} onChangeText={(v) => { setPhone(v); setErr({}); }} onSubmitEditing={sendCode} returnKeyType="send" placeholder="09123456789" style={{ letterSpacing: 1 }} />
            </Field>
            <Button title="دریافت کد تایید" loading={busy} onPress={sendCode} style={{ marginTop: 8 }} />
          </View>
        ) : (
          <View style={{ gap: 12 }}>
            <Field label="ایمیل" error={err.email}>
              <Input accessibilityLabel="ایمیل" keyboardType="email-address" autoCapitalize="none" autoComplete="email" textContentType="emailAddress" ltr
                value={email} onChangeText={(v) => { setEmail(v); setErr({}); }} onSubmitEditing={() => passRef.current?.focus()} returnKeyType="next" placeholder="name@example.com" />
            </Field>
            <Field label="رمز عبور" error={err.pass}>
              <Input ref={passRef} accessibilityLabel="رمز عبور" secureTextEntry={!show} autoComplete="current-password" textContentType="password" ltr
                value={pass} onChangeText={(v) => { setPass(v); setErr({}); }} onSubmitEditing={login} returnKeyType="go" placeholder="••••••••" />
              <Pressable accessibilityRole="button" accessibilityLabel={show ? 'پنهان کردن رمز' : 'نمایش رمز'} onPress={() => setShow(!show)} style={{ padding: 6 }}><Icon name="eye" size={20} color={show ? colors.red : colors.text2} /></Pressable>
            </Field>
            <View style={[s.row, { justifyContent: 'flex-end' }]}>
              <Pressable accessibilityRole="link" onPress={() => navigation.navigate('Forgot')} hitSlop={8}><T w="medium" size={13} color={colors.red}>فراموشی رمز عبور</T></Pressable>
            </View>
            <Button title="ورود" loading={busy} onPress={login} />
            {API.mock ? (
              <T size={13} color={colors.text2} style={{ textAlign: 'center' }}>حساب ندارید؟ <T w="bold" size={13} color={colors.red} accessibilityRole="link" onPress={() => navigation.navigate('Register')}>ثبت‌نام با ایمیل</T></T>
            ) : (
              // live: new accounts are made by mobile number (verified by SMS); email is for existing site accounts
              <T size={13} color={colors.text2} style={{ textAlign: 'center' }}>حساب ندارید؟ با شماره موبایل وارد شوید؛ حساب شما خودکار ساخته می‌شود.</T>
            )}
          </View>
        )}
        <Button variant="outline" title="ادامه بدون ورود" onPress={() => (navigation.canGoBack() ? navigation.goBack() : navigation.navigate('Tabs'))} />
        <View style={{ flex: 1 }} />
        <Terms />
      </ScrollView>
    </SafeAreaView>
  );
}

export function OtpScreen({ navigation, route }: ScreenProps<'Otp'>) {
  const { phone, next } = route.params;
  const finish = useFinish(navigation, next);
  const toast = useToast();
  const [code, setCode] = useState('');
  const [left, setLeft] = useState(105);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<string | null>(null);
  const ref = useRef<InputRef>(null);
  useEffect(() => {
    if (!left) return;
    const t = setTimeout(() => setLeft((x) => Math.max(0, x - 1)), 1000);
    return () => clearTimeout(t);
  }, [left]);

  const verify = async (c = code) => {
    if (c.length !== 5 || busy) return;
    setBusy(true); setErr(null);
    try { finish(await api.verifyOtp(phone, c)); } catch (e) { setErr(errMsg(e)); setCode(''); ref.current?.focus(); } finally { setBusy(false); }
  };
  const resend = async () => {
    try { const r = await api.sendOtp(phone); setLeft(r.ttl); setCode(''); setErr(null); toast('کد تازه پیامک شد', 'chat'); } catch (e) { setErr(errMsg(e)); }
  };
  const mm = String(Math.floor(left / 60)).padStart(2, '0'), ss = String(left % 60).padStart(2, '0');

  return (
    <SafeAreaView style={s.screen}>
      <TopBar title="کد تایید" onBack={() => navigation.goBack()} />
      <View style={{ padding: 24, gap: 20 }}>
        <T w="extrabold" size={22}>کد ارسال‌شده را وارد کنید</T>
        <T color={colors.text2} style={{ lineHeight: 26 }}>کد ۵ رقمی به شماره <T w="bold">{fa(phone)}</T> پیامک شد. <T color={colors.red} w="bold" onPress={() => navigation.goBack()} accessibilityRole="link">ویرایش شماره</T></T>
        <Pressable accessibilityLabel="کادر کد تایید" onPress={() => ref.current?.focus()} style={{ flexDirection: 'row-reverse', justifyContent: 'center', gap: 10 }}>
          {[0, 1, 2, 3, 4].map((i) => (
            <View key={i} style={{ width: 54, height: 62, borderRadius: 12, alignItems: 'center', justifyContent: 'center', backgroundColor: colors.card, borderWidth: i === code.length ? 2 : 1.5, borderColor: err ? colors.red : i === code.length ? colors.red : code[i] ? colors.ink : colors.borderStrong }}>
              <T w="bold" size={24}>{code[i] ? fa(code[i]) : ''}</T>
            </View>
          ))}
        </Pressable>
        <TextInput ref={ref} value={code} autoFocus keyboardType="number-pad" textContentType="oneTimeCode" autoComplete="sms-otp" maxLength={5}
          onChangeText={(v) => { const c = en(v).replace(/\D/g, '').slice(0, 5); setCode(c); setErr(null); if (c.length === 5) verify(c); }}
          accessibilityLabel="کد تایید" style={{ position: 'absolute', opacity: 0, height: 1, width: 1 }} />
        {err ? <T color={colors.red} style={{ textAlign: 'center' }}>{err}</T> : null}
        <View style={[s.row, { justifyContent: 'center', gap: 8 }]}>
          <Icon name="clock" size={18} color={colors.text2} />
          {left ? <T color={colors.text2}>{`${fa(mm)}:${fa(ss)} تا امکان ارسال دوباره کد`}</T>
            : <T w="bold" color={colors.red} accessibilityRole="button" onPress={resend}>ارسال دوباره کد</T>}
        </View>
        <Button title="تایید و ورود" loading={busy} disabled={code.length !== 5} onPress={() => verify()} />
        {API.mock ? <T size={11.5} color={colors.muted} style={{ textAlign: 'center' }}>نسخه نمایشی: هر کد ۵ رقمی به جز ۰۰۰۰۰ پذیرفته می‌شود.</T> : null}
      </View>
    </SafeAreaView>
  );
}

export function RegisterScreen({ navigation }: ScreenProps<'Register'>) {
  const finish = useFinish(navigation);
  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [pass, setPass] = useState('');
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<{ name?: string; email?: string; pass?: string }>({});
  const submit = async () => {
    const e: typeof err = {};
    if (name.trim().length < 2) e.name = 'نام و نام خانوادگی را وارد کنید.';
    if (!isEmail(email)) e.email = 'ایمیل معتبر نیست.';
    if (pass.length < 6) e.pass = 'رمز عبور دست‌کم ۶ کاراکتر است.';
    setErr(e);
    if (Object.keys(e).length) return;
    setBusy(true);
    try { finish(await api.register(name, email, pass)); } catch (x) { setErr({ pass: errMsg(x) }); } finally { setBusy(false); }
  };
  const strength = pass.length >= 10 && /\d/.test(pass) && /[a-zA-Z]/.test(pass) ? 3 : pass.length >= 8 ? 2 : pass.length >= 6 ? 1 : 0;
  return (
    <SafeAreaView style={s.screen}>
      <TopBar title="ثبت‌نام با ایمیل" onBack={() => navigation.goBack()} />
      <ScrollView keyboardShouldPersistTaps="handled" contentContainerStyle={{ padding: 24, gap: 14 }}>
        <Field label="نام و نام خانوادگی" error={err.name}>
          <Input value={name} onChangeText={setName} autoComplete="name" textContentType="name" placeholder="مثلاً سارا محمدی" accessibilityLabel="نام و نام خانوادگی" />
        </Field>
        <Field label="ایمیل" error={err.email}>
          <Input value={email} onChangeText={setEmail} ltr keyboardType="email-address" autoCapitalize="none" autoComplete="email" placeholder="name@example.com" accessibilityLabel="ایمیل" />
        </Field>
        <Field label="رمز عبور" error={err.pass} hint="دست‌کم ۶ کاراکتر؛ ترکیب حرف و عدد امن‌تر است.">
          <Input value={pass} onChangeText={setPass} ltr secureTextEntry autoComplete="new-password" textContentType="newPassword" placeholder="••••••••" accessibilityLabel="رمز عبور" onSubmitEditing={submit} />
        </Field>
        <View style={[s.row, { gap: 4 }]}>
          {[1, 2, 3].map((i) => <View key={i} style={{ flex: 1, height: 4, borderRadius: 2, backgroundColor: strength >= i ? [colors.red, colors.gold, colors.ok][strength - 1] : colors.soft2 }} />)}
        </View>
        <Button title="ساخت حساب" loading={busy} onPress={submit} style={{ marginTop: 8 }} />
        <T size={13} color={colors.text2} style={{ textAlign: 'center' }}>حساب دارید؟ <T w="bold" size={13} color={colors.red} accessibilityRole="link" onPress={() => navigation.goBack()}>ورود</T></T>
        <Terms />
      </ScrollView>
    </SafeAreaView>
  );
}

export function ForgotScreen({ navigation }: ScreenProps<'Forgot'>) {
  const [email, setEmail] = useState('');
  const [busy, setBusy] = useState(false);
  const [sent, setSent] = useState(false);
  const [err, setErr] = useState<string | null>(null);
  const submit = async () => {
    setBusy(true); setErr(null);
    try { await api.forgotPassword(email); setSent(true); } catch (e) { setErr(errMsg(e)); } finally { setBusy(false); }
  };
  return (
    <SafeAreaView style={s.screen}>
      <TopBar title="بازیابی رمز عبور" onBack={() => navigation.goBack()} />
      <View style={{ padding: 24, gap: 16 }}>
        {sent ? (
          <View style={{ alignItems: 'center', gap: 12, paddingTop: 20 }}>
            <View style={{ width: 84, height: 84, borderRadius: 42, backgroundColor: colors.okTint, alignItems: 'center', justifyContent: 'center' }}><Icon name="check" size={40} color={colors.ok} /></View>
            <T w="extrabold" size={18}>ایمیل بازیابی ارسال شد</T>
            <T color={colors.text2} style={{ textAlign: 'center', lineHeight: 26 }}>اگر حسابی با {email.trim()} وجود داشته باشد، لینک تعیین رمز تازه تا چند دقیقه دیگر به آن می‌رسد. پوشه هرزنامه را هم بررسی کنید.</T>
            <Button title="بازگشت به ورود" onPress={() => navigation.goBack()} style={{ alignSelf: 'stretch', marginTop: 8 }} />
          </View>
        ) : (
          <>
            <T color={colors.text2} style={{ lineHeight: 26 }}>ایمیل حساب خود را وارد کنید تا لینک تعیین رمز تازه برایتان ارسال شود.</T>
            <Field label="ایمیل" error={err}>
              <Input value={email} onChangeText={(v) => { setEmail(v); setErr(null); }} ltr keyboardType="email-address" autoCapitalize="none" autoComplete="email" autoFocus placeholder="name@example.com" accessibilityLabel="ایمیل" onSubmitEditing={submit} />
            </Field>
            <Button title="ارسال لینک بازیابی" loading={busy} onPress={submit} />
          </>
        )}
      </View>
    </SafeAreaView>
  );
}
