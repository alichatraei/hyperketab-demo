import React, { useState } from 'react';
import { Pressable, ScrollView, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, fa, maskPhone } from '../theme';
import { Button, Confirm, Empty, Icon, IconButton, Pill, s, T, TopBar, useToast } from '../components/ui';
import { Address, useStore } from '../state/store';
import type { ScreenProps } from '../navigation';

const addressLine = (a: Address) =>
  [a.province, a.city, a.line, a.plaque ? `پلاک ${fa(a.plaque)}` : '', a.unit ? `واحد ${fa(a.unit)}` : ''].filter(Boolean).join('، ');

export default function AddressesScreen({ navigation, route }: ScreenProps<'Addresses'>) {
  const pickMode = !!route.params?.pick;
  const { addresses, defaultAddress, setDefaultAddress, deleteAddress } = useStore();
  const toast = useToast();
  const [del, setDel] = useState<Address | null>(null);

  const choose = (a: Address) => {
    setDefaultAddress(a.id);
    if (pickMode) navigation.goBack();
    else if (a.id !== defaultAddress) toast(`«${a.title}» آدرس پیش‌فرض شد`, 'check');
  };

  return (
    <SafeAreaView style={s.screen}>
      <TopBar title={pickMode ? 'انتخاب آدرس' : 'آدرس‌ها'} onBack={() => navigation.goBack()}
        right={addresses.length ? <IconButton name="plus" label="افزودن آدرس جدید" color={colors.red} onPress={() => navigation.navigate('AddressForm')} /> : null} />
      {addresses.length === 0 ? (
        <Empty icon="pin" title="هنوز آدرسی ثبت نکرده‌اید" sub="برای ارسال کتاب‌های چاپی، یک آدرس اضافه کنید." action="افزودن آدرس" onAction={() => navigation.navigate('AddressForm')} />
      ) : (
        <ScrollView contentContainerStyle={{ padding: 16, gap: 12, paddingBottom: 32 }}>
          {pickMode ? <T size={13} color={colors.text2}>آدرس ارسال این سفارش را انتخاب کنید.</T> : null}
          {addresses.map((a) => {
            const on = a.id === defaultAddress;
            return (
              <Pressable key={a.id} accessibilityRole="radio" accessibilityState={{ checked: on }} accessibilityLabel={`${a.title}، ${addressLine(a)}`} onPress={() => choose(a)}
                style={({ pressed }) => ({ flexDirection: 'row', gap: 12, padding: 14, borderRadius: 16, borderWidth: on ? 1.5 : 1, borderColor: on ? colors.red : colors.border, backgroundColor: colors.card, opacity: pressed ? 0.85 : 1 })}>
                <View style={{ width: 22, height: 22, borderRadius: 11, borderWidth: 2, borderColor: on ? colors.red : colors.borderStrong, alignItems: 'center', justifyContent: 'center', marginTop: 3 }}>
                  {on ? <View style={{ width: 10, height: 10, borderRadius: 5, backgroundColor: colors.red }} /> : null}
                </View>
                <View style={{ flex: 1, gap: 4 }}>
                  <View style={[s.row, { gap: 8 }]}>
                    <T w="bold" size={15}>{a.title}</T>
                    {on ? <Pill label="پیش‌فرض" tone="red" /> : null}
                  </View>
                  <T size={13} color={colors.ink} style={{ lineHeight: 23 }}>{addressLine(a)}</T>
                  <View style={[s.row, { gap: 6 }]}>
                    <Icon name="user" size={14} color={colors.text2} />
                    <T size={12} color={colors.text2}>{a.receiver} · {maskPhone(a.phone)}</T>
                  </View>
                  <T size={12} color={colors.text2}>کد پستی: {fa(a.postal)}</T>
                </View>
                <View style={{ gap: 2 }}>
                  <IconButton name="edit" label={`ویرایش آدرس ${a.title}`} size={40} color={colors.text2} onPress={() => navigation.navigate('AddressForm', { id: a.id })} />
                  <IconButton name="trash" label={`حذف آدرس ${a.title}`} size={40} color={colors.text2} onPress={() => setDel(a)} />
                </View>
              </Pressable>
            );
          })}
          <Button variant="outline" icon="plus" title="افزودن آدرس جدید" onPress={() => navigation.navigate('AddressForm')} style={{ marginTop: 4 }} />
        </ScrollView>
      )}
      <Confirm visible={!!del} title="حذف آدرس" body={del ? `آدرس «${del.title}» از فهرست آدرس‌های شما حذف می‌شود.` : undefined} confirm="حذف" danger
        onClose={() => setDel(null)}
        onConfirm={() => { if (del) { deleteAddress(del.id); toast('آدرس حذف شد', 'trash'); } }} />
    </SafeAreaView>
  );
}
