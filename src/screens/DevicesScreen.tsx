import React, { useState } from 'react';
import { Platform, ScrollView, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, fa, faDate } from '../theme';
import { Button, Card, Confirm, Empty, Icon, Pill, Progress, s, T, TopBar, useToast } from '../components/ui';
import { Device, MAX_DEVICES, useStore } from '../state/store';
import type { ScreenProps } from '../navigation';

const PLATFORM_LABEL = Platform.OS === 'ios' ? 'آیفون' : Platform.OS === 'android' ? 'اندروید' : 'مرورگر وب';

export default function DevicesScreen({ navigation }: ScreenProps<'Devices'>) {
  const { devices, removeDevice, loggedIn } = useStore();
  const toast = useToast();
  const [del, setDel] = useState<Device | null>(null);

  const list = [...devices].sort((a, b) => Number(!!b.current) - Number(!!a.current) || b.at - a.at);
  const full = devices.length >= MAX_DEVICES;

  return (
    <SafeAreaView style={s.screen}>
      <TopBar title="دستگاه‌های فعال" onBack={() => navigation.goBack()} />
      {!loggedIn || list.length === 0 ? (
        <Empty icon="devices" title="دستگاه فعالی وجود ندارد" sub="پس از ورود به حساب، دستگاه‌هایی که با آن‌ها کتاب می‌خوانید اینجا نمایش داده می‌شوند."
          action={loggedIn ? undefined : 'ورود یا ثبت‌نام'} onAction={() => navigation.navigate('Login')} />
      ) : (
        <ScrollView contentContainerStyle={{ padding: 16, gap: 14, paddingBottom: 32 }}>
          <Card style={{ gap: 10 }}>
            <View style={[s.row, { justifyContent: 'space-between' }]}>
              <T w="bold">{fa(devices.length)} از {fa(MAX_DEVICES)} دستگاه مجاز</T>
              {full ? <Pill label="ظرفیت تکمیل" tone="print" /> : <Pill label={`${fa(MAX_DEVICES - devices.length)} جای خالی`} tone="ok" />}
            </View>
            <View style={s.row}><Progress value={(devices.length / MAX_DEVICES) * 100} color={full ? colors.print : colors.ok} height={8} /></View>
          </Card>

          <Card style={{ paddingVertical: 4 }}>
            {list.map((d, i) => (
              <View key={d.id} style={[s.row, { gap: 12, paddingVertical: 12, borderTopWidth: i ? 1 : 0, borderTopColor: colors.border }]}>
                <View style={{ width: 42, height: 42, borderRadius: 13, backgroundColor: d.current ? colors.okTint : colors.soft, alignItems: 'center', justifyContent: 'center' }}>
                  <Icon name="devices" size={21} color={d.current ? colors.ok : colors.ink} />
                </View>
                <View style={{ flex: 1, gap: 2 }}>
                  <View style={[s.row, { gap: 8, flexWrap: 'wrap' }]}>
                    <T w="bold" size={14.5}>{d.current ? `${d.name} · ${PLATFORM_LABEL}` : d.name}</T>
                    {d.current ? <Pill label="همین دستگاه" tone="ok" /> : null}
                  </View>
                  <T size={12} color={colors.text2}>{d.current ? 'فعال، همین حالا' : `آخرین فعالیت: ${faDate(d.at, true)}`}</T>
                </View>
                {!d.current ? <Button small variant="outline" title="خروج" onPress={() => setDel(d)} /> : null}
              </View>
            ))}
          </Card>

          <View style={[s.row, { gap: 10, padding: 14, borderRadius: 14, backgroundColor: colors.soft, alignItems: 'flex-start' }]}>
            <Icon name="shield" size={22} color={colors.text2} />
            <T size={12.5} color={colors.text2} style={{ flex: 1, lineHeight: 24 }}>
              برای حفاظت از کتاب‌ها، هر حساب حداکثر روی {fa(MAX_DEVICES)} دستگاه هم‌زمان فعال است. برای افزودن دستگاه جدید، یکی از دستگاه‌های قبلی را خارج کنید. کتاب‌های دانلودشده روی دستگاه خارج‌شده دیگر باز نمی‌شوند.
            </T>
          </View>
        </ScrollView>
      )}

      <Confirm visible={!!del} title="خروج دستگاه" confirm="خروج" danger
        body={del ? `«${del.name}» از حساب شما خارج می‌شود و کتاب‌های آفلاین روی آن دیگر باز نمی‌شوند.` : undefined}
        onClose={() => setDel(null)}
        onConfirm={() => { if (del) { removeDevice(del.id); toast(`«${del.name}» از حساب خارج شد`, 'check'); } }} />
    </SafeAreaView>
  );
}
