import React, { useState } from 'react';
import { LayoutAnimation, Linking, Platform, Pressable, ScrollView, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import * as Clipboard from 'expo-clipboard';
import { colors, fa } from '../theme';
import { Button, Group, Icon, ListRow, s, T, TopBar, useToast } from '../components/ui';
import { useStore } from '../state/store';
import { useAppConfig } from '../api/config';
import type { ScreenProps } from '../navigation';

export default function SupportScreen({ navigation }: ScreenProps<'Support'>) {
  const { loggedIn, ticketUnread } = useStore();
  const toast = useToast();
  const [open, setOpen] = useState<number | null>(null);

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

  // tickets belong to the account: sign in first, then straight on to the form
  const newTicket = () => (loggedIn ? navigation.navigate('NewTicket') : navigation.navigate('Login', { next: 'NewTicket' }));

  return (
    <SafeAreaView style={s.screen}>
      <TopBar title="پشتیبانی" onBack={() => navigation.goBack()} />
      <ScrollView contentContainerStyle={{ padding: 16, gap: 16, paddingBottom: 32 }}>
        <View style={{ gap: 4 }}>
          <T w="extrabold" size={20}>چطور می‌توانیم کمک کنیم؟</T>
          <T size={13} color={colors.text2}>پاسخ پرسش‌های رایج را ببینید یا مستقیم با ما در تماس باشید.</T>
        </View>

        <Group>
          <ListRow first icon="chat" label="تیکت‌های پشتیبانی" sub={ticketUnread ? 'پاسخ تازه از پشتیبانی دارید' : 'پیگیری تیکت‌ها و پاسخ‌ها'}
            badge={ticketUnread ? fa(ticketUnread) : undefined} onPress={() => navigation.navigate('Tickets')} />
          <ListRow icon="edit" label="ارسال تیکت" sub="پاسخ در کمتر از ۲۴ ساعت" onPress={newTicket} />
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
          <Button small title="ارسال تیکت" icon="edit" onPress={newTicket} />
        </View>
      </ScrollView>

    </SafeAreaView>
  );
}
