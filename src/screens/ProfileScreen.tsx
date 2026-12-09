import React, { useMemo, useState } from 'react';
import { Platform, Pressable, ScrollView, View } from 'react-native';
import { useNavigation } from '@react-navigation/native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, fa, isDark, maskPhone, PHYS_RIGHT, price } from '../theme';
import { Button, Card, Confirm, Group, Icon, IconButton, ListRow, s, T, Toggle } from '../components/ui';
import { useStore } from '../state/store';
import { COUPONS } from '../data/books';
import { useAppConfig } from '../api/config';
import { API } from '../api';
import { isStandalone } from '../web/install';
import { VERSION } from '../version';

type MenuItem = { icon: string; label: string; to: string; badge?: string; sub?: string };

export default function ProfileScreen() {
  const nav = useNavigation<any>();
  const { user, loggedIn, wallet, library, favorites, notifs, downloads, addresses, defaultAddress, settings, setSetting, signOut, ticketUnread } = useStore();
  // the referral programme shows only when switched on in the admin panel (there is no live reward logic yet)
  const { invite } = useAppConfig();
  const [askLogout, setAskLogout] = useState(false);

  const stats = useMemo(() => {
    const sec = library.filter((l) => l.format === 'audio').reduce((sum, l) => sum + (l.pos ?? 0), 0);
    return [
      { v: library.length, l: 'کتاب در کتابخانه' },
      { v: Math.round(sec / 3600), l: 'ساعت شنیدن' },
      { v: library.filter((l) => l.progress >= 100).length, l: 'کتاب تمام‌شده' },
    ];
  }, [library]);

  const unread = notifs.filter((n) => !n.read).length;
  const defAddr = addresses.find((a) => a.id === defaultAddress);
  const dark = settings.dark;
  const darkRow = (
    <ListRow first icon={dark ? 'sun' : 'moon'} label="حالت تیره" sub={dark ? 'روشن است' : 'خاموش است'} onPress={() => setSetting('dark', !dark)}
      right={<Toggle value={dark} onChange={(v) => setSetting('dark', v)} label="حالت تیره" />} />
  );

  const header = (
    <View style={[s.row, { justifyContent: 'space-between', paddingHorizontal: 16, paddingTop: 8 }]}>
      <T w="extrabold" size={26} accessibilityRole="header">پروفایل</T>
      <IconButton name="settings" label="تنظیمات" onPress={() => nav.navigate('Settings')} />
    </View>
  );

  if (!loggedIn || !user) {
    return (
      <SafeAreaView style={s.screen} edges={['top']}>
        <ScrollView contentContainerStyle={{ paddingBottom: 28 }}>
          {header}
          <Card style={{ margin: 16, padding: 20, gap: 12, alignItems: 'center' }}>
            <View style={{ width: 72, height: 72, borderRadius: 36, backgroundColor: colors.redTint, alignItems: 'center', justifyContent: 'center' }}>
              <Icon name="user" size={34} color={colors.red} />
            </View>
            <T w="extrabold" size={18} style={{ textAlign: 'center' }}>وارد حساب کاربری شوید</T>
            <T size={13} color={colors.text2} style={{ textAlign: 'center', lineHeight: 24 }}>
              برای دیدن کتابخانه، سفارش‌ها، کیف پول و همگام‌سازی مطالعه روی همه دستگاه‌ها وارد شوید.
            </T>
            <Button title="ورود یا ثبت‌نام" icon="user" onPress={() => nav.navigate('Login')} style={{ alignSelf: 'stretch', marginTop: 4 }} />
          </Card>
          <Group style={{ marginHorizontal: 16 }}>
            {darkRow}
            {Platform.OS === 'web' && !isStandalone() ? <ListRow icon="iosshare" label="نصب وب‌اپ روی آیفون" onPress={() => nav.navigate('Install')} /> : null}
            <ListRow icon="chat" label="پشتیبانی" onPress={() => nav.navigate('Support')} />
            <ListRow icon="settings" label="تنظیمات" onPress={() => nav.navigate('Settings')} />
          </Group>
          <T size={11.5} color={colors.text2} style={{ textAlign: 'center', marginTop: 18 }}>هایپر کتاب · نسخه {VERSION}</T>
        </ScrollView>
      </SafeAreaView>
    );
  }

  const name = user.name?.trim() || 'کاربر هایپر کتاب';
  const initial = user.name?.trim()?.[0];
  const contact = user.phone ? maskPhone(user.phone) : user.email ?? '';

  const groups: MenuItem[][] = [
    [
      // live: an e-mail account without an SMS-verified mobile — phone sign-ins would not find it yet
      ...(!API.mock && user.phoneVerified === false ? [{ icon: 'shield', label: 'تایید شماره موبایل', to: 'LinkPhone', sub: 'برای ورود با موبایل به همین حساب و کیف پول', badge: '!' }] : []),
      { icon: 'bag', label: 'سفارش‌های من', to: 'Orders' },
      { icon: 'heart', label: 'علاقه‌مندی‌ها', to: 'Favorites', badge: favorites.length ? fa(favorites.length) : undefined },
      { icon: 'pin', label: 'آدرس‌ها', to: 'Addresses', sub: defAddr ? `پیش‌فرض: ${defAddr.title}` : undefined },
      { icon: 'tag', label: 'کدهای تخفیف', to: 'Coupons', badge: fa(COUPONS.length) },
      { icon: 'bell', label: 'اعلان‌ها', to: 'Notifications', badge: unread ? fa(unread) : undefined },
    ],
    [
      { icon: 'download', label: 'دانلودهای آفلاین', to: 'Offline', sub: downloads.length ? `${fa(downloads.length)} کتاب روی این دستگاه` : undefined },
      ...(Platform.OS === 'web' && !isStandalone() ? [{ icon: 'iosshare', label: 'نصب وب‌اپ روی آیفون', to: 'Install' }] : []),
      ...(invite.enabled ? [{ icon: 'invite', label: 'دعوت از دوستان', to: 'Invite', badge: 'هدیه' }] : []),
      { icon: 'chat', label: 'تیکت‌های پشتیبانی', to: 'Tickets', badge: ticketUnread ? fa(ticketUnread) : undefined, sub: ticketUnread ? 'پاسخ تازه از پشتیبانی' : undefined },
      { icon: 'head', label: 'پشتیبانی', to: 'Support' },
      { icon: 'settings', label: 'تنظیمات', to: 'Settings' },
    ],
  ];

  return (
    <SafeAreaView style={s.screen} edges={['top']}>
      <ScrollView contentContainerStyle={{ paddingBottom: 28 }}>
        {header}

        <View style={[s.row, { gap: 14, paddingHorizontal: 16, paddingTop: 8 }]}>
          <View style={{ width: 60, height: 60, borderRadius: 30, backgroundColor: colors.soft, alignItems: 'center', justifyContent: 'center' }}>
            {initial ? <T w="extrabold" size={23}>{initial}</T> : <Icon name="user" size={28} color={colors.text2} />}
          </View>
          <View style={{ flex: 1 }}>
            <T w="bold" size={17} numberOfLines={1}>{name}</T>
            {contact ? <T size={13} color={colors.text2} numberOfLines={1}>{contact}</T> : null}
          </View>
          <Pressable accessibilityRole="button" accessibilityLabel="ویرایش اطلاعات حساب" onPress={() => nav.navigate('EditProfile')} hitSlop={8}
            style={({ pressed }) => [s.row, { gap: 4, minHeight: 44, paddingHorizontal: 6, opacity: pressed ? 0.6 : 1 }]}>
            <Icon name="edit" size={16} color={colors.ink} />
            <T w="bold" size={13}>ویرایش</T>
          </Pressable>
        </View>

        <View style={{ marginHorizontal: 16, marginTop: 16, borderRadius: 20, backgroundColor: '#1C1917', borderWidth: isDark ? 1 : 0, borderColor: colors.border, overflow: 'hidden' }}>
          <Pressable accessibilityRole="button" accessibilityLabel={`کیف پول، موجودی ${price(wallet)} تومان`} onPress={() => nav.navigate('Wallet')}
            style={({ pressed }) => [s.row, { padding: 18, gap: 12, opacity: pressed ? 0.9 : 1 }]}>
            <View style={{ flex: 1, gap: 2 }}>
              <View style={[s.row, { gap: 6 }]}><Icon name="wallet" color="#A8A29E" size={17} /><T size={13} color="#A8A29E">موجودی کیف پول</T></View>
              <T w="extrabold" size={26} color="#fff" style={{ lineHeight: 38 }}>{price(wallet)} <T size={13} color="#A8A29E">تومان</T></T>
            </View>
            <View style={[s.row, { gap: 4, height: 38, paddingHorizontal: 14, borderRadius: 99, backgroundColor: '#fff' }]}>
              <Icon name="plus" size={15} color="#1C1917" />
              <T w="bold" size={13} color="#1C1917">افزایش</T>
            </View>
          </Pressable>
          <View style={[s.row, { borderTopWidth: 1, borderTopColor: 'rgba(255,255,255,0.08)' }]}>
            {stats.map((st, i) => (
              <Pressable key={st.l} accessibilityRole="button" accessibilityLabel={`${fa(st.v)} ${st.l}`} onPress={() => nav.navigate('Tabs', { screen: 'Library' })}
                style={({ pressed }) => ({ flex: 1, paddingVertical: 12, alignItems: 'center', backgroundColor: pressed ? 'rgba(255,255,255,0.06)' : 'transparent', [PHYS_RIGHT === 'right' ? 'borderRightWidth' : 'borderLeftWidth']: i ? 1 : 0, [PHYS_RIGHT === 'right' ? 'borderRightColor' : 'borderLeftColor']: 'rgba(255,255,255,0.08)' })}>
                <T w="bold" size={17} color="#fff">{fa(st.v)}</T>
                <T size={11.5} color="#A8A29E" numberOfLines={1}>{st.l}</T>
              </Pressable>
            ))}
          </View>
        </View>

        {groups.map((g, gi) => (
          <Group key={gi} style={{ marginHorizontal: 16, marginTop: 14 }}>
            {g.map((it, i) => (
              <ListRow key={it.label} first={i === 0} icon={it.icon} label={it.label} sub={it.sub} badge={it.badge} onPress={() => nav.navigate(it.to)} />
            ))}
          </Group>
        ))}

        <Group style={{ marginHorizontal: 16, marginTop: 14 }}>{darkRow}</Group>

        <Button variant="ghost" icon="logout" title="خروج از حساب" style={{ margin: 16, marginBottom: 4 }} onPress={() => setAskLogout(true)} />
        <T size={11.5} color={colors.text2} style={{ textAlign: 'center' }}>هایپر کتاب · نسخه {VERSION}</T>
      </ScrollView>

      <Confirm visible={askLogout} title="خروج از حساب" body="از حساب کاربری خود خارج می‌شوید. کتاب‌های خریداری‌شده در حسابتان می‌مانند و با ورود دوباره در دسترس‌اند."
        confirm="خروج" danger onClose={() => setAskLogout(false)}
        onConfirm={() => { signOut(); nav.navigate('Tabs', { screen: 'Home' }); }} />
    </SafeAreaView>
  );
}
