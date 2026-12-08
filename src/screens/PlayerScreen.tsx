// Audio player. Demo build: playback is simulated with a clock. Live build: expo-audio streams the
// chapters from the backend's short-lived signed URLs, with background audio + lock-screen controls
// (src/audio/engine.ts). Everything around it — position, chapters, speed, sleep timer, bookmarks,
// free-sample limit — is the same in both and persisted in the store.
import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Platform, Pressable, ScrollView, Share, View } from 'react-native';
import * as Clipboard from 'expo-clipboard';
import { SafeAreaView } from 'react-native-safe-area-context';
import { clock, colors, fa, faDate, price } from '../theme';
import { byId, Chapter, formatOf, PRINT_ONLY } from '../data/books';
import { Button, Cover, Empty, Icon, IconButton, ListRow, s, Sheet, T, useToast } from '../components/ui';
import { useStore } from '../state/store';
import { api, API, ApiError } from '../api';
import { usePlaybackEngine } from '../audio/engine';
import { downloadAudiobook, OFFLINE_AUDIO } from '../audio/offline';
import { getNetworkStateAsync, NetworkStateType } from 'expo-network';
import type { ScreenProps } from '../navigation';

const SPEEDS = [1, 1.2, 1.5, 2, 0.8];
const SAMPLE_SEC = 5 * 60;
const SLEEP = [0, 15, 30, 45, 60, -1]; // minutes; -1 = end of chapter
const sleepLabel = (m: number) => (m === 0 ? 'خاموش' : m === -1 ? 'پایان همین فصل' : `${fa(m)} دقیقه`);
const ON_DARK = '#FFFFFF', ON_DARK2 = '#B4B6BF', BG = '#1C1D2B';

export default function PlayerScreen({ route, navigation }: ScreenProps<'Player'>) {
  const book = byId(route.params.id);
  const toast = useToast();
  const { owns, libItem, updateProgress, bookmarks, addBookmark, removeBookmark, downloads, addDownload, removeDownload, settings, add, inCart } = useStore();
  const owned = owns(book.id, 'audio');
  const total = (book.audioMinutes ?? 0) * 60;
  const item = libItem(book.id, 'audio');
  const [startPos] = useState(() => (owned && item?.pos && item.pos < total ? item.pos : 0));
  const [sleep, setSleep] = useState(0);
  const [sleepLeft, setSleepLeft] = useState(0);
  const [sheet, setSheet] = useState<'sleep' | 'bookmarks' | 'more' | null>(null);
  const [barW, setBarW] = useState(1);

  const chapters = useMemo(() => (book.chapters ?? []).reduce<(Chapter & { start: number })[]>((acc, c) => {
    const prev = acc[acc.length - 1];
    return [...acc, { ...c, start: prev ? prev.start + prev.sec : 0 }];
  }, []), [book]);

  // a downloaded copy may play offline until its offline period ends (renewed whenever the app is online)
  const offlineUntil = downloads.find((d) => d.bookId === book.id && d.format === 'audio')?.expires ?? 0;
  const [dl, setDl] = useState<{ done: number; total: number } | null>(null);
  const [openedAt] = useState(() => Date.now());
  const engine = usePlaybackEngine({
    offlineAllowed: owned && offlineUntil > openedAt,
    bookId: book.id, title: book.title, artist: book.narrator || book.author, artwork: book.cover,
    chapters, limit: owned ? total : Math.min(SAMPLE_SEC, total), startPos,
    stopAtChapterEnd: !settings.autoNext || sleep === -1,
    onChapterStop: () => { if (sleep === -1) { setSleep(0); setSleepLeft(0); toast('تایمر خواب: پخش متوقف شد', 'moon'); } },
  });
  const { pos, playing, setPlaying, speed, setSpeed } = engine;
  // the free sample: the server's sample file in the live build, the first minutes in the demo
  const sampleSec = Math.min(engine.sampleSec ?? SAMPLE_SEC, total);
  const limit = owned ? total : sampleSec;
  const sampleLen = sampleSec < 60 ? `${fa(sampleSec)} ثانیه` : `${fa(Math.round(sampleSec / 60))} دقیقه`;
  const posRef = useRef(pos);
  useEffect(() => { posRef.current = pos; }, [pos]);
  const chIdx = Math.max(0, chapters.findIndex((c) => pos >= c.start && pos < c.start + c.sec));
  const ch = chapters[chIdx];
  const marks = bookmarks.filter((b) => b.bookId === book.id);
  const downloaded = downloads.some((d) => d.bookId === book.id && d.format === 'audio');

  // sleep timer countdown (minutes); «end of chapter» is handled by the engine
  const setPlayingRef = useRef(setPlaying);
  useEffect(() => { setPlayingRef.current = setPlaying; });
  useEffect(() => {
    if (!playing || sleep <= 0) return;
    const t = setInterval(() => {
      setSleepLeft((left) => {
        if (left > 1) return left - 1;
        setPlayingRef.current(false);
        setSleep(0);
        toast('تایمر خواب: پخش متوقف شد', 'moon');
        return 0;
      });
    }, 1000);
    return () => clearInterval(t);
  }, [playing, sleep, toast]);

  const startSleep = (m: number) => { setSleep(m); setSleepLeft(m > 0 ? m * 60 : 0); };

  // persist position: every 10 s while playing, on pause and when leaving
  const save = useRef(() => {});
  useEffect(() => {
    save.current = () => { if (owned && total) updateProgress(book.id, 'audio', { pos: Math.floor(posRef.current), progress: Math.min(100, Math.round((posRef.current / total) * 100)) }); };
  });
  useEffect(() => { if (!playing) save.current(); }, [playing]);
  useEffect(() => { const t = setInterval(() => save.current(), 10000); return () => { clearInterval(t); save.current(); }; }, []);

  if (!total) {
    return (
      <SafeAreaView style={s.screen}>
        <Empty icon="head" title="این کتاب نسخه صوتی ندارد" action="مشاهده کتاب" onAction={() => navigation.replace('Book', { id: book.id })} />
      </SafeAreaView>
    );
  }

  const seek = (sec: number) => engine.seek(Math.max(0, Math.min(limit, sec)));
  const sampleEnded = !owned && pos >= limit;
  const pct = (pos / total) * 100;
  const share = async () => {
    const url = `https://hyperketab.com/listen/${book.id}`;
    try {
      if (Platform.OS === 'web' && !(navigator as any).share) { await Clipboard.setStringAsync(url); toast('لینک کپی شد', 'copy'); return; }
      await Share.share({ message: `دارم «${book.title}» را در هایپر کتاب گوش می‌دهم:\n${url}`, url });
    } catch { /* cancelled */ }
  };
  // demo: simulated; live: the real chapter files into the app's private storage (not on the web)
  const canDownload = API.mock || OFFLINE_AUDIO;
  const toggleDownload = async () => {
    if (!owned) { toast('دانلود آفلاین بعد از خرید نسخه صوتی فعال می‌شود', 'lock'); return; }
    if (downloaded) { removeDownload(book.id, 'audio'); toast('از حافظه دستگاه حذف شد', 'trash'); return; }
    if (API.mock) { addDownload(book.id, 'audio'); toast(settings.wifiOnly ? 'دانلود با Wi‑Fi انجام شد؛ پخش آفلاین فعال است' : 'برای پخش آفلاین دانلود شد', 'download'); return; }
    if (dl) return;
    // Settings › «دانلود فقط با Wi‑Fi»: never use mobile data for a download
    if (settings.wifiOnly) {
      const net = await getNetworkStateAsync().catch(() => null);
      if (net?.type === NetworkStateType.CELLULAR) {
        toast('دانلود فقط با Wi‑Fi تنظیم شده است. به Wi‑Fi وصل شوید یا آن را در تنظیمات خاموش کنید.', 'download');
        return;
      }
    }
    setDl({ done: 0, total: 1 });
    try {
      const book_ = await downloadAudiobook(book.id, await api.audio(book.id), (done, total) => setDl({ done, total }));
      addDownload(book.id, 'audio', Math.max(1, Math.round(book_.bytes / 1048576)));
      toast('دانلود شد؛ بدون اینترنت هم پخش می‌شود', 'download');
    } catch (e) {
      toast(e instanceof ApiError || e instanceof Error ? e.message : 'دانلود ممکن نشد. دوباره تلاش کنید.', 'x');
    } finally {
      setDl(null);
    }
  };
  const buy = () => { if (!inCart(book.id, 'audio')) add(book.id, 'audio'); navigation.navigate('Tabs', { screen: 'Cart' }); };

  return (
    <SafeAreaView style={[s.screen, { backgroundColor: BG }]}>
      <ScrollView contentContainerStyle={{ flexGrow: 1 }}>
        <View style={[s.row, { justifyContent: 'space-between', padding: 10 }]}>
          <IconButton name="cd" label="بستن پخش‌کننده" color={ON_DARK} bg="rgba(255,255,255,0.08)" onPress={() => navigation.goBack()} />
          <View style={{ alignItems: 'center' }}><T size={11.5} color={ON_DARK2}>{owned ? 'در حال پخش از' : 'نمونه رایگان'}</T><T w="bold" size={13} color={ON_DARK}>{owned ? 'کتابخانه من' : `${sampleLen} اول کتاب`}</T></View>
          <IconButton name="dots" label="گزینه‌های بیشتر" color={ON_DARK} bg="rgba(255,255,255,0.08)" onPress={() => setSheet('more')} />
        </View>
        <View style={{ alignItems: 'center', paddingTop: 12 }}><Cover book={book} width={260} square radiusPx={12} /></View>
        <View style={{ paddingHorizontal: 28, paddingTop: 22 }}>
          <T w="extrabold" size={22} color={ON_DARK}>{book.title}</T>
          <T size={13} color={ON_DARK2}>{book.author}{book.narrator ? ` · راوی: ${book.narrator}` : ''}</T>
          {ch ? <T w="bold" size={12} color={ON_DARK} style={{ marginTop: 4 }}>{ch.title} – {clock(ch.sec)}</T> : null}
          {engine.loading ? <T size={12} color={ON_DARK2} style={{ marginTop: 6 }}>در حال آماده‌سازی پخش…</T> : null}
          {engine.error ? (
            <View style={[s.row, { gap: 10, marginTop: 10, padding: 10, borderRadius: 12, backgroundColor: 'rgba(255,255,255,0.08)' }]}>
              <Icon name="x" size={16} color={ON_DARK} />
              <T size={12.5} color={ON_DARK} style={{ flex: 1 }}>{engine.error}</T>
              <Button title="تلاش دوباره" small variant="outline" onPress={engine.retry} />
            </View>
          ) : null}
        </View>

        <View style={{ paddingHorizontal: 28, paddingTop: 16 }}>
          <View accessibilityRole="adjustable" accessibilityLabel="پیشرفت پخش" accessibilityValue={{ min: 0, max: Math.round(total), now: Math.round(pos), text: clock(pos) }}
            accessibilityActions={[{ name: 'increment' }, { name: 'decrement' }]}
            onAccessibilityAction={(e) => seek(pos + (e.nativeEvent.actionName === 'increment' ? 30 : -30))}
            onLayout={(e) => setBarW(e.nativeEvent.layout.width || 1)}
            onStartShouldSetResponder={() => true} onMoveShouldSetResponder={() => true}
            onResponderGrant={(e) => seek(total * (1 - e.nativeEvent.locationX / barW))}
            onResponderMove={(e) => seek(total * (1 - e.nativeEvent.locationX / barW))}
            style={{ height: 26, justifyContent: 'center' }}>
            <View pointerEvents="none" style={{ height: 6, borderRadius: 3, backgroundColor: 'rgba(255,255,255,0.18)', overflow: 'hidden' }}>
              {!owned ? <View style={{ position: 'absolute', top: 0, bottom: 0, right: 0, width: `${(limit / total) * 100}%`, backgroundColor: 'rgba(255,255,255,0.12)' }} /> : null}
              <View style={{ width: `${pct}%`, height: '100%', backgroundColor: ON_DARK, borderRadius: 3 }} />
            </View>
          </View>
          <View style={[s.row, { justifyContent: 'space-between' }]}><T size={12} color={ON_DARK2}>{clock(pos)}</T><T size={12} color={ON_DARK2}>−{clock(total - pos)}</T></View>
        </View>

        <View style={[s.row, { justifyContent: 'space-between', paddingHorizontal: 22, paddingTop: 10 }]}>
          <Pressable accessibilityRole="button" accessibilityLabel={`سرعت پخش ${fa(speed)} برابر`} onPress={() => setSpeed(SPEEDS[(SPEEDS.indexOf(speed) + 1) % SPEEDS.length])}
            style={{ width: 56, height: 44, borderRadius: 12, borderWidth: 1, borderColor: 'rgba(255,255,255,0.25)', alignItems: 'center', justifyContent: 'center' }}>
            <T w="bold" size={13} color={ON_DARK}>{fa(String(speed).replace('.', '٫'))}×</T>
          </Pressable>
          <IconButton name="fwd15" label="۱۵ ثانیه عقب" color={ON_DARK} size={56} onPress={() => seek(pos - 15)} />
          <Pressable accessibilityRole="button" accessibilityLabel={playing ? 'توقف' : 'پخش'} disabled={sampleEnded}
            onPress={() => { if (pos >= limit) seek(0); setPlaying(!playing); }}
            style={{ width: 78, height: 78, borderRadius: 39, backgroundColor: ON_DARK, alignItems: 'center', justifyContent: 'center', opacity: sampleEnded ? 0.4 : 1 }}>
            <Icon name={playing ? 'pause' : 'play'} size={30} color={BG} />
          </Pressable>
          <IconButton name="back15" label="۱۵ ثانیه جلو" color={ON_DARK} size={56} onPress={() => seek(pos + 15)} />
          <Pressable accessibilityRole="button" accessibilityLabel={`تایمر خواب: ${sleepLabel(sleep)}`} onPress={() => setSheet('sleep')}
            style={{ width: 56, height: 44, borderRadius: 12, borderWidth: 1, borderColor: sleep ? ON_DARK : 'rgba(255,255,255,0.25)', backgroundColor: sleep ? 'rgba(255,255,255,0.12)' : 'transparent', alignItems: 'center', justifyContent: 'center' }}>
            {sleep > 0 ? <T w="bold" size={11} color={ON_DARK}>{clock(sleepLeft)}</T> : <Icon name="moon" size={20} color={ON_DARK} />}
          </Pressable>
        </View>

        {!owned ? (
          <View style={{ margin: 22, marginBottom: 0, padding: 14, borderRadius: 14, backgroundColor: 'rgba(255,255,255,0.08)', gap: 10 }}>
            <T w="bold" color={ON_DARK}>{sampleEnded ? 'پایان نمونه رایگان' : `در حال شنیدن ${sampleLen} نمونه رایگان`}</T>
            <T size={12.5} color={ON_DARK2}>{PRINT_ONLY ? `نسخه کامل: ${book.audioDuration}` : `نسخه کامل: ${book.audioDuration} – ${price(formatOf(book, 'audio')?.price ?? 0)} تومان`}</T>
            {PRINT_ONLY
              ? <T size={12.5} color={ON_DARK2}>نسخه کامل به‌زودی در اپلیکیشن</T>
              : <Button title={inCart(book.id, 'audio') ? 'مشاهده سبد خرید' : 'خرید نسخه کامل'} icon="bag" small onPress={buy} />}
          </View>
        ) : null}

        <View style={{ flex: 1, minHeight: 20 }} />
        <View style={{ backgroundColor: colors.card, borderTopLeftRadius: 24, borderTopRightRadius: 24, padding: 18, paddingBottom: 26, gap: 4, marginTop: 20 }}>
          <View style={{ width: 40, height: 5, borderRadius: 3, backgroundColor: colors.borderStrong, alignSelf: 'center', marginBottom: 6 }} />
          <View style={[s.row, { justifyContent: 'space-between' }]}>
            <View>
              <T w="extrabold" size={16}>فصل‌ها <T size={12} color={colors.text2}>({fa(chapters.length)})</T></T>
              {dl ? <T size={12} color={colors.text2}>در حال دانلود فصل {fa(Math.min(dl.done + 1, dl.total))} از {fa(dl.total)}…</T> : null}
            </View>
            <View style={s.row}>
              {canDownload ? <IconButton name="download" label={downloaded ? 'حذف دانلود' : 'دانلود برای پخش آفلاین'} color={downloaded ? colors.ok : colors.ink} onPress={toggleDownload} /> : null}
              <IconButton name="bookmark" label="نشانک‌ها" badge={marks.length ? fa(marks.length) : undefined} onPress={() => setSheet('bookmarks')} />
            </View>
          </View>
          {chapters.map((c, i) => {
            const on = i === chIdx, locked = !owned && c.start >= limit;
            return (
              <Pressable key={c.n} accessibilityRole="button" accessibilityLabel={`${c.title}${locked ? '، قفل' : ''}`} disabled={locked}
                onPress={() => { seek(c.start); setPlaying(true); }}
                style={[s.row, { gap: 12, padding: 8, minHeight: 44, borderRadius: 12, backgroundColor: on ? colors.audioTint : 'transparent', opacity: locked ? 0.45 : 1 }]}>
                <T color={on ? colors.audio : colors.text2} style={{ width: 22 }}>{fa(c.n)}</T>
                <T w={on ? 'bold' : 'regular'} color={on ? colors.audio : colors.ink} style={{ flex: 1 }}>{c.title}</T>
                {locked ? <Icon name="lock" size={16} color={colors.text2} /> : on && playing ? <Icon name="pause" size={14} color={colors.audio} /> : null}
                <T size={12} color={on ? colors.audio : colors.text2}>{clock(c.sec)}</T>
              </Pressable>
            );
          })}
        </View>
      </ScrollView>

      <Sheet visible={sheet === 'sleep'} onClose={() => setSheet(null)} title="تایمر خواب">
        {SLEEP.map((m) => (
          <Pressable key={m} accessibilityRole="radio" accessibilityState={{ checked: sleep === m }} onPress={() => { startSleep(m); setSheet(null); if (m) toast(`تایمر خواب: ${sleepLabel(m)}`, 'moon'); }}
            style={[s.row, { minHeight: 50, borderBottomWidth: 1, borderBottomColor: colors.border }]}>
            <T w={sleep === m ? 'bold' : 'regular'} color={sleep === m ? colors.red : colors.ink} style={{ flex: 1 }}>{sleepLabel(m)}</T>
            {sleep === m ? <Icon name="check" color={colors.red} /> : null}
          </Pressable>
        ))}
      </Sheet>

      <Sheet visible={sheet === 'bookmarks'} onClose={() => setSheet(null)} title="نشانک‌ها"
        footer={<Button title={`نشانک در ${clock(pos)}`} icon="bookmark" onPress={() => { addBookmark(book.id, pos); toast('نشانک اضافه شد', 'bookmark'); }} />}>
        {marks.length ? marks.map((b, i) => (
          <ListRow key={b.id} first={!i} icon="bookmarkf" label={`${clock(b.sec)} – ${chapters.find((c) => b.sec >= c.start && b.sec < c.start + c.sec)?.title ?? ''}`} sub={faDate(b.at)}
            onPress={() => { seek(b.sec); setSheet(null); }} right={<IconButton name="trash" label="حذف نشانک" color={colors.text2} onPress={() => removeBookmark(b.id)} />} />
        )) : <T color={colors.text2} style={{ textAlign: 'center', padding: 16 }}>هنوز نشانکی نگذاشته‌اید. هر جا خواستید برگردید، نشانک بگذارید.</T>}
      </Sheet>

      <Sheet visible={sheet === 'more'} onClose={() => setSheet(null)} title={book.title}>
        <ListRow first icon="ebook" label="صفحه کتاب" sub="نسخه‌ها، توضیحات و نظرها" onPress={() => { setSheet(null); navigation.navigate('Book', { id: book.id }); }} />
        <ListRow icon="share" label="اشتراک‌گذاری" onPress={() => { setSheet(null); share(); }} />
        {canDownload ? <ListRow icon="download" label={downloaded ? 'حذف از دانلودها' : 'دانلود برای پخش آفلاین'} onPress={() => { setSheet(null); toggleDownload(); }} /> : null}
        <ListRow icon="clock" label="سرعت پخش" sub={`${fa(String(speed).replace('.', '٫'))} برابر`} onPress={() => setSpeed(SPEEDS[(SPEEDS.indexOf(speed) + 1) % SPEEDS.length])} />
      </Sheet>
    </SafeAreaView>
  );
}
