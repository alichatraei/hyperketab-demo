import React, { useCallback, useEffect, useRef, useState } from 'react';
import { ActivityIndicator, AppState, Image, KeyboardAvoidingView, Linking, Platform, Pressable, ScrollView, ScrollViewInstance, View } from 'react-native';
import { useFocusEffect } from '@react-navigation/native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, fa } from '../theme';
import { Confirm, Empty, Icon, IconButton, Input, Pill, s, T, TopBar, useToast } from '../components/ui';
import { useStore } from '../state/store';
import { api, API, ApiError, PickedFile, Ticket, TicketMessage } from '../api';
import { onMockTicketsChange } from '../api/mockTickets';
import { categoryLabel, TICKET_STATUS } from '../data/tickets';
import { fileSize, pickAttachment } from '../components/attachment';
import { PickedFileRow } from './NewTicketScreen';
import type { ScreenProps } from '../navigation';

const POLL_MS = 15000;
const DAY = 86400000;

const time = (ts: number) => new Date(ts).toLocaleTimeString('fa-IR', { hour: '2-digit', minute: '2-digit' });
function dayLabel(ts: number) {
  const start = new Date(); start.setHours(0, 0, 0, 0);
  if (ts >= start.getTime()) return 'امروز';
  if (ts >= start.getTime() - DAY) return 'دیروز';
  return new Date(ts).toLocaleDateString('fa-IR', { weekday: 'long', day: 'numeric', month: 'long' });
}

/** A signed link (live) or a local file (demo): the browser shows images and PDFs; the phone hands them to its viewer. */
function openFile(url: string) {
  if (Platform.OS === 'web' && typeof window !== 'undefined') { window.open(url, '_blank', 'noopener'); return; }
  Linking.openURL(url).catch(() => {});
}

function Bubble({ m }: { m: TicketMessage }) {
  const mine = m.from === 'customer';
  const a = m.attachment;
  return (
    <View style={{ alignSelf: mine ? 'flex-end' : 'flex-start', maxWidth: '86%', gap: 3 }}>
      <View style={{ backgroundColor: mine ? colors.red : colors.soft, borderRadius: 18, [mine ? 'borderBottomLeftRadius' : 'borderBottomRightRadius']: 6, paddingHorizontal: 14, paddingVertical: 10, gap: 6 }}>
        {!mine ? (
          <View style={[s.row, { gap: 6 }]}>
            <Icon name="head" size={14} color={colors.red} />
            <T w="bold" size={12} color={colors.red}>پشتیبانی هایپر کتاب</T>
          </View>
        ) : null}
        {m.body ? <T size={14.5} color={mine ? '#fff' : colors.ink} style={{ lineHeight: 26 }} selectable>{m.body}</T> : null}
        {a ? (
          a.image ? (
            <Pressable accessibilityRole="imagebutton" accessibilityLabel={`تصویر پیوست ${a.name}، باز کردن`} onPress={() => openFile(a.url)}>
              <Image source={{ uri: a.url }} resizeMode="cover" accessibilityIgnoresInvertColors
                style={{ width: 220, height: 180, maxWidth: '100%', borderRadius: 12, backgroundColor: mine ? 'rgba(255,255,255,0.18)' : colors.soft2 }} />
            </Pressable>
          ) : (
            <Pressable accessibilityRole="link" accessibilityLabel={`فایل پیوست ${a.name}، باز کردن`} onPress={() => openFile(a.url)}
              style={({ pressed }) => [s.row, { gap: 8, padding: 8, borderRadius: 12, backgroundColor: mine ? 'rgba(255,255,255,0.16)' : colors.card, opacity: pressed ? 0.8 : 1 }]}>
              <Icon name="file" size={22} color={mine ? '#fff' : colors.red} />
              <View style={{ flexShrink: 1 }}>
                <T w="medium" size={13} color={mine ? '#fff' : colors.ink} numberOfLines={1}>{a.name}</T>
                {a.size ? <T size={11.5} color={mine ? 'rgba(255,255,255,0.8)' : colors.text2}>PDF · {fileSize(a.size)}</T> : null}
              </View>
            </Pressable>
          )
        ) : null}
      </View>
      <View style={[s.row, { gap: 4, alignSelf: mine ? 'flex-end' : 'flex-start', paddingHorizontal: 6 }]}>
        <T size={11} color={colors.muted}>{time(m.at)}</T>
        {mine && m.seen ? <><Icon name="check" size={12} color={colors.ok} /><T size={11} color={colors.muted}>دیده شد</T></> : null}
      </View>
    </View>
  );
}

export default function TicketScreen({ navigation, route }: ScreenProps<'Ticket'>) {
  const id = route.params.id;
  const { loggedIn, notifs, markRead, refreshTickets, ticketUnread } = useStore();
  const toast = useToast();
  const [ticket, setTicket] = useState<Ticket | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [text, setText] = useState('');
  const [file, setFile] = useState<PickedFile | null>(null);
  const [sending, setSending] = useState(false);
  const [sendError, setSendError] = useState<string | null>(null);
  const [askClose, setAskClose] = useState(false);
  const scroll = useRef<ScrollViewInstance>(null);
  const count = useRef(0);

  const load = useCallback(async () => {
    try {
      const t = await api.ticket(id);
      setTicket(t);
      setError(null);
      refreshTickets(); // the server counted support's replies as read
    } catch (e) {
      setError(e instanceof ApiError ? e.message : 'دریافت تیکت ممکن نشد.');
    }
  }, [id, refreshTickets]);

  // load on focus, then every 15 s while this screen is open and the app is in front; again when a reply arrives
  useFocusEffect(useCallback(() => {
    if (!loggedIn) return;
    load();
    const t = setInterval(() => { if (AppState.currentState === 'active') load(); }, POLL_MS);
    const off = API.mock ? onMockTicketsChange(load) : undefined;
    return () => { clearInterval(t); off?.(); };
  }, [load, loggedIn]));
  const seenUnread = useRef(ticketUnread);
  useEffect(() => {
    if (ticketUnread > seenUnread.current) load();
    seenUnread.current = ticketUnread;
  }, [ticketUnread, load]);

  // the bell's rows for this ticket are read now
  useEffect(() => {
    if (!ticket) return;
    for (const n of notifs) if (n.tid === ticket.id && !n.read) markRead(n.id);
  }, [ticket, notifs, markRead]);

  // keep the newest message in view when one is added
  const messages = ticket?.messages ?? [];
  useEffect(() => {
    if (messages.length !== count.current) {
      const first = count.current === 0;
      count.current = messages.length;
      setTimeout(() => scroll.current?.scrollToEnd({ animated: !first }), 60);
    }
  }, [messages.length]);

  const back = () => (navigation.canGoBack() ? navigation.goBack() : navigation.navigate('Tickets'));

  const attach = async () => {
    const r = await pickAttachment();
    if (!r) return;
    if ('error' in r) { setSendError(r.error); return; }
    setSendError(null);
    setFile(r.file);
  };

  const send = async () => {
    if (sending || (!text.trim() && !file)) return;
    setSending(true);
    setSendError(null);
    try {
      setTicket(await api.replyTicket(id, text, file));
      setText('');
      setFile(null);
    } catch (e) {
      setSendError(e instanceof ApiError ? e.message : 'پیام ارسال نشد. دوباره تلاش کنید.');
    } finally {
      setSending(false);
    }
  };

  const close = async () => {
    setAskClose(false);
    try {
      setTicket(await api.closeTicket(id));
      toast('تیکت بسته شد', 'check');
    } catch (e) {
      toast(e instanceof ApiError ? e.message : 'بستن تیکت انجام نشد.');
    }
  };

  if (!loggedIn) {
    return (
      <SafeAreaView style={s.screen}>
        <TopBar title="تیکت" onBack={back} />
        <Empty icon="chat" title="برای دیدن تیکت وارد شوید" action="ورود یا ثبت‌نام" onAction={() => navigation.navigate('Login', { next: 'Tickets' })} />
      </SafeAreaView>
    );
  }

  const st = ticket ? TICKET_STATUS[ticket.status] : null;
  const closed = ticket?.status === 'closed';
  const canSend = !!(text.trim() || file) && !sending;

  return (
    <SafeAreaView style={s.screen} edges={['top', 'bottom']}>
      <TopBar title={ticket ? `تیکت ${fa(`#${ticket.id}`)}` : 'تیکت'} onBack={back}
        right={ticket && !closed ? (
          <Pressable accessibilityRole="button" accessibilityLabel="بستن تیکت" onPress={() => setAskClose(true)} hitSlop={6}
            style={({ pressed }) => ({ minHeight: 44, justifyContent: 'center', paddingHorizontal: 10, opacity: pressed ? 0.6 : 1 })}>
            <T w="bold" size={13.5} color={colors.text2}>بستن تیکت</T>
          </Pressable>
        ) : null} />

      {!ticket ? (
        error ? (
          <Empty icon="chat" title="تیکت باز نشد" sub={error} action="تلاش دوباره" onAction={load} />
        ) : (
          <View style={{ flex: 1, alignItems: 'center', justifyContent: 'center' }}><ActivityIndicator color={colors.red} /></View>
        )
      ) : (
        <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} style={{ flex: 1 }}>
          <View style={{ paddingHorizontal: 16, paddingBottom: 10, gap: 6, borderBottomWidth: 1, borderBottomColor: colors.border }}>
            <T w="extrabold" size={16} numberOfLines={2}>{ticket.subject}</T>
            <View style={[s.row, { gap: 8, flexWrap: 'wrap' }]}>
              {st ? <Pill label={st.label} tone={st.tone} /> : null}
              <T size={12} color={colors.text2}>{categoryLabel(ticket.category)}</T>
              {ticket.order ? (
                <Pressable accessibilityRole="link" onPress={() => navigation.navigate('OrderDetail', { id: ticket.order! })} hitSlop={6}>
                  <T w="medium" size={12} color={colors.red}>سفارش {fa(ticket.order)}</T>
                </Pressable>
              ) : null}
              {ticket.book ? (
                <Pressable accessibilityRole="link" onPress={() => navigation.navigate('Book', { id: ticket.book!.id })} hitSlop={6}>
                  <T w="medium" size={12} color={colors.red} numberOfLines={1}>{ticket.book.title}</T>
                </Pressable>
              ) : null}
            </View>
          </View>

          <ScrollView ref={scroll} contentContainerStyle={{ padding: 16, gap: 12, flexGrow: 1 }} keyboardShouldPersistTaps="handled"
            accessibilityLabel="پیام‌های تیکت">
            {messages.map((m, i) => {
              const day = dayLabel(m.at);
              const newDay = i === 0 || dayLabel(messages[i - 1].at) !== day;
              return (
                <React.Fragment key={m.id}>
                  {newDay ? (
                    <View style={{ alignSelf: 'center', paddingHorizontal: 12, borderRadius: 99, backgroundColor: colors.soft }}>
                      <T w="medium" size={11.5} color={colors.text2} style={{ lineHeight: 24 }}>{day}</T>
                    </View>
                  ) : null}
                  <Bubble m={m} />
                </React.Fragment>
              );
            })}
            {ticket.status === 'open' ? (
              <View style={[s.row, { gap: 8, alignSelf: 'center', padding: 10, borderRadius: 12, backgroundColor: colors.soft }]}>
                <Icon name="clock" size={16} color={colors.text2} />
                <T size={12.5} color={colors.text2}>پیامتان رسید؛ پاسخ را همین‌جا و با اعلان می‌بینید.</T>
              </View>
            ) : ticket.status === 'waiting' ? (
              <View style={[s.row, { gap: 8, alignSelf: 'center', padding: 10, borderRadius: 12, backgroundColor: colors.redTint }]}>
                <Icon name="chat" size={16} color={colors.red} />
                <T size={12.5} color={colors.red}>پشتیبانی منتظر پاسخ شماست.</T>
              </View>
            ) : closed ? (
              <View style={[s.row, { gap: 8, alignSelf: 'center', padding: 10, borderRadius: 12, backgroundColor: colors.soft }]}>
                <Icon name="lock" size={16} color={colors.text2} />
                <T size={12.5} color={colors.text2} style={{ flexShrink: 1 }}>این تیکت بسته شده است؛ با نوشتن پیام دوباره باز می‌شود.</T>
              </View>
            ) : null}
          </ScrollView>

          <View style={{ paddingHorizontal: 12, paddingTop: 8, paddingBottom: 8, gap: 8, borderTopWidth: 1, borderTopColor: colors.border, backgroundColor: colors.bg }}>
            {sendError ? (
              <View style={[s.row, { gap: 8, padding: 8, borderRadius: 10, backgroundColor: colors.redTint }]} accessibilityRole="alert">
                <Icon name="x" size={14} color={colors.red} />
                <T size={12} color={colors.red} style={{ flex: 1 }}>{sendError}</T>
              </View>
            ) : null}
            {file ? <PickedFileRow file={file} onRemove={() => setFile(null)} disabled={sending} /> : null}
            <View style={[s.row, { gap: 6, alignItems: 'flex-end' }]}>
              <IconButton name="clip" label="پیوست تصویر یا PDF" onPress={attach} disabled={sending || !!file} size={44} />
              <View style={{ flex: 1, borderWidth: 1, borderColor: colors.borderStrong, borderRadius: 22, paddingHorizontal: 14, backgroundColor: colors.card, minHeight: 44, justifyContent: 'center' }}>
                <Input value={text} onChangeText={setText} multiline maxLength={5000} editable={!sending}
                  placeholder={closed ? 'نوشتن پیام، تیکت را دوباره باز می‌کند' : 'پیام خود را بنویسید…'} accessibilityLabel="متن پیام"
                  style={{ maxHeight: 120, paddingVertical: 10, fontSize: 15 }} />
              </View>
              {sending ? (
                <View style={{ width: 44, height: 44, alignItems: 'center', justifyContent: 'center' }}><ActivityIndicator color={colors.red} /></View>
              ) : (
                <IconButton name="send" label="ارسال پیام" onPress={send} disabled={!canSend} bg={colors.red} color="#fff" size={44} iconSize={20} />
              )}
            </View>
          </View>
        </KeyboardAvoidingView>
      )}

      <Confirm visible={askClose} title="بستن تیکت" body="اگر مشکل حل شده، تیکت را ببندید. هر وقت لازم شد می‌توانید در همین تیکت دوباره بنویسید."
        confirm="بستن تیکت" onClose={() => setAskClose(false)} onConfirm={close} />
    </SafeAreaView>
  );
}
