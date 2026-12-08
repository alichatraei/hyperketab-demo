import React, { useState } from 'react';
import { Linking, Platform, ScrollView, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, fa } from '../theme';
import { Button, Confirm, Group, ListRow, Logo, s, Sheet, T, Toggle, TopBar, useToast } from '../components/ui';
import { MAX_DEVICES, Settings, useStore } from '../state/store';
import { API } from '../api';
import type { ScreenProps } from '../navigation';
import { VERSION } from '../version';
import { disablePush } from '../push';
import { PUSH_DENIED, turnOnPush } from '../push/PushBridge';

const TERMS: [string, string][] = [
  ['مجوز استفاده', 'خرید کتاب الکترونیک یا صوتی، مجوز استفاده شخصی و غیرتجاری از آن را به شما می‌دهد. انتشار، فروش یا کپی فایل‌ها مجاز نیست.'],
  ['حفاظت از محتوا', 'کتاب‌ها رمزنگاری‌شده‌اند و فقط داخل هایپر کتاب باز می‌شوند. هر حساب حداکثر روی ۳ دستگاه فعال است و مجوز آفلاین هر ۳۰ روز با اتصال به اینترنت تمدید می‌شود.'],
  ['مرجوعی', 'کتاب چاپی آسیب‌دیده را تا ۷ روز پس از تحویل مرجوع کنید. کتاب دیجیتال پس از باز شدن قابل مرجوع نیست.'],
  ['پرداخت', 'پرداخت‌ها از طریق درگاه‌های عضو شاپرک یا کیف پول هایپر انجام می‌شود و اطلاعات کارت بانکی شما نزد ما ذخیره نمی‌شود.'],
  ['حریم خصوصی', 'نام، شماره موبایل، ایمیل و آدرس شما فقط برای پردازش سفارش، ارسال و پشتیبانی استفاده می‌شود و جز شرکت پست یا پیک برای تحویل سفارش، در اختیار شخص ثالثی قرار نمی‌گیرد. پیشرفت مطالعه برای همگام‌سازی بین دستگاه‌های خودتان ذخیره می‌شود.'],
];

type ToggleRow = { k: keyof Settings; icon: string; label: string; sub?: string };
const GROUPS: { title: string; rows: ToggleRow[] }[] = [
  { title: 'ظاهر', rows: [{ k: 'dark', icon: 'moon', label: 'حالت تیره', sub: 'رنگ‌های تیره برای مطالعه در شب' }] },
  { title: 'اعلان‌ها', rows: [
    { k: 'push', icon: 'bell', label: 'اعلان‌های فوری', sub: 'وضعیت سفارش، کتاب‌های تازه و تخفیف‌ها' },
    { k: 'newsletter', icon: 'chat', label: 'خبرنامه ایمیلی', sub: 'معرفی کتاب‌های هفته' },
  ] },
  { title: 'دانلود و پخش', rows: [
    { k: 'wifiOnly', icon: 'download', label: 'دانلود فقط با Wi‑Fi', sub: 'برای صرفه‌جویی در اینترنت همراه' },
    { k: 'autoNext', icon: 'play', label: 'پخش خودکار فصل بعد', sub: 'در کتاب‌های صوتی' },
  ] },
];

export default function SettingsScreen({ navigation }: ScreenProps<'Settings'>) {
  const { settings, setSetting, devices, resetDemo, loggedIn } = useStore();
  const toast = useToast();
  // notifications: turning on asks the phone/browser (straight from the tap); off stops the server's pushes here
  const set = (k: keyof Settings, v: boolean) => {
    if (k !== 'push' || API.mock) { setSetting(k, v); return; }
    if (!v) { setSetting('push', false); if (loggedIn) disablePush(); return; }
    turnOnPush((r) => {
      if (r === 'denied') { toast(PUSH_DENIED); return; }
      if (r === 'default') return; // dismissed
      setSetting('push', true); // granted, or a device without push (the bell still shows the messages)
      if (r === 'granted') toast('اعلان‌ها روشن شد', 'check');
    });
  };
  const [terms, setTerms] = useState(false);
  const [about, setAbout] = useState(false);
  const [askReset, setAskReset] = useState(false);

  return (
    <SafeAreaView style={s.screen}>
      <TopBar title="تنظیمات" onBack={() => navigation.goBack()} />
      <ScrollView contentContainerStyle={{ padding: 16, gap: 8, paddingBottom: 32 }}>
        {GROUPS.map((g) => (
          <View key={g.title} style={{ gap: 8, marginBottom: 8 }}>
            <T w="bold" size={13} color={colors.text2} style={{ paddingHorizontal: 4 }}>{g.title}</T>
            <Group>
              {g.rows.map((r, i) => {
                const v = settings[r.k];
                return (
                  <ListRow key={r.k} first={i === 0} icon={r.icon} label={r.label} sub={r.sub} onPress={() => set(r.k, !v)}
                    right={<Toggle value={v} onChange={(nv) => set(r.k, nv)} label={r.label} />} />
                );
              })}
            </Group>
          </View>
        ))}

        <View style={{ gap: 8, marginBottom: 8 }}>
          <T w="bold" size={13} color={colors.text2} style={{ paddingHorizontal: 4 }}>حساب و دستگاه‌ها</T>
          <Group>
            <ListRow first icon="devices" label="دستگاه‌های فعال" sub={`${fa(devices.length)} از ${fa(MAX_DEVICES)} دستگاه مجاز`} onPress={() => navigation.navigate('Devices')} />
            {Platform.OS === 'web' ? <ListRow icon="iosshare" label="نصب روی آیفون" sub="افزودن هایپر کتاب به صفحه اصلی" onPress={() => navigation.navigate('Install')} /> : null}
          </Group>
        </View>

        <View style={{ gap: 8, marginBottom: 8 }}>
          <T w="bold" size={13} color={colors.text2} style={{ paddingHorizontal: 4 }}>درباره</T>
          <Group>
            <ListRow first icon="shield" label="قوانین و حریم خصوصی" onPress={() => setTerms(true)} />
            <ListRow icon="bulb" label="درباره هایپر کتاب" sub={`نسخه ${VERSION}`} onPress={() => setAbout(true)} />
          </Group>
        </View>

        {API.mock ? (
          <Group>
            <ListRow first danger icon="trash" label="بازنشانی داده‌های نمایشی" sub="سبد، کتابخانه، سفارش‌ها و تنظیمات به حالت اولیه برمی‌گردند" onPress={() => setAskReset(true)} />
          </Group>
        ) : null}
      </ScrollView>

      <Sheet visible={terms} onClose={() => setTerms(false)} title="قوانین و حریم خصوصی"
        footer={<Button title="متوجه شدم" onPress={() => setTerms(false)} />}>
        {TERMS.map(([h, b]) => (
          <View key={h} style={{ gap: 2 }}>
            <T w="bold" size={14.5}>{h}</T>
            <T size={13} color={colors.text2} style={{ lineHeight: 25 }}>{b}</T>
          </View>
        ))}
      </Sheet>

      <Sheet visible={about} onClose={() => setAbout(false)} title="درباره هایپر کتاب"
        footer={<Button title="بستن" variant="outline" onPress={() => setAbout(false)} />}>
        <View style={{ alignItems: 'center', gap: 6, paddingVertical: 8 }}>
          <Logo size={56} />
          <T w="extrabold" size={18}>هایپر کتاب</T>
          <T size={13} color={colors.text2}>نسخه {VERSION}</T>
        </View>
        <T size={13} color={colors.text2} style={{ lineHeight: 25, textAlign: 'center' }}>
          فروشگاه کتاب الکترونیک، صوتی و چاپی. کتاب بخرید، در اپ بخوانید یا بشنوید و نسخه چاپی را درب منزل تحویل بگیرید.
        </T>
        <Button variant="ghost" title="hyperketab.com" onPress={() => Linking.openURL('https://hyperketab.com').catch(() => toast('باز کردن سایت ممکن نشد', 'x'))} />
      </Sheet>

      <Confirm visible={askReset} title="بازنشانی داده‌های نمایشی" body="همه تغییرات شما در این نسخه نمایشی (سبد خرید، کتابخانه، سفارش‌ها، آدرس‌ها و تنظیمات) پاک می‌شود و داده‌های اولیه برمی‌گردند."
        confirm="بازنشانی" danger onClose={() => setAskReset(false)}
        onConfirm={() => { resetDemo(); toast('داده‌های نمایشی بازنشانی شد', 'check'); }} />
    </SafeAreaView>
  );
}
