import React from 'react';
import { Platform, ScrollView, Share, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import * as Clipboard from 'expo-clipboard';
import { colors, fa, price } from '../theme';
import { Button, Card, Empty, Icon, IconButton, s, T, TopBar, useToast } from '../components/ui';
import { useStore } from '../state/store';
import type { ScreenProps } from '../navigation';

const REWARD = 20000;

/** 'HK-48213' → 'HK48213'. Falls back to a stable hash when the id has no digits. */
function inviteCode(id: string) {
  const d = id.replace(/\D/g, '');
  if (d) return 'HK' + d.slice(-6);
  let h = 0;
  for (const ch of id) h = (h * 31 + ch.charCodeAt(0)) % 1000000;
  return 'HK' + String(h).padStart(6, '0');
}

const STEPS = [
  { icon: 'share', t: 'لینک یا کد دعوت را برای دوستتان بفرستید' },
  { icon: 'user', t: 'دوستتان با کد شما ثبت‌نام و اولین خریدش را انجام می‌دهد' },
  { icon: 'gift', t: `${fa(REWARD / 1000)} هزار تومان به کیف پول هر دو نفر اضافه می‌شود` },
];

export default function InviteScreen({ navigation }: ScreenProps<'Invite'>) {
  const { user, invited } = useStore();
  const toast = useToast();

  if (!user) {
    return (
      <SafeAreaView style={s.screen}>
        <TopBar title="دعوت از دوستان" onBack={() => navigation.goBack()} />
        <Empty icon="invite" title="وارد حساب نشده‌اید" sub="برای دریافت کد دعوت اختصاصی، ابتدا وارد حساب کاربری شوید." action="ورود یا ثبت‌نام" onAction={() => navigation.navigate('Login')} />
      </SafeAreaView>
    );
  }

  const code = inviteCode(user.id);
  const link = `https://hyperketab.com/invite/${code}`;
  const message = `با هایپر کتاب، کتاب الکترونیک و صوتی بخون و بشنو! با کد دعوت ${code} ثبت‌نام کن تا هر دومون ${fa(REWARD / 1000)} هزار تومان هدیه بگیریم:\n${link}`;

  const copy = async (text: string, what: string) => {
    try {
      await Clipboard.setStringAsync(text);
      toast(`${what} کپی شد`, 'copy');
    } catch {
      toast('کپی انجام نشد', 'x');
    }
  };

  const share = async () => {
    try {
      await Share.share(Platform.OS === 'ios' ? { message, url: link } : { message, title: 'دعوت به هایپر کتاب' });
    } catch (e: any) {
      if (e?.name === 'AbortError') return; // user closed the web share sheet
      await copy(message, 'متن دعوت');
    }
  };

  return (
    <SafeAreaView style={s.screen}>
      <TopBar title="دعوت از دوستان" onBack={() => navigation.goBack()} />
      <ScrollView contentContainerStyle={{ padding: 16, gap: 16, paddingBottom: 32 }}>
        <View style={{ padding: 20, borderRadius: 18, backgroundColor: colors.red, alignItems: 'center', gap: 8 }}>
          <View style={{ width: 64, height: 64, borderRadius: 32, backgroundColor: 'rgba(255,255,255,0.2)', alignItems: 'center', justifyContent: 'center' }}>
            <Icon name="gift" size={32} color="#fff" />
          </View>
          <T w="extrabold" size={19} color="#fff" style={{ textAlign: 'center' }}>هر دوست = {fa(REWARD / 1000)} هزار تومان هدیه</T>
          <T size={13} color="#fff" style={{ textAlign: 'center', opacity: 0.9, lineHeight: 24 }}>برای هر دو نفر! هدیه بعد از اولین خرید دوستتان به کیف پول شما و او اضافه می‌شود.</T>
        </View>

        <Card style={{ gap: 10 }}>
          <T w="bold" size={13.5} color={colors.text2}>کد دعوت شما</T>
          <View style={[s.row, { gap: 8, backgroundColor: colors.soft, borderRadius: 12, paddingHorizontal: 12, minHeight: 56, borderStyle: 'dashed' }]}>
            <T w="extrabold" size={22} style={{ flex: 1, letterSpacing: 3, textAlign: 'left', writingDirection: 'ltr' }} selectable accessibilityLabel={`کد دعوت ${code}`}>{code}</T>
            <IconButton name="copy" label="کپی کد دعوت" onPress={() => copy(code, 'کد دعوت')} />
          </View>
          <View style={[s.row, { gap: 10 }]}>
            <Button title="اشتراک‌گذاری" icon="share" onPress={share} style={{ flex: 1 }} />
            <Button title="کپی لینک" icon="copy" variant="outline" onPress={() => copy(link, 'لینک دعوت')} style={{ flex: 1 }} />
          </View>
        </Card>

        <View style={[s.row, { gap: 10 }]}>
          <Card style={{ flex: 1, gap: 2 }}>
            <T w="extrabold" size={22}>{fa(invited)}</T>
            <T size={12} color={colors.text2}>دوست دعوت‌شده</T>
          </Card>
          <Card style={{ flex: 1, gap: 2 }}>
            <T w="extrabold" size={22} color={colors.ok}>{price(invited * REWARD)}</T>
            <T size={12} color={colors.text2}>تومان هدیه دریافتی</T>
          </Card>
        </View>

        <Card style={{ gap: 14 }}>
          <T w="extrabold" size={15}>چطور کار می‌کند؟</T>
          {STEPS.map((st, i) => (
            <View key={i} style={[s.row, { gap: 12 }]}>
              <View style={{ width: 30, height: 30, borderRadius: 15, backgroundColor: colors.redTint, alignItems: 'center', justifyContent: 'center' }}>
                <T w="bold" size={13} color={colors.red}>{fa(i + 1)}</T>
              </View>
              <T size={13.5} style={{ flex: 1 }}>{st.t}</T>
              <Icon name={st.icon} size={20} color={colors.text2} />
            </View>
          ))}
        </Card>

        <T size={11.5} color={colors.muted} style={{ textAlign: 'center', lineHeight: 21 }}>هدیه فقط برای حساب‌های جدید و پس از اولین خرید موفق ثبت می‌شود و قابل تبدیل به وجه نقد نیست.</T>
      </ScrollView>
    </SafeAreaView>
  );
}
