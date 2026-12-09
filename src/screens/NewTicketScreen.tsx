import React, { useState } from 'react';
import { Image, KeyboardAvoidingView, Platform, Pressable, ScrollView, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, fa } from '../theme';
import { Button, Chip, Empty, Field, Icon, IconButton, Input, s, T, TopBar, useToast } from '../components/ui';
import { useStore } from '../state/store';
import { api, ApiError, PickedFile, TicketCategory } from '../api';
import { TICKET_CATEGORIES } from '../data/tickets';
import { fileSize, MAX_ATTACHMENT_MB, pickAttachment } from '../components/attachment';
import type { ScreenProps } from '../navigation';

/** The picked file before sending: a thumbnail for images, an icon for PDFs; × removes it. */
export function PickedFileRow({ file, onRemove, disabled }: { file: PickedFile; onRemove: () => void; disabled?: boolean }) {
  const image = file.mime.startsWith('image/');
  return (
    <View style={[s.row, { gap: 10, padding: 8, borderRadius: 14, backgroundColor: colors.soft }]}>
      {image ? (
        <Image source={{ uri: file.uri }} style={{ width: 48, height: 48, borderRadius: 10, backgroundColor: colors.soft2 }} accessibilityIgnoresInvertColors />
      ) : (
        <View style={{ width: 48, height: 48, borderRadius: 10, backgroundColor: colors.card, alignItems: 'center', justifyContent: 'center' }}><Icon name="file" size={24} color={colors.red} /></View>
      )}
      <View style={{ flex: 1 }}>
        <T w="medium" size={13.5} numberOfLines={1}>{file.name}</T>
        <T size={12} color={colors.text2}>{image ? 'تصویر' : 'PDF'}{file.size ? ` · ${fileSize(file.size)}` : ''}</T>
      </View>
      <IconButton name="x" label="حذف فایل پیوست" onPress={onRemove} disabled={disabled} size={38} iconSize={18} duo={false} />
    </View>
  );
}

export default function NewTicketScreen({ navigation, route }: ScreenProps<'NewTicket'>) {
  const { loggedIn, orders, refreshTickets } = useStore();
  const toast = useToast();
  const p = route.params ?? {};
  const [category, setCategory] = useState<TicketCategory>(p.category ?? (p.order ? 'order' : 'other'));
  const [order, setOrder] = useState<string | null>(p.order ?? null);
  const [subject, setSubject] = useState('');
  const [body, setBody] = useState('');
  const [file, setFile] = useState<PickedFile | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [tried, setTried] = useState(false);

  if (!loggedIn) {
    return (
      <SafeAreaView style={s.screen}>
        <TopBar title="تیکت جدید" onBack={() => navigation.goBack()} />
        <Empty icon="chat" title="برای ارسال تیکت وارد شوید" action="ورود یا ثبت‌نام" onAction={() => navigation.navigate('Login', { next: 'Tickets' })} />
      </SafeAreaView>
    );
  }

  const cat = TICKET_CATEGORIES.find((c) => c.key === category);
  const showOrders = (category === 'order' || category === 'payment') && orders.length > 0;
  const recentOrders = orders.slice(0, 6);
  const errors = {
    subject: subject.trim().length < 3 ? 'موضوع را در چند کلمه بنویسید.' : null,
    body: body.trim().length < 10 ? 'مشکل را کامل‌تر توضیح دهید (دست‌کم ۱۰ حرف).' : null,
  };

  const attach = async () => {
    const r = await pickAttachment();
    if (!r) return;
    if ('error' in r) { setError(r.error); return; }
    setError(null);
    setFile(r.file);
  };

  const send = async () => {
    setTried(true);
    if (errors.subject || errors.body) return;
    setError(null);
    setBusy(true);
    try {
      const t = await api.openTicket({ subject, body, category, order: showOrders ? order : null, bookId: p.bookId ?? null, file });
      refreshTickets();
      toast(`تیکت ${fa(`#${t.id}`)} ثبت شد`, 'check');
      navigation.replace('Ticket', { id: t.id });
    } catch (e) {
      setError(e instanceof ApiError ? e.message : 'ارسال تیکت انجام نشد. دوباره تلاش کنید.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <SafeAreaView style={s.screen}>
      <TopBar title="تیکت جدید" onBack={() => navigation.goBack()} />
      <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} style={{ flex: 1 }}>
        <ScrollView keyboardShouldPersistTaps="handled" contentContainerStyle={{ padding: 16, gap: 18, paddingBottom: 32 }}>
          <View style={{ gap: 10 }}>
            <T w="bold" size={13.5}>موضوع مشکل</T>
            <View style={[s.row, { flexWrap: 'wrap', gap: 8 }]}>
              {TICKET_CATEGORIES.map((c) => (
                <Chip key={c.key} label={c.label} icon={c.icon} active={category === c.key} onPress={() => setCategory(c.key)} />
              ))}
            </View>
            {cat ? <T size={12} color={colors.text2}>{cat.hint}</T> : null}
          </View>

          {showOrders ? (
            <View style={{ gap: 10 }}>
              <T w="bold" size={13.5}>سفارش مرتبط <T size={12} color={colors.text2}>(اختیاری)</T></T>
              <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ gap: 8 }}>
                <Chip label="بدون سفارش" active={!order} onPress={() => setOrder(null)} />
                {recentOrders.map((o) => <Chip key={o.id} label={fa(o.id)} active={order === o.id} onPress={() => setOrder(o.id)} />)}
              </ScrollView>
            </View>
          ) : null}

          <Field label="عنوان" error={tried ? errors.subject : null}>
            <Input value={subject} onChangeText={setSubject} placeholder="مثلاً کتاب در کتابخانه نیست" maxLength={150}
              accessibilityLabel="عنوان تیکت" editable={!busy} returnKeyType="next" />
          </Field>

          <View style={{ gap: 6 }}>
            <T w="bold" size={13.5}>متن پیام</T>
            <View style={{ borderWidth: tried && errors.body ? 1.5 : 1, borderColor: tried && errors.body ? colors.red : colors.borderStrong, borderRadius: 12, paddingHorizontal: 14, backgroundColor: colors.card }}>
              <Input value={body} onChangeText={setBody} multiline numberOfLines={6} maxLength={5000} editable={!busy} accessibilityLabel="متن تیکت"
                placeholder="مشکل را با جزئیات بنویسید: چه کاری کردید و چه پیامی دیدید. تصویر صفحه هم کمک می‌کند."
                style={{ minHeight: 150, textAlignVertical: 'top' }} />
            </View>
            {tried && errors.body ? <T size={12} color={colors.red}>{errors.body}</T> : (
              <T size={12} color={colors.text2}>شماره سفارش، نام کتاب و مدل گوشی را اگر مرتبط است بنویسید.</T>
            )}
          </View>

          <View style={{ gap: 8 }}>
            <T w="bold" size={13.5}>پیوست <T size={12} color={colors.text2}>(اختیاری)</T></T>
            {file ? <PickedFileRow file={file} onRemove={() => setFile(null)} disabled={busy} /> : (
              <Pressable accessibilityRole="button" accessibilityLabel="افزودن تصویر یا PDF" onPress={attach} disabled={busy}
                style={({ pressed }) => [s.row, { gap: 12, padding: 14, borderRadius: 14, borderWidth: 1, borderStyle: 'dashed', borderColor: colors.borderStrong, backgroundColor: pressed ? colors.soft : 'transparent' }]}>
                <Icon name="clip" size={22} color={colors.text2} />
                <View style={{ flex: 1 }}>
                  <T w="medium" size={14}>افزودن تصویر یا PDF</T>
                  <T size={12} color={colors.text2}>اسکرین‌شات خطا یا رسید پرداخت، حداکثر {fa(MAX_ATTACHMENT_MB)} مگابایت</T>
                </View>
              </Pressable>
            )}
          </View>

          {error ? (
            <View style={[s.row, { gap: 8, padding: 10, borderRadius: 10, backgroundColor: colors.redTint }]} accessibilityRole="alert">
              <Icon name="x" size={16} color={colors.red} />
              <T size={12.5} color={colors.red} style={{ flex: 1 }}>{error}</T>
            </View>
          ) : null}

          <Button title="ارسال تیکت" icon="send" loading={busy} onPress={send} />
          <T size={12} color={colors.text2} style={{ textAlign: 'center' }}>پاسخ پشتیبانی را در «تیکت‌های پشتیبانی» و اعلان‌ها می‌بینید.</T>
        </ScrollView>
      </KeyboardAvoidingView>
    </SafeAreaView>
  );
}
