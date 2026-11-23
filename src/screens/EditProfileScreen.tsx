import React, { useMemo, useState } from 'react';
import { KeyboardAvoidingView, Platform, ScrollView, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, fa } from '../theme';
import { Button, Empty, Field, Icon, Input, s, T, TopBar, useToast } from '../components/ui';
import { useStore } from '../state/store';
import { isEmail } from '../api';
import type { ScreenProps } from '../navigation';

export default function EditProfileScreen({ navigation }: ScreenProps<'EditProfile'>) {
  const { user, updateUser } = useStore();
  const toast = useToast();
  const [name, setName] = useState(user?.name ?? '');
  const [email, setEmail] = useState(user?.email ?? '');
  const [submitted, setSubmitted] = useState(false);

  const errors = useMemo(() => {
    const e: { name?: string; email?: string } = {};
    if (name.trim().length < 2) e.name = 'نام و نام خانوادگی را دست‌کم با ۲ حرف وارد کنید.';
    const em = email.trim();
    if (em && !isEmail(em)) e.email = 'ایمیل معتبر نیست. مثال: name@example.com';
    else if (!em && !user?.phone) e.email = 'برای حسابی که با ایمیل ساخته شده، ایمیل لازم است.';
    return e;
  }, [name, email, user?.phone]);

  if (!user) {
    return (
      <SafeAreaView style={s.screen}>
        <TopBar title="ویرایش حساب" onBack={() => navigation.goBack()} />
        <Empty icon="user" title="وارد حساب نشده‌اید" sub="برای ویرایش اطلاعات، ابتدا وارد حساب کاربری شوید." action="ورود یا ثبت‌نام" onAction={() => navigation.navigate('Login')} />
      </SafeAreaView>
    );
  }

  const save = () => {
    setSubmitted(true);
    if (errors.name || errors.email) return;
    const em = email.trim().toLowerCase();
    updateUser({ name: name.trim().replace(/\s+/g, ' '), email: em || undefined });
    toast('اطلاعات حساب ذخیره شد', 'check');
    navigation.goBack();
  };

  const initial = name.trim()[0];
  const dirty = name.trim() !== (user.name ?? '').trim() || email.trim().toLowerCase() !== (user.email ?? '').toLowerCase();

  return (
    <SafeAreaView style={s.screen}>
      <TopBar title="ویرایش حساب" onBack={() => navigation.goBack()} />
      <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} style={{ flex: 1 }}>
        <ScrollView keyboardShouldPersistTaps="handled" contentContainerStyle={{ padding: 16, gap: 18 }}>
          <View style={{ alignItems: 'center', gap: 6, paddingVertical: 6 }}>
            <View style={{ width: 80, height: 80, borderRadius: 40, backgroundColor: colors.redTint, alignItems: 'center', justifyContent: 'center' }}>
              {initial ? <T w="extrabold" size={32} color={colors.red}>{initial}</T> : <Icon name="user" size={36} color={colors.red} />}
            </View>
            <T size={12} color={colors.text2}>شناسه کاربری: {fa(user.id)}</T>
          </View>

          <Field label="نام و نام خانوادگی" error={submitted ? errors.name : null}>
            <Input value={name} onChangeText={setName} placeholder="مثلاً کیان رضایی" autoComplete="name" textContentType="name"
              accessibilityLabel="نام و نام خانوادگی" returnKeyType="next" maxLength={60} />
          </Field>

          <Field label="ایمیل" error={submitted ? errors.email : null} hint="برای دریافت فاکتور و بازیابی رمز عبور">
            <Input value={email} onChangeText={setEmail} placeholder="name@example.com" ltr keyboardType="email-address" autoCapitalize="none"
              autoCorrect={false} autoComplete="email" textContentType="emailAddress" accessibilityLabel="ایمیل" returnKeyType="done" onSubmitEditing={save} />
          </Field>

          <Field label="شماره موبایل" hint={user.phone ? 'برای تغییر شماره موبایل با پشتیبانی تماس بگیرید.' : 'شماره موبایل ثبت نشده است.'}>
            <Icon name="lock" size={18} color={colors.muted} />
            <T w="medium" size={15.5} color={colors.text2} style={{ flex: 1, textAlign: 'left', writingDirection: 'ltr' }} accessibilityLabel="شماره موبایل (غیرقابل ویرایش)">
              {user.phone ? fa(user.phone) : '—'}
            </T>
          </Field>

          <Button title="ذخیره تغییرات" icon="check" onPress={save} disabled={!dirty} style={{ marginTop: 6 }} />
        </ScrollView>
      </KeyboardAvoidingView>
    </SafeAreaView>
  );
}
