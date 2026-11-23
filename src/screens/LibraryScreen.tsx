import React, { useMemo, useState } from 'react';
import { Pressable, ScrollView, View } from 'react-native';
import { useNavigation } from '@react-navigation/native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, fa, isDark } from '../theme';
import { byId } from '../data/books';
import { Button, Cover, Empty, Icon, IconButton, Progress, s, Segmented, Sheet, T } from '../components/ui';
import { lastOpened, LibItem, useStore } from '../state/store';
import { Appear, PressScale } from '../components/motion';

const TABS = ['همه', 'الکترونیک', 'صوتی', 'تمام‌شده'];
const SORT = [
  { k: 'recent', label: 'آخرین مطالعه' },
  { k: 'added', label: 'تاریخ خرید' },
  { k: 'title', label: 'عنوان' },
] as const;
type Sort = (typeof SORT)[number]['k'];

const fileLabel = (it: LibItem) => (it.format === 'audio' ? 'صوتی' : byId(it.bookId).formats.find((f) => f.key === 'ebook')?.meta.split(' ')[0] ?? 'EPUB');

export default function LibraryScreen() {
  const nav = useNavigation<any>();
  const { library, loggedIn, downloads } = useStore();
  const [tab, setTab] = useState('همه');
  const [sort, setSort] = useState<Sort>('recent');
  const [sortOpen, setSortOpen] = useState(false);

  const items = useMemo(() => {
    const f = library.filter((i) => tab === 'همه' || (tab === 'صوتی' ? i.format === 'audio' : tab === 'الکترونیک' ? i.format === 'ebook' : i.progress >= 100));
    return f.sort((a, b) => (sort === 'title' ? byId(a.bookId).title.localeCompare(byId(b.bookId).title, 'fa') : sort === 'added' ? b.addedAt - a.addedAt : (b.lastAt ?? 0) - (a.lastAt ?? 0)));
  }, [library, tab, sort]);
  const reading = lastOpened(library, 'ebook');
  const listening = lastOpened(library, 'audio');
  const open = (it: LibItem) => nav.navigate(it.format === 'audio' ? 'Player' : 'Reader', { id: it.bookId });

  if (!loggedIn) {
    return (
      <SafeAreaView style={s.screen} edges={['top']}>
        <View style={{ paddingHorizontal: 16, paddingTop: 8 }}><T w="extrabold" size={26} accessibilityRole="header">کتابخانه من</T></View>
        <Empty icon="library" title="برای دیدن کتاب‌هایتان وارد شوید" sub="کتاب‌های الکترونیک و صوتی خریداری‌شده روی همه دستگاه‌های شما در دسترس‌اند." action="ورود یا ثبت‌نام" onAction={() => nav.navigate('Login')} />
      </SafeAreaView>
    );
  }

  return (
    <SafeAreaView style={s.screen} edges={['top']}>
      <ScrollView contentContainerStyle={{ paddingBottom: 28, flexGrow: 1 }}>
        <View style={[s.row, { justifyContent: 'space-between', paddingHorizontal: 16, paddingTop: 8 }]}>
          <T w="extrabold" size={26} accessibilityRole="header">کتابخانه من</T>
          <View style={s.row}>
            <IconButton name="download" label="دانلودهای آفلاین" badge={downloads.length ? fa(downloads.length) : undefined} onPress={() => nav.navigate('Offline')} />
            <IconButton name="search" label="جستجو در کتابخانه" onPress={() => nav.navigate('Search', { scope: 'library' })} />
          </View>
        </View>
        {!library.length ? (
          <Empty icon="library" title="کتابخانه شما خالی است" sub="کتاب‌های الکترونیک و صوتی که بخرید، بلافاصله اینجا هستند." action="مشاهده کتاب‌ها" onAction={() => nav.navigate('Tabs', { screen: 'Home' })} />
        ) : (
          <>
            <View style={{ paddingHorizontal: 16, paddingTop: 6 }}><Segmented items={TABS} value={tab} onChange={setTab} /></View>

            {reading && tab !== 'صوتی' && tab !== 'تمام‌شده' ? (
              <Pressable accessibilityRole="link" onPress={() => open(reading)} style={({ pressed }) => ({ margin: 16, marginBottom: 0, padding: 16, borderRadius: 20, backgroundColor: '#1C1917', flexDirection: 'row', gap: 16, opacity: pressed ? 0.92 : 1, borderWidth: isDark ? 1 : 0, borderColor: colors.border })}>
                <Cover book={byId(reading.bookId)} width={92} />
                <View style={{ flex: 1, justifyContent: 'center', gap: 4 }}>
                  <T w="medium" size={12} color={colors.onDark2}>ادامه مطالعه · {fileLabel(reading)} امن</T>
                  <T w="extrabold" size={18} color={colors.onDark}>{byId(reading.bookId).title}</T>
                  <T size={12.5} color={colors.onDark2}>{byId(reading.bookId).author}</T>
                  <View style={[s.row, { gap: 8, marginTop: 4 }]}><Progress value={reading.progress} color="#fff" track="rgba(255,255,255,0.18)" /><T w="bold" size={12} color={colors.onDark}>{fa(reading.progress)}٪</T></View>
                  <View style={{ alignSelf: 'flex-start', marginTop: 6, backgroundColor: '#fff', borderRadius: 10, paddingHorizontal: 14, paddingVertical: 7 }}><T w="bold" size={13} color="#1F1F24">{reading.page ? `ادامه از صفحه ${fa(reading.page)}` : 'ادامه مطالعه'}</T></View>
                </View>
              </Pressable>
            ) : null}

            {listening && tab !== 'الکترونیک' && tab !== 'تمام‌شده' ? (
              <Pressable accessibilityRole="link" onPress={() => open(listening)} style={({ pressed }) => [s.row, { marginHorizontal: 16, marginTop: 12, gap: 12, padding: 12, borderRadius: 16, backgroundColor: pressed ? colors.soft2 : colors.soft }]}>
                <Cover book={byId(listening.bookId)} width={46} square />
                <View style={{ flex: 1 }}>
                  <T size={11} color={colors.text2}>در حال شنیدن</T>
                  <T w="bold" size={13} numberOfLines={1}>{byId(listening.bookId).title}</T>
                  <T w="bold" size={11} color={colors.audio}>{remaining(listening)}</T>
                </View>
                <View style={{ width: 40, height: 40, borderRadius: 20, backgroundColor: colors.ink, alignItems: 'center', justifyContent: 'center' }}><Icon name="play" size={16} color={colors.bg} /></View>
              </Pressable>
            ) : null}

            <View style={[s.row, { justifyContent: 'space-between', paddingHorizontal: 16, paddingTop: 22, paddingBottom: 10 }]}>
              <T w="extrabold" size={17}>{tab === 'همه' ? 'همه کتاب‌ها' : tab} <T size={13} color={colors.text2}>({fa(items.length)})</T></T>
              <Pressable accessibilityRole="button" onPress={() => setSortOpen(true)} style={[s.row, { gap: 4, minHeight: 40 }]}>
                <T w="bold" size={13} color={colors.text2}>{SORT.find((x) => x.k === sort)!.label}</T><Icon name="cd" size={16} color={colors.text2} />
              </Pressable>
            </View>
            {items.length ? (
              <View style={{ flexDirection: 'row', flexWrap: 'wrap', paddingHorizontal: 10 }}>
                {items.map((it, idx) => {
                  const b = byId(it.bookId), audio = it.format === 'audio';
                  const offline = downloads.some((d) => d.bookId === it.bookId && d.format === it.format);
                  return (
                    <Appear key={it.bookId + it.format} delay={idx * 40} style={{ width: '33.33%' }}><PressScale scaleTo={0.95} accessibilityRole="link" accessibilityLabel={`${b.title} · ${audio ? 'صوتی' : 'الکترونیک'}`} onPress={() => open(it)} style={{ padding: 6, gap: 6 }}>
                      <View>
                        <Cover book={b} width="100%" />
                        <View style={{ position: 'absolute', top: 6, left: 6, height: 22, minWidth: 22, paddingHorizontal: 5, borderRadius: 6, backgroundColor: 'rgba(28,25,23,0.78)', alignItems: 'center', justifyContent: 'center', flexDirection: 'row', gap: 3 }}>
                          <Icon name={audio ? 'head' : 'ebook'} size={13} color="#fff" />
                          {!audio && fileLabel(it) === 'PDF' ? <T w="bold" size={9.5} color="#fff" style={{ lineHeight: 14 }}>PDF</T> : null}
                        </View>
                        {offline ? <View style={{ position: 'absolute', bottom: 6, right: 6, width: 24, height: 24, borderRadius: 12, backgroundColor: 'rgba(0,0,0,0.6)', alignItems: 'center', justifyContent: 'center' }}><Icon name="download" size={13} color="#fff" /></View> : null}
                      </View>
                      <T w="bold" size={12.5} numberOfLines={1}>{b.title}</T>
                      <View style={[s.row, { gap: 6 }]}>
                        <Progress value={it.progress} height={4} color={it.progress >= 100 ? colors.ok : colors.red} track={colors.border} />
                        <T w="bold" size={10.5} color={colors.text2}>{it.progress === 0 ? 'تازه' : it.progress >= 100 ? 'تمام' : fa(it.progress) + '٪'}</T>
                      </View>
                    </PressScale></Appear>
                  );
                })}
              </View>
            ) : (
              <T color={colors.text2} style={{ textAlign: 'center', padding: 32 }}>کتابی در این بخش نیست.</T>
            )}
          </>
        )}
      </ScrollView>

      <Sheet visible={sortOpen} onClose={() => setSortOpen(false)} title="مرتب‌سازی کتابخانه" footer={<Button title="بستن" variant="outline" onPress={() => setSortOpen(false)} />}>
        {SORT.map((x) => (
          <Pressable key={x.k} accessibilityRole="radio" accessibilityState={{ checked: sort === x.k }} onPress={() => { setSort(x.k); setSortOpen(false); }}
            style={[s.row, { minHeight: 50, borderBottomWidth: 1, borderBottomColor: colors.border }]}>
            <T w={sort === x.k ? 'bold' : 'regular'} color={sort === x.k ? colors.red : colors.ink} style={{ flex: 1 }}>{x.label}</T>
            {sort === x.k ? <Icon name="check" color={colors.red} /> : null}
          </Pressable>
        ))}
      </Sheet>
    </SafeAreaView>
  );
}

function remaining(it: LibItem) {
  const total = (byId(it.bookId).audioMinutes ?? 0) * 60;
  const left = Math.max(0, total - (it.pos ?? 0));
  const h = Math.floor(left / 3600), m = Math.round((left % 3600) / 60);
  return fa(`${h ? `${h} ساعت ` : ''}${m} دقیقه مانده`);
}
