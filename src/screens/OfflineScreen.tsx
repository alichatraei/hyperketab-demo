import React, { useMemo, useState } from 'react';
import { Pressable, ScrollView, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, fa, faDate } from '../theme';
import { byId, formatOf } from '../data/books';
import { Button, Card, Confirm, Cover, Empty, Icon, IconButton, s, T, TopBar, useNow, useToast } from '../components/ui';
import { Download, MAX_DEVICES, useStore } from '../state/store';
import type { ScreenProps } from '../navigation';

const size = (mb: number) => (mb >= 1024 ? `${fa((mb / 1024).toFixed(1).replace('.', '٫'))} گیگابایت` : `${fa(Math.round(mb))} مگابایت`);

/** «PDF» / «EPUB» from the format meta («PDF · ۲۲۴ صفحه»), «صوتی» for audiobooks. */
const fileType = (d: Download) => {
  if (d.format === 'audio') return 'صوتی';
  const meta = formatOf(byId(d.bookId), 'ebook')?.meta ?? '';
  const m = meta.match(/PDF|EPUB/i);
  return m ? m[0].toUpperCase() : 'الکترونیک';
};

export default function OfflineScreen({ navigation }: ScreenProps<'Offline'>) {
  const { downloads, removeDownload, renewDownloads, devices } = useStore();
  const toast = useToast();
  const [del, setDel] = useState<Download | null>(null);

  const list = useMemo(() => [...downloads].sort((a, b) => b.at - a.at), [downloads]);
  const sum = useMemo(() => {
    const ebook = downloads.filter((d) => d.format === 'ebook').reduce((t, d) => t + d.mb, 0);
    const audio = downloads.filter((d) => d.format === 'audio').reduce((t, d) => t + d.mb, 0);
    return { ebook, audio, total: ebook + audio };
  }, [downloads]);
  const now = useNow();
  const expired = downloads.filter((d) => d.expires < now).length;

  const open = (d: Download) => (d.format === 'audio' ? navigation.navigate('Player', { id: d.bookId }) : navigation.navigate('Reader', { id: d.bookId }));
  const renew = () => {
    renewDownloads();
    toast(`مجوز ${fa(downloads.length)} کتاب برای ۳۰ روز تمدید شد`, 'check');
  };

  const deviceNames = devices.map((d) => (d.current ? 'این دستگاه' : d.name)).join('، ');

  return (
    <SafeAreaView style={s.screen}>
      <TopBar title="دانلودهای آفلاین" onBack={() => navigation.goBack()} />
      <ScrollView contentContainerStyle={{ padding: 16, gap: 12, paddingBottom: 32, flexGrow: 1 }}>
        {list.length ? (
          <Card style={{ gap: 10 }}>
            <View style={[s.row, { justifyContent: 'space-between' }]}>
              <T w="bold">{fa(list.length)} کتاب روی این دستگاه</T>
              <T color={colors.text2}>{size(sum.total)}</T>
            </View>
            <View accessibilityLabel={`الکترونیک ${size(sum.ebook)}، صوتی ${size(sum.audio)}`}
              style={{ height: 8, borderRadius: 4, backgroundColor: colors.soft2, flexDirection: 'row', overflow: 'hidden', gap: sum.ebook && sum.audio ? 2 : 0 }}>
              {sum.ebook ? <View style={{ flex: sum.ebook, backgroundColor: colors.ebook }} /> : null}
              {sum.audio ? <View style={{ flex: sum.audio, backgroundColor: colors.audio }} /> : null}
            </View>
            <View style={[s.row, { gap: 16 }]}>
              <View style={[s.row, { gap: 6 }]}><View style={{ width: 10, height: 10, borderRadius: 5, backgroundColor: colors.ebook }} /><T size={12} color={colors.text2}>الکترونیک · {size(sum.ebook)}</T></View>
              <View style={[s.row, { gap: 6 }]}><View style={{ width: 10, height: 10, borderRadius: 5, backgroundColor: colors.audio }} /><T size={12} color={colors.text2}>صوتی · {size(sum.audio)}</T></View>
            </View>
          </Card>
        ) : null}

        <View style={[s.row, { gap: 10, padding: 14, borderRadius: 14, backgroundColor: colors.okTint, alignItems: 'flex-start' }]}>
          <Icon name="shield" size={22} color={colors.ok} />
          <T size={12.5} color={colors.ink} style={{ flex: 1, lineHeight: 25 }}>کتاب‌ها رمزنگاری‌شده و فقط داخل هایپر کتاب باز می‌شوند؛ نه در Files و نه در اپ دیگری. کلید هر کتاب به این دستگاه گره خورده و هر ۳۰ روز با اتصال به اینترنت تمدید می‌شود.</T>
        </View>

        {list.length ? (
          <>
            <Card style={{ paddingVertical: 4 }}>
              {list.map((d, i) => {
                const b = byId(d.bookId);
                const exp = d.expires < now;
                const lic = exp ? 'برای تمدید، یک بار آنلاین شوید' : `مجوز آفلاین تا ${faDate(d.expires)}`;
                return (
                  <Pressable key={d.bookId + d.format} accessibilityRole="button" accessibilityLabel={`${d.format === 'audio' ? 'پخش' : 'مطالعه'} ${b.title}، ${fileType(d)}، ${size(d.mb)}، ${lic}`}
                    onPress={() => open(d)}
                    style={({ pressed }) => [s.row, { gap: 12, paddingVertical: 12, borderTopWidth: i ? 1 : 0, borderTopColor: colors.border, opacity: pressed ? 0.75 : 1 }]}>
                    <Cover book={byId(d.bookId)} width={50} square={d.format === 'audio'} />
                    <View style={{ flex: 1, gap: 3 }}>
                      <T w="bold" numberOfLines={1}>{b.title}</T>
                      <T size={12} color={colors.text2}>{fileType(d)} · {size(d.mb)}</T>
                      <View style={[s.row, { gap: 4 }]}>
                        <Icon name={exp ? 'clock' : 'check'} size={14} color={exp ? colors.print : colors.ok} />
                        <T w="medium" size={12} color={exp ? colors.print : colors.ok} style={{ flexShrink: 1 }}>{lic}</T>
                      </View>
                    </View>
                    <IconButton name="trash" label={`حذف ${b.title} از حافظه دستگاه`} color={colors.text2} onPress={() => setDel(d)} />
                  </Pressable>
                );
              })}
            </Card>
            <Button title={expired ? `تمدید مجوزها (${fa(expired)} منقضی)` : 'تمدید مجوزها'} icon="clock" variant={expired ? 'primary' : 'outline'} onPress={renew} />
          </>
        ) : (
          <Empty icon="download" title="هنوز کتابی دانلود نکرده‌اید" sub="کتاب را از کتابخانه باز کنید و دکمه دانلود را بزنید تا بدون اینترنت هم در دسترس باشد."
            action="رفتن به کتابخانه" onAction={() => navigation.navigate('Tabs', { screen: 'Library' })} />
        )}

        <Pressable accessibilityRole="button" accessibilityLabel={`دستگاه‌های فعال، ${fa(devices.length)} از ${fa(MAX_DEVICES)}`} onPress={() => navigation.navigate('Devices')}
          style={({ pressed }) => [s.row, { gap: 12, padding: 14, borderRadius: 16, backgroundColor: colors.soft, opacity: pressed ? 0.75 : 1 }]}>
          <Icon name="devices" />
          <View style={{ flex: 1 }}>
            <T w="bold">دستگاه‌های فعال</T>
            <T size={12} color={colors.text2} numberOfLines={1}>{`${fa(devices.length)} از ${fa(MAX_DEVICES)}`} دستگاه مجاز{deviceNames ? ` · ${deviceNames}` : ''}</T>
          </View>
          <Icon name="cl" size={18} color={colors.text2} />
        </Pressable>
      </ScrollView>

      <Confirm visible={!!del} title="حذف از حافظه دستگاه" confirm="حذف" danger
        body={del ? `فایل «${byId(del.bookId).title}» از این دستگاه پاک می‌شود. کتاب در کتابخانه شما می‌ماند و هر زمان بخواهید دوباره دانلود می‌شود.` : undefined}
        onClose={() => setDel(null)}
        onConfirm={() => { if (del) { removeDownload(del.bookId, del.format); toast('فایل از حافظه دستگاه حذف شد', 'trash'); } }} />
    </SafeAreaView>
  );
}
