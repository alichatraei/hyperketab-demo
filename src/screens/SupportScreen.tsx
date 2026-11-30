import React, { useState } from 'react';
import { LayoutAnimation, Linking, Platform, Pressable, ScrollView, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import * as Clipboard from 'expo-clipboard';
import { colors, fa } from '../theme';
import { Button, Chip, Field, Group, Icon, Input, ListRow, s, Sheet, T, TopBar, useToast } from '../components/ui';
import { useStore } from '../state/store';
import { useAppConfig } from '../api/config';
import { api, ApiError } from '../api';
import type { ScreenProps } from '../navigation';

const TOPICS = ['مشکل در پرداخت', 'سفارش چاپی', 'کتاب الکترونیک', 'کتاب صوتی', 'حساب کاربری'];

export default function SupportScreen({ navigation }: ScreenProps<'Support'>) {
  const { user } = useStore();
  const toast = useToast();
  const [open, setOpen] = useState<number | null>(null);
  const [sheet, setSheet] = useState(false);
  const [subject, setSubject] = useState('');
  const [body, setBody] = useState('');
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const toggle = (i: number) => {
    if (Platform.OS !== 'web') LayoutAnimation.configureNext(LayoutAnimation.Presets.easeInEaseOut);
    setOpen((o) => (o === i ? null : i));
  };

  const openUrl = async (url: string, fallback: string, what: string) => {
    try {
      await Linking.openURL(url);
    } catch {
      try { await Clipboard.setStringAsync(fallback); toast(`${what} کپی شد`, 'copy'); } catch { toast(fallback); }
    }
  };
  // contacts and FAQ as set in the admin panel (demo: built-in); rows without a value are hidden
  const { support, faqOrDefault } = useAppConfig();
  const phone = support.phone, email = support.email;
  const call = () => phone && openUrl(`tel:${phone.replace(/[^\d+]/g, '')}`, phone, 'شماره پشتیبانی');
  const mail = () => email && openUrl(`mailto:${email}?subject=${encodeURIComponent('پشتیبانی هایپر کتاب')}`, email, 'ایمیل پشتیبانی');
  // full https links set in the admin panel (t.me/…, wa.me/…); anything else is not opened
  const safeLink = (u?: string | null) => (u && /^https:\/\/[^\s]+$/i.test(u) ? u : null);
  const telegram = safeLink(support.telegram), whatsapp = safeLink(support.whatsapp);
  const linkLabel = (u: string) => u.replace(/^https:\/\/(www\.)?/i, '');

  const closeSheet = () => { if (!loading) { setSheet(false); setError(null); } };
  const send = async () => {
    setError(null);
    setLoading(true);
    try {
      const r = await api.sendTicket(subject, body);
      setSheet(false);
      setSubject('');
      setBody('');
      toast(`تیکت شما با شماره ${fa(r.id)} ثبت شد`, 'check');
    } catch (e) {
      setError(e instanceof ApiError ? e.message : 'ارسال تیکت انجام نشد. دوباره تلاش کنید.');
    } finally {
      setLoading(false);
    }
  };

  const contact = user?.email || (user?.phone ? fa(user.phone) : '');

  return (
    <SafeAreaView style={s.screen}>
      <TopBar title="پشتیبانی" onBack={() => navigation.goBack()} />
      <ScrollView contentContainerStyle={{ padding: 16, gap: 16, paddingBottom: 32 }}>
        <View style={{ gap: 4 }}>
          <T w="extrabold" size={20}>چطور می‌توانیم کمک کنیم؟</T>
          <T size={13} color={colors.text2}>پاسخ پرسش‌های رایج را ببینید یا مستقیم با ما در تماس باشید.</T>
        </View>

        <Group>
          <ListRow first icon="edit" label="ارسال تیکت" sub="پاسخ در کمتر از ۲۴ ساعت" onPress={() => setSheet(true)} />
          {phone ? <ListRow icon="head" label="تماس با پشتیبانی" sub={fa(phone)} onPress={call} /> : null}
          {email ? <ListRow icon="chat" label="ایمیل" sub={email} onPress={mail} /> : null}
          {telegram ? <ListRow icon="chat" label="تلگرام" sub={linkLabel(telegram)} onPress={() => openUrl(telegram, telegram, 'لینک تلگرام')} /> : null}
          {whatsapp ? <ListRow icon="chat" label="واتس‌اپ" sub={linkLabel(whatsapp)} onPress={() => openUrl(whatsapp, whatsapp, 'لینک واتس‌اپ')} /> : null}
          {support.hours ? <ListRow icon="clock" label="ساعت پاسخ‌گویی" sub={support.hours} /> : null}
        </Group>

        <View style={{ gap: 10 }}>
          <T w="extrabold" size={16}>پرسش‌های رایج</T>
          <Group>
            {faqOrDefault.map(({ q, a }, i) => {
              const on = open === i;
              return (
                <View key={q} style={{ borderTopWidth: i ? 1 : 0, borderTopColor: colors.border }}>
                  <Pressable accessibilityRole="button" accessibilityState={{ expanded: on }} accessibilityLabel={q} onPress={() => toggle(i)}
                    style={({ pressed }) => [s.row, { gap: 10, minHeight: 56, paddingVertical: 10, opacity: pressed ? 0.7 : 1 }]}>
                    <T w={on ? 'bold' : 'medium'} size={14} style={{ flex: 1 }}>{q}</T>
                    <View style={{ transform: [{ rotate: on ? '180deg' : '0deg' }] }}>
                      <Icon name="cd" size={18} color={on ? colors.red : colors.text2} />
                    </View>
                  </Pressable>
                  {on ? <T size={13} color={colors.text2} style={{ lineHeight: 25, paddingBottom: 14 }}>{a}</T> : null}
                </View>
              );
            })}
          </Group>
        </View>

        <View style={[s.row, { gap: 10, padding: 14, borderRadius: 14, backgroundColor: colors.soft }]}>
          <Icon name="chat" size={22} color={colors.text2} />
          <T size={13} color={colors.text2} style={{ flex: 1 }}>جواب سؤالتان را پیدا نکردید؟</T>
          <Button small title="ارسال تیکت" icon="edit" onPress={() => setSheet(true)} />
        </View>
      </ScrollView>

      <Sheet visible={sheet} onClose={closeSheet} title="ارسال تیکت"
        footer={<Button title="ارسال تیکت" icon="check" loading={loading} onPress={send} />}>
        <View style={[s.row, { flexWrap: 'wrap', gap: 8 }]}>
          {TOPICS.map((t) => <Chip key={t} label={t} active={subject === t} onPress={() => setSubject(t)} />)}
        </View>
        <Field label="موضوع">
          <Input value={subject} onChangeText={setSubject} placeholder="مثلاً کتاب در کتابخانه نیست" maxLength={80} accessibilityLabel="موضوع تیکت" editable={!loading} />
        </Field>
        <Field label="متن پیام">
          <Input value={body} onChangeText={setBody} placeholder="مشکل را با جزئیات بنویسید؛ شماره سفارش را هم اگر دارید ذکر کنید." multiline numberOfLines={5}
            maxLength={1500} accessibilityLabel="متن تیکت" editable={!loading} style={{ minHeight: 120, textAlignVertical: 'top' }} />
        </Field>
        {error ? (
          <View style={[s.row, { gap: 8, padding: 10, borderRadius: 10, backgroundColor: colors.redTint }]} accessibilityRole="alert">
            <Icon name="x" size={16} color={colors.red} />
            <T size={12.5} color={colors.red} style={{ flex: 1 }}>{error}</T>
          </View>
        ) : null}
        {contact ? <T size={12} color={colors.text2}>پاسخ به {contact} و در بخش اعلان‌ها ارسال می‌شود.</T> : null}
      </Sheet>
    </SafeAreaView>
  );
}
