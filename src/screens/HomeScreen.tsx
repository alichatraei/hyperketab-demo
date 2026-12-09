import React, { useEffect, useRef, useState } from 'react';
import { Linking, Platform, ScrollView, useWindowDimensions, View } from 'react-native';
import { Image } from 'expo-image';
import { Appear, PressScale } from '../components/motion';
import { useNavigation } from '@react-navigation/native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, fa, isDark, price } from '../theme';
import { bestsellers, Book, BOOKS, byId, catalogFormats, CATEGORIES, discounted, FormatKey, lowestPrice, newest, sortBooks } from '../data/books';
import { BookCard, CatIcon, Chip, Cover, HRow, Icon, IconButton, Logo, Progress, s, Section, T } from '../components/ui';
import { lastOpened, LibItem, useStore } from '../state/store';
import { API, HomeBanner, HomeLink, HomeRow, HomeSlide, HomeSlot } from '../api';
import { useHome } from '../api/home';

const FILTERS: { k: 'all' | FormatKey; label: string }[] = [
  { k: 'all', label: 'همه' },
  { k: 'ebook', label: 'الکترونیک' },
  { k: 'audio', label: 'صوتی' },
  { k: 'print', label: 'چاپی' },
];

const isIosBrowser = () =>
  Platform.OS === 'web' && typeof navigator !== 'undefined' && /iPhone|iPad/.test(navigator.userAgent) && !(window.navigator as any).standalone;

const greeting = () => {
  const h = new Date().getHours();
  return h < 5 ? 'شب بخیر' : h < 12 ? 'صبح بخیر' : h < 16 ? 'ظهر بخیر' : h < 20 ? 'عصر بخیر' : 'شب بخیر';
};

type Slide = { key: string; bg: string; kicker: string; title: string; cta: string; books: Book[]; square?: boolean; onPress: () => void };

/** Three covers fanned out like books on a table. */
function Fan({ books, square }: { books: Book[]; square?: boolean }) {
  const w = square ? 58 : 56;
  return (
    <View style={{ width: 128, height: 140, alignItems: 'center', justifyContent: 'flex-end' }} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
      {books.slice(0, 3).map((b, i) => (
        <View key={b.id} style={{ position: 'absolute', bottom: i === 1 ? 14 : 4, left: 64 - w / 2 + (i - 1) * 34, transform: [{ rotate: `${(i - 1) * 9}deg` }], zIndex: i === 1 ? 2 : 1 }}>
          <Cover book={b} width={i === 1 ? w + 10 : w} square={square} radiusPx={4} />
        </View>
      ))}
    </View>
  );
}

/** One page of the top slider, drawn at the slider's width. */
type Panel = { key: string; render: (w: number) => React.ReactNode };

/** The built-in slides, shown while the admin has put none in the slider. */
const promoPanel = (sl: Slide): Panel => ({
  key: sl.key,
  render: (W) => (
    <PressScale accessibilityRole="link" accessibilityLabel={`${sl.kicker}: ${sl.title}`} onPress={sl.onPress}
      style={({ pressed }) => ({ width: W, height: 184, borderRadius: 20, backgroundColor: sl.bg, borderWidth: isDark ? 1 : 0, borderColor: colors.border, flexDirection: 'row', alignItems: 'center', paddingHorizontal: 20, overflow: 'hidden', opacity: pressed ? 0.92 : 1 })}>
      <View style={{ flex: 1, gap: 6, alignItems: 'flex-start' }}>
        <T w="bold" size={12} color="rgba(255,255,255,0.7)">{sl.kicker}</T>
        <T w="extrabold" size={19} color="#fff" style={{ lineHeight: 30 }}>{sl.title}</T>
        <View style={[s.row, { gap: 4, marginTop: 6, backgroundColor: '#fff', borderRadius: 99, paddingHorizontal: 14, height: 34 }]}>
          <T w="bold" size={13} color="#1C1917">{sl.cta}</T>
          <Icon name="cl" size={14} color="#1C1917" />
        </View>
      </View>
      <Fan books={sl.books} square={sl.square} />
    </PressScale>
  ),
});

/** An admin banner: the picture fills a rounded frame; with a link it opens a book, a category or a web page. */
function BannerImage({ item, width, height, radius, go }: { item: HomeSlide; width: number; height: number; radius: number; go: (l: HomeLink) => void }) {
  const label = item.title || 'بنر';
  return (
    <PressScale scaleTo={0.985} disabled={!item.link} accessibilityRole={item.link ? 'link' : 'image'} accessibilityLabel={label} onPress={() => go(item.link)}
      style={({ pressed }) => ({ width, height, borderRadius: radius, overflow: 'hidden', backgroundColor: colors.soft, borderWidth: isDark ? 1 : 0, borderColor: colors.border, opacity: pressed ? 0.92 : 1 })}>
      <Image source={{ uri: item.image }} style={{ width: '100%', height: '100%' }} contentFit="cover" cachePolicy="memory-disk" accessibilityIgnoresInvertColors />
    </PressScale>
  );
}

function Promo({ panels }: { panels: Panel[] }) {
  const { width } = useWindowDimensions();
  const W = Math.min(width, 560) - 32;
  const [i, setI] = useState(0);
  // Which banner is showing = the one whose on-screen centre is nearest the screen centre, measured after
  // scrolling settles. Screen positions mean the same on web, iOS and Android; RTL scroll offsets do not.
  const slideRefs = useRef<(React.ComponentRef<typeof View> | null)[]>([]);
  const settle = useRef<ReturnType<typeof setTimeout> | null>(null);
  const measure = () => {
    const dist = slideRefs.current.map((r) => new Promise<number>((res) => (r ? r.measureInWindow((x, _y, w) => res(Math.abs(x + w / 2 - width / 2))) : res(Infinity))));
    Promise.all(dist).then((d) => setI(d.reduce((best, v, k) => (v < d[best] ? k : best), 0)));
  };
  const onScroll = () => {
    if (settle.current) clearTimeout(settle.current);
    settle.current = setTimeout(measure, 90);
  };
  useEffect(() => () => { if (settle.current) clearTimeout(settle.current); }, []);
  if (!panels.length) return null;
  return (
    <View style={{ paddingTop: 20, gap: 12 }}>
      <ScrollView horizontal showsHorizontalScrollIndicator={false} snapToInterval={W + 12} decelerationRate="fast" disableIntervalMomentum
        onScroll={onScroll} scrollEventThrottle={32} contentContainerStyle={{ paddingHorizontal: 16, gap: 12 }}>
        {panels.map((p, k) => (
          <View key={p.key} ref={(el) => { slideRefs.current[k] = el; }} collapsable={false}>
            {p.render(W)}
          </View>
        ))}
      </ScrollView>
      {panels.length > 1 ? (
        <View style={[s.row, { justifyContent: 'center', gap: 6 }]} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
          {panels.map((p, k) => <View key={p.key} style={{ width: k === i ? 18 : 6, height: 6, borderRadius: 3, backgroundColor: k === i ? colors.ink : colors.soft2 }} />)}
        </View>
      ) : null}
    </View>
  );
}

function ContinueCard({ it, onPress, width }: { it: LibItem; onPress: () => void; width: number }) {
  const b = byId(it.bookId), audio = it.format === 'audio';
  return (
    <PressScale accessibilityRole="link" accessibilityLabel={`${audio ? 'ادامه شنیدن' : 'ادامه مطالعه'} ${b.title}، ${fa(it.progress)} درصد`} onPress={onPress}
      style={({ pressed }) => [s.row, { width, gap: 12, padding: 12, borderRadius: 16, backgroundColor: pressed ? colors.soft2 : colors.soft }]}>
      <Cover book={b} width={48} square={audio} radiusPx={4} />
      <View style={{ flex: 1, gap: 3 }}>
        <T size={12} color={colors.text2}>{audio ? 'ادامه شنیدن' : it.page ? `ادامه مطالعه · صفحه ${fa(it.page)}` : 'ادامه مطالعه'}</T>
        <T w="bold" size={15} numberOfLines={1}>{b.title}</T>
        <View style={[s.row, { gap: 8, marginTop: 4 }]}>
          <Progress value={it.progress} color={audio ? colors.audio : colors.red} />
          <T w="medium" size={12} color={colors.text2}>{fa(it.progress)}٪</T>
        </View>
      </View>
      <View style={{ width: 40, height: 40, borderRadius: 20, backgroundColor: colors.ink, alignItems: 'center', justifyContent: 'center' }}>
        <Icon name={audio ? 'play' : 'ebook'} size={18} color={colors.bg} />
      </View>
    </PressScale>
  );
}

export default function HomeScreen() {
  const nav = useNavigation<any>();
  const { width } = useWindowDimensions();
  const { library, notifs, favorites, loggedIn, user, shippingRules } = useStore();
  const [filter, setFilter] = useState<'all' | FormatKey>('all');
  const fit = (list: Book[]) => list.filter((b) => filter === 'all' || b.formats.some((f) => f.key === filter));
  const open = (id: string) => nav.navigate('Book', { id });
  // opened from here: Categories shows a back button to Home
  const toCats = (p: object) => nav.navigate('Tabs', { screen: 'Categories', params: { ...p, from: 'home' } });
  const cats = (p: object) => toCats({ ...p, fmt: filter === 'all' ? undefined : filter });
  const unread = notifs.filter((n) => !n.read).length;
  const home = useHome();
  const W = Math.min(width, 560) - 32;

  // admin banners: a book link only while the book is in the catalogue (byId would fall back to another book)
  const linkOk = (l: HomeLink) => l?.type !== 'book' || BOOKS.some((b) => b.id === l.id);
  const go = (l: HomeLink) => {
    if (!l) return;
    if (l.type === 'book') { if (linkOk(l)) open(l.id); }
    else if (l.type === 'category') cats({ cat: l.name });
    else Linking.openURL(l.url).catch(() => {});
  };
  const banner = (it: HomeBanner) => (
    <View key={it.id} style={{ paddingHorizontal: 16, paddingTop: 32 }}>
      <BannerImage item={it} width={W} height={Math.round(W / Math.min(Math.max(it.ratio ?? 3, 1), 5))} radius={16} go={go} />
    </View>
  );
  // a category's best sellers; rows above the format chips (slot 1) ignore them
  const row = (it: HomeRow, filtered: boolean) => {
    const list = (filtered ? fit : (l: Book[]) => l)(sortBooks(BOOKS.filter((b) => b.category === it.category.name), 'popular')).slice(0, 10);
    return list.length ? (
      <Section key={it.id} title={it.title} onAction={() => cats({ cat: it.category.name })}>
        <HRow>{list.map((b) => <BookCard key={b.id} book={b} width={124} onPress={() => open(b.id)} />)}</HRow>
      </Section>
    ) : null;
  };
  const slot = (k: HomeSlot) => home.slots[k].map((it) => (it.kind === 'books' ? row(it, k !== 'slot1') : linkOk(it.link) ? banner(it) : null));

  // «پیشنهاد برای شما»: books in the categories the user reads or likes, not already owned.
  const likedCats = new Set([...library.map((l) => byId(l.bookId).category), ...favorites.map((f) => byId(f).category)]);
  const owned = new Set(library.map((l) => l.bookId));
  const forYou = fit(sortBooks(BOOKS.filter((b) => !owned.has(b.id) && likedCats.has(b.category)), 'rating')).slice(0, 8);
  const reading = loggedIn ? lastOpened(library, 'ebook') : undefined;
  const continuing = loggedIn ? [reading, lastOpened(library, 'audio')].filter((x): x is LibItem => !!x) : [];
  const audioBooks = sortBooks(BOOKS.filter((b) => b.audioDuration && b.formats.some((f) => f.key === 'audio')), 'popular').slice(0, 8);
  // format chips only for formats on sale, and only when there is more than one to choose from
  const formats = catalogFormats();
  const filters = formats.length > 1 ? FILTERS.filter((f) => f.k === 'all' || formats.includes(f.k)) : [];

  // free-shipping banner text follows the offers set in the admin panel
  const amountOffer = shippingRules.offers.find((o) => o.active && o.type === 'amount');
  const countOffer = shippingRules.offers.find((o) => o.active && o.type === 'count');
  const shipTitle = amountOffer
    ? `ارسال رایگان برای\nخریدهای بالای ${fa(Math.round(amountOffer.threshold / 1000))} هزار`
    : countOffer ? `ارسال رایگان با خرید\n${fa(countOffer.threshold)} کتاب چاپی` : 'ارسال سریع\nکتاب‌های چاپی';
  // live: no demo coupon / hand-picked ids — the banners use whatever the catalogue has
  const printBooks = API.mock ? [byId('3'), byId('13'), byId('15')] : sortBooks(BOOKS.filter((b) => b.formats.some((f) => f.key === 'print')), 'popular').slice(0, 3);
  const sale = discounted();
  const slides: Slide[] = [
    ...(sale.length ? [{ key: 'sale', bg: '#1C1917', kicker: API.mock ? 'جشنواره پاییزی' : 'تخفیف‌ها', title: API.mock ? 'تا ۴۰٪ تخفیف\nکتاب‌های الکترونیک' : 'کتاب‌های\nتخفیف‌دار', cta: 'مشاهده تخفیف‌ها', books: sale.slice(0, 3), onPress: () => toCats(API.mock ? { discount: true, fmt: 'ebook' } : { discount: true }) }] : []),
    API.mock
      ? { key: 'audio', bg: '#2E2250', kicker: 'کتاب صوتی · کد AUDIO20', title: '۲۰٪ تخفیف همه\nکتاب‌های صوتی', cta: 'دریافت کد', books: [byId('9'), byId('6'), byId('14')], square: true, onPress: () => nav.navigate('Coupons') }
      : { key: 'audio', bg: '#2E2250', kicker: 'کتاب صوتی', title: 'با صدای راویان\nحرفه‌ای بشنوید', cta: 'کتاب‌های صوتی', books: audioBooks.slice(0, 3), square: true, onPress: () => toCats({ fmt: 'audio' }) },
    { key: 'ship', bg: '#5A2E1B', kicker: 'کتاب چاپی', title: shipTitle, cta: 'کتاب‌های چاپی', books: printBooks, onPress: () => toCats({ fmt: 'print' }) },
  ].filter((x) => x.books.length > 0);
  // the admin's slider replaces the built-in slides
  const adminSlides = home.slider.filter((sl) => linkOk(sl.link));
  const panels: Panel[] = adminSlides.length
    ? adminSlides.map((sl) => ({ key: 'a' + sl.id, render: (w: number) => <BannerImage item={sl} width={w} height={Math.round(w / 2)} radius={20} go={go} /> }))
    : slides.map(promoPanel);

  return (
    <SafeAreaView style={s.screen} edges={['top']}>
      <ScrollView contentContainerStyle={{ paddingBottom: 36 }}>
        <View style={[s.row, { justifyContent: 'space-between', paddingHorizontal: 12, paddingTop: 4, minHeight: 52 }]}>
          <View style={[s.row, { gap: 8, paddingHorizontal: 4 }]} accessibilityRole="header" accessibilityLabel="هایپر کتاب">
            <Logo size={32} />
            <T w="extrabold" size={19}>هایپر <T w="extrabold" size={19} color={colors.red}>کتاب</T></T>
          </View>
          <IconButton name="bell" label={unread ? `اعلان‌ها، ${fa(unread)} خوانده‌نشده` : 'اعلان‌ها'} badge={unread ? fa(unread) : undefined} onPress={() => nav.navigate('Notifications')} />
        </View>

        {loggedIn && user?.name ? (
          <Appear style={{ paddingHorizontal: 16, paddingTop: 2, paddingBottom: 10 }}>
            <T w="extrabold" size={22} style={{ lineHeight: 34 }}>{greeting()}، {user.name.split(' ')[0]}</T>
            <T size={14} color={colors.text2}>{reading ? `«${byId(reading.bookId).title}» منتظر شماست.` : 'امروز چه می‌خوانید؟'}</T>
          </Appear>
        ) : null}

        <View style={{ paddingHorizontal: 16, paddingTop: 4 }}>
          <PressScale scaleTo={0.985} accessibilityRole="search" accessibilityLabel="جستجوی کتاب، نویسنده یا ناشر" onPress={() => nav.navigate('Search')}
            style={({ pressed }) => [s.row, { gap: 10, height: 46, paddingHorizontal: 14, backgroundColor: pressed ? colors.soft2 : colors.soft, borderRadius: 12 }]}>
            <Icon name="search" size={19} color={colors.text2} />
            <T color={colors.muted} size={14.5} style={{ flex: 1 }}>کتاب، نویسنده، ناشر…</T>
          </PressScale>
        </View>

        {isIosBrowser() ? (
          <PressScale accessibilityRole="link" onPress={() => nav.navigate('Install')} style={[s.row, { marginHorizontal: 16, marginTop: 12, paddingVertical: 10, gap: 10 }]}>
            <Icon name="iosshare" size={20} color={colors.text2} />
            <T size={13.5} color={colors.text2} style={{ flex: 1 }}>هایپر کتاب را روی صفحه اصلی آیفون نصب کنید</T>
            <T w="bold" size={13.5} color={colors.red}>نصب</T>
          </PressScale>
        ) : null}

        <Appear delay={60}><Promo key={panels.map((p) => p.key).join()} panels={panels} /></Appear>

        {continuing.length ? (
          <Appear delay={120} style={{ paddingTop: 28, gap: 12 }}>
            <T w="extrabold" size={19} style={{ paddingHorizontal: 16 }} accessibilityRole="header">ادامه بدهید</T>
            <HRow gap={10}>
              {continuing.map((it) => (
                <ContinueCard key={it.bookId + it.format} it={it} width={continuing.length > 1 ? Math.min(width - 56, 320) : Math.min(width, 560) - 32}
                  onPress={() => nav.navigate(it.format === 'audio' ? 'Player' : 'Reader', { id: it.bookId })} />
              ))}
            </HRow>
          </Appear>
        ) : null}

        <Appear delay={180}>
        <Section title="دسته‌بندی‌ها" onAction={() => cats({})}>
          <HRow gap={6}>
            {CATEGORIES.map((c) => (
              <PressScale key={c.key} accessibilityRole="link" accessibilityLabel={`دسته ${c.name}`} onPress={() => cats({ cat: c.name })}
                style={({ pressed }) => ({ alignItems: 'center', gap: 8, width: 72, opacity: pressed ? 0.7 : 1 })}>
                <CatIcon k={c.key} tile={64} size={40} />
                <T w="medium" size={12.5}>{c.name}</T>
              </PressScale>
            ))}
          </HRow>
        </Section>
        </Appear>

        {slot('slot1')}

        {filters.length ? (
          <Appear delay={240} style={{ paddingTop: 28 }}>
            <HRow gap={8}>
              {filters.map((f) => <Chip key={f.k} label={f.label} active={filter === f.k} onPress={() => setFilter(f.k)} />)}
            </HRow>
          </Appear>
        ) : null}

        {forYou.length ? (
          <Appear delay={300}><Section title="پیشنهاد برای شما" sub="بر اساس کتابخانه و علاقه‌مندی‌هایتان" onAction={() => cats({ sort: 'rating' })}>
            <HRow>{forYou.map((b) => <BookCard key={b.id} book={b} width={124} onPress={() => open(b.id)} />)}</HRow>
          </Section></Appear>
        ) : null}

        <Section title="پرفروش‌های هفته" onAction={() => cats({ sort: 'popular' })}>
          <View style={{ paddingHorizontal: 16 }}>
            {fit(bestsellers(16)).slice(0, 4).map((b, i) => (
              <PressScale key={b.id} accessibilityRole="link" accessibilityLabel={`رتبه ${fa(i + 1)}: ${b.title}`} onPress={() => open(b.id)}
                style={({ pressed }) => [s.row, { gap: 14, paddingVertical: 10, opacity: pressed ? 0.7 : 1 }]}>
                <T w="extrabold" size={22} color={colors.muted} style={{ width: 22, textAlign: 'center' }}>{fa(i + 1)}</T>
                <Cover book={b} width={46} radiusPx={4} />
                <View style={{ flex: 1, gap: 1, borderBottomWidth: i < 3 ? 1 : 0, borderBottomColor: colors.border, alignSelf: 'stretch', justifyContent: 'center', paddingBottom: 2 }}>
                  <T w="bold" size={15} numberOfLines={1}>{b.title}</T>
                  <T size={12.5} color={colors.text2} numberOfLines={1}>{b.author}</T>
                </View>
                <T w="bold" size={14}>{price(lowestPrice(b).price)}</T>
              </PressScale>
            ))}
          </View>
        </Section>

        {slot('slot2')}

        {audioBooks.length && (filter === 'all' || filter === 'audio') ? (
          <View style={{ marginTop: 32, backgroundColor: '#1C1917', paddingBottom: 24 }}>
            <View style={[s.row, { justifyContent: 'space-between', paddingHorizontal: 16, paddingTop: 24, paddingBottom: 14 }]}>
              <View style={{ flex: 1 }}>
                <T w="extrabold" size={19} color="#fff" accessibilityRole="header">کتاب‌های صوتی</T>
                <T size={13} color="#A8A29E">با صدای راویان حرفه‌ای، آنلاین و آفلاین</T>
              </View>
              <PressScale accessibilityRole="button" accessibilityLabel="مشاهده همه کتاب‌های صوتی" onPress={() => cats({ fmt: 'audio' })} hitSlop={8} style={[s.row, { gap: 2, minHeight: 36 }]}>
                <T w="medium" size={13} color="#D6D3D1">مشاهده همه</T>
                <Icon name="cl" size={16} color="#D6D3D1" />
              </PressScale>
            </View>
            <HRow>
              {audioBooks.map((b) => (
                <PressScale key={b.id} accessibilityRole="link" accessibilityLabel={`${b.title}، ${b.audioDuration}`} onPress={() => open(b.id)} style={({ pressed }) => ({ width: 136, gap: 8, opacity: pressed ? 0.8 : 1 })}>
                  <View>
                    <Cover book={b} width="100%" square radiusPx={8} />
                    <PressScale accessibilityRole="button" accessibilityLabel={`شنیدن نمونه ${b.title}`} onPress={() => nav.navigate('Player', { id: b.id })} hitSlop={6}
                      style={{ position: 'absolute', bottom: 8, left: 8, width: 36, height: 36, borderRadius: 18, backgroundColor: '#fff', alignItems: 'center', justifyContent: 'center' }}>
                      <Icon name="play" size={16} color="#1C1917" />
                    </PressScale>
                  </View>
                  <View>
                    <T w="bold" size={14} color="#fff" numberOfLines={1}>{b.title}</T>
                    <T size={12} color="#A8A29E">{b.audioDuration}</T>
                  </View>
                </PressScale>
              ))}
            </HRow>
          </View>
        ) : null}

        {slot('slot3')}

        <Section title="تازه‌های نشر" onAction={() => cats({ sort: 'newest' })}>
          <HRow>{fit(newest(16)).slice(0, 8).map((b) => <BookCard key={b.id} book={b} width={124} onPress={() => open(b.id)} />)}</HRow>
        </Section>

        {slot('slot4')}
      </ScrollView>
    </SafeAreaView>
  );
}
