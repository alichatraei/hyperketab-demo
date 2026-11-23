import React from 'react';
import { Image, ScrollView, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors } from '../theme';
import { Button, Icon, s, T, TopBar } from '../components/ui';
import type { ScreenProps } from '../navigation';

const STEPS = [
  { icon: 'iosshare', t: 'در Safari دکمه «اشتراک‌گذاری» را بزنید', d: 'آیکون مربع با فلش رو به بالا، پایین صفحه' },
  { icon: 'plussq', t: 'گزینه «Add to Home Screen» را انتخاب کنید', d: 'اگر نمی‌بینید، فهرست را کمی بالا بکشید' },
  { icon: 'check', t: 'روی «Add» بزنید', d: 'آیکون هایپر کتاب روی صفحه اصلی آیفون اضافه می‌شود' },
];

export default function InstallScreen({ navigation }: ScreenProps<'Install'>) {
  return (
    <SafeAreaView style={s.screen}>
      <TopBar title="نصب روی آیفون" onBack={() => navigation.goBack()} />
      <ScrollView contentContainerStyle={{ padding: 22, gap: 20 }}>
        <View style={[s.row, { gap: 14 }]}>
          <View style={{ width: 64, height: 64, borderRadius: 15, backgroundColor: colors.card, alignItems: 'center', justifyContent: 'center', ...s.coverShadow }}>
            <Image source={require('../../assets/logo.png')} style={{ width: 44, height: 41 }} resizeMode="contain" />
          </View>
          <View style={{ flex: 1 }}><T w="extrabold" size={20}>هایپر کتاب را روی آیفون نصب کنید</T><T size={13} color={colors.text2}>بدون اپ‌استور، در کمتر از یک دقیقه</T></View>
        </View>
        <View style={{ backgroundColor: colors.soft, borderRadius: 18, padding: 18, gap: 18 }}>
          {STEPS.map((st, i) => (
            <View key={i} style={[s.row, { gap: 14, alignItems: 'flex-start' }]}>
              <View style={{ width: 30, height: 30, borderRadius: 15, backgroundColor: colors.red, alignItems: 'center', justifyContent: 'center' }}><T w="bold" color="#fff">{'۱۲۳'[i]}</T></View>
              <View style={{ flex: 1 }}><T w="bold" size={15}>{st.t}</T><T size={12.5} color={colors.text2}>{st.d}</T></View>
              <View style={{ width: 44, height: 44, borderRadius: 12, backgroundColor: colors.soft, alignItems: 'center', justifyContent: 'center' }}><Icon name={st.icon} color="#2F7CF6" /></View>
            </View>
          ))}
        </View>
        {['مطالعه تمام‌صفحه، بدون نوار آدرس مرورگر', 'دانلود امن کتاب برای مطالعه آفلاین', 'اعلان کتاب‌های تازه و تخفیف‌ها'].map((t) => (
          <View key={t} style={[s.row, { gap: 8 }]}><Icon name="check" size={18} color={colors.ok} /><T size={13}>{t}</T></View>
        ))}
        <Button variant="outline" title="فعلاً در مرورگر ادامه می‌دهم" onPress={() => (navigation.canGoBack() ? navigation.goBack() : navigation.navigate('Tabs'))} />
      </ScrollView>
    </SafeAreaView>
  );
}
