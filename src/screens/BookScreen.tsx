import React, { useEffect, useState } from 'react';
import { Animated, Platform, Pressable, ScrollView, Share, View } from 'react-native';
import { Appear, PressScale, useBump } from '../components/motion';
import * as Clipboard from 'expo-clipboard';
import Svg, { Defs, LinearGradient, Rect, Stop } from 'react-native-svg';
import { SafeAreaView, useSafeAreaInsets } from 'react-native-safe-area-context';
import { colors, fa, faDate, isDark, PHYS_RIGHT, price } from '../theme';
import { byId, FORMAT_LABEL, FormatKey, PRINT_ONLY, reviewsFor, similarTo, UPCOMING_LABEL } from '../data/books';
import { BookCard, Button, Chip, Cover, fmtColor, fmtIcon, HRow, Icon, IconButton, Input, PriceTag, s, Section, Sheet, Stars, T, useToast } from '../components/ui';
import { coverScheme } from '../components/BookCover';
import { useStore } from '../state/store';
import { api, API, ApiError, ReviewsData } from '../api';
import type { ScreenProps } from '../navigation';

const INFO: Record<FormatKey, string> = {
  ebook: 'بلافاصله پس از خرید در کتابخانه شما قرار می‌گیرد.',
  audio: 'قابل دانلود و پخش آفلاین در اپلیکیشن.',
  print: 'ارسال از انبار هایپر کتاب، تحویل ۲ تا ۴ روز کاری.',
};
const SAMPLE: Record<FormatKey, string> = { ebook: 'خواندن نمونه رایگان', audio: 'شنیدن نمونه رایگان', print: 'ورق زدن چند صفحه' };

export default function BookScreen({ route, navigation }: ScreenProps<'Book'>) {
  const book = byId(route.params.id);
  const insets = useSafeAreaInsets();
  const toast = useToast();
  const { add, inCart, owns, isFav, toggleFav, myReviews, addReview, loggedIn, user } = useStore();
  const [fmt, setFmt] = useState<FormatKey>(() => book.formats.find((f) => f.key === route.params.fmt)?.key ?? book.formats[0].key);
  const [more, setMore] = useState(false);
  const [reviewOpen, setReviewOpen] = useState(false);
  const [stars, setStars] = useState(5);
  const [text, setText] = useState('');
  const cur = book.formats.find((f) => f.key === fmt)!;
  const owned = owns(book.id, fmt);
  const added = inCart(book.id, fmt);
  const fav = isFav(book.id);
  // live: reviews come from the server (approved app reviews + the website's WooCommerce reviews)
  const live = !API.mock;
  const [server, setServer] = useState<ReviewsData | null>(null);
  const [sending, setSending] = useState(false);
  useEffect(() => {
    if (!live) return;
    let on = true;
    api.reviews(book.id).then((r) => { if (on) setServer(r); }).catch(() => {});
    return () => { on = false; };
  }, [live, book.id, loggedIn]);
  const serverMine = server?.items.find((r) => r.mine);
  const mine = live
    ? serverMine && { stars: serverMine.stars, text: serverMine.text, at: serverMine.at, pending: serverMine.status === 'pending' }
    : (() => { const m = myReviews.find((r) => r.bookId === book.id); return m && { ...m, pending: true }; })();
  const reviews = live ? (server?.items ?? []).filter((r) => !r.mine) : reviewsFor(book.id);
  const ratingAvg = live ? server?.summary.avg || book.rating : book.rating;
  const ratingCount = live ? server?.summary.count ?? book.reviews : book.reviews + (mine ? 1 : 0);
  const heartPop = useBump(fav);
  const cartPop = useBump(added);

  const share = async () => {
    const url = `https://hyperketab.com/book/${book.id}`;
    const message = `«${book.title}» نوشته ${book.author} را در هایپر کتاب ببین:\n${url}`;
    try {
      if (Platform.OS === 'web' && !(navigator as any).share) { await Clipboard.setStringAsync(url); toast('لینک کتاب کپی شد', 'copy'); return; }
      await Share.share({ message, url, title: book.title });
    } catch { /* user cancelled */ }
  };

  const primary = () => {
    if (owned) return navigation.navigate(fmt === 'audio' ? 'Player' : 'Reader', { id: book.id });
    if (added) return navigation.navigate('Tabs', { screen: 'Cart' });
    if (PRINT_ONLY && fmt !== 'print') { toast(`نسخه ${FORMAT_LABEL[fmt]} به‌زودی در اپلیکیشن`); return; } // Bazaar build
    add(book.id, fmt);
    toast(`نسخه ${FORMAT_LABEL[fmt]} به سبد اضافه شد`, 'bag');
  };

  const submitReview = async () => {
    if (text.trim().length < (live ? 10 : 5)) { toast('نظر خود را کمی کامل‌تر بنویسید'); return; }
    if (!live) {
      addReview(book.id, stars, text.trim());
      setReviewOpen(false);
      toast('نظر شما ثبت شد؛ پس از بررسی نمایش داده می‌شود', 'check');
      return;
    }
    setSending(true);
    try {
      const r = await api.postReview(book.id, stars, text.trim());
      setServer((prev) => prev && { ...prev, items: [{ ...r.review, mine: true }, ...prev.items.filter((x) => !x.mine)] });
      setReviewOpen(false);
      toast(r.message || 'نظر شما ثبت شد؛ پس از بررسی نمایش داده می‌شود', 'check');
    } catch (e) {
      toast(e instanceof ApiError ? e.message : 'ثبت نظر ممکن نشد. دوباره تلاش کنید.', 'x');
    } finally { setSending(false); }
  };

  const heroTint = book.id === '1' ? '#B23A2E' : coverScheme(book.id).bg;
  const allReviews: { id: string; name: string; stars: number; text: string; at: number; mine?: boolean; pending?: boolean }[] = [
    ...(mine ? [{ id: 'mine', name: user?.name || 'شما', stars: mine.stars, text: mine.text, at: mine.at, mine: true, pending: mine.pending }] : []),
    ...reviews,
  ];
  // website products often lack pages/year/author: show only what is known (no "۰" or blank cells)
  // [value, label, star icon]; no rating cell until someone has reviewed the book
  const stats = ([
    ratingCount > 0 ? [fa(ratingAvg.toFixed(1).replace('.', '٫')), `${fa(ratingCount)} نظر`, true] : null,
    book.pages ? [fa(book.pages), 'صفحه'] : book.audioDuration ? [book.audioDuration, 'مدت'] : null,
    book.year ? [fa(book.year), 'سال انتشار'] : null,
    book.category ? [book.category, 'دسته'] : null,
  ] as ([string, string, boolean?] | null)[]).filter((x): x is [string, string, boolean?] => !!x);
  const specs = ([
    ['نویسنده', book.author], ['مترجم', book.translator], ['ناشر', book.publisher], ['سال انتشار', book.year ? fa(book.year) : ''],
    ['تعداد صفحات', book.pages ? fa(book.pages) : ''], ['راوی', book.audioDuration ? book.narrator : ''], ['مدت نسخه صوتی', book.audioDuration],
  ] as [string, string | undefined | null][]).filter((x): x is [string, string] => !!x[1]);

  return (
    <View style={s.screen}>
      <ScrollView contentContainerStyle={{ paddingBottom: 120 }}>
        <SafeAreaView edges={['top']} style={{ paddingBottom: 24, overflow: 'hidden' }}>
          {/* hero wash in the cover's own colour */}
          <Svg pointerEvents="none" width="100%" height="100%" preserveAspectRatio="none" style={{ position: 'absolute', top: 0, left: 0 }}>
            <Defs>
              <LinearGradient id="wash" x1="0" y1="0" x2="0" y2="1">
                <Stop offset="0" stopColor={heroTint} stopOpacity={isDark ? 0.45 : 0.22} />
                <Stop offset="1" stopColor={heroTint} stopOpacity={0} />
              </LinearGradient>
            </Defs>
            <Rect x="0" y="0" width="100%" height="100%" fill="url(#wash)" />
          </Svg>
          <View style={[s.row, { justifyContent: 'space-between', paddingHorizontal: 8, paddingTop: 4 }]}>
            <IconButton name="cr" label="بازگشت" iconSize={24} onPress={() => (navigation.canGoBack() ? navigation.goBack() : navigation.navigate('Tabs'))} />
            <View style={s.row}>
              <IconButton name="share" label="اشتراک‌گذاری" onPress={share} />
              <Animated.View style={{ transform: [{ scale: heartPop }] }}><IconButton name={fav ? 'heartf' : 'heart'} label={fav ? 'حذف از علاقه‌مندی‌ها' : 'افزودن به علاقه‌مندی‌ها'} color={fav ? colors.red : colors.ink}
                onPress={() => { toggleFav(book.id); toast(fav ? 'از علاقه‌مندی‌ها حذف شد' : 'به علاقه‌مندی‌ها اضافه شد', 'heart'); }} /></Animated.View>
            </View>
          </View>
          <Appear from={28} style={{ alignItems: 'center', marginTop: 8 }}><Cover book={book} width={164} radiusPx={6} /></Appear>
          <Appear delay={90} style={{ alignItems: 'center', gap: 4, paddingTop: 20, paddingHorizontal: 24 }}>
            <T w="extrabold" size={24} style={{ textAlign: 'center', lineHeight: 36 }} accessibilityRole="header">{book.title}</T>
            {book.author ? (
              <Pressable accessibilityRole="link" accessibilityLabel={`کتاب‌های ${book.author}`} onPress={() => navigation.navigate('Search', { q: book.author })} hitSlop={6}>
                <T w="medium" size={15} color={colors.ink} style={{ textDecorationLine: 'underline', textDecorationColor: colors.borderStrong }}>{book.author}</T>
              </Pressable>
            ) : null}
            {book.translator || book.publisher ? (
              <T size={13} color={colors.text2} style={{ textAlign: 'center' }}>{[book.translator ? `ترجمه ${book.translator}` : '', book.publisher].filter(Boolean).join(' · ')}</T>
            ) : null}
          </Appear>
        </SafeAreaView>

        {stats.length ? <Appear delay={160} style={[s.row, { marginHorizontal: 16, paddingVertical: 12 }]}>
          {stats.map(([v, l, star], i) => (
            <View key={l} style={{ flex: 1, alignItems: 'center', gap: 2, [PHYS_RIGHT === 'right' ? 'borderRightWidth' : 'borderLeftWidth']: i ? 1 : 0, [PHYS_RIGHT === 'right' ? 'borderRightColor' : 'borderLeftColor']: colors.border }}>
              <View style={[s.row, { gap: 3 }]}>
                {star ? <Icon name="star" size={14} color={colors.gold} /> : null}
                <T w="bold" size={15} numberOfLines={1}>{v}</T>
              </View>
              <T size={11.5} color={colors.muted}>{l}</T>
            </View>
          ))}
        </Appear> : null}

        <View style={{ paddingHorizontal: 16, paddingTop: 16, gap: 10 }}>
          <T w="extrabold" size={17} accessibilityRole="header">نسخه‌ها</T>
          <View accessibilityRole="radiogroup" style={{ gap: 8 }}>
            {book.formats.map((f) => {
              const on = f.key === fmt, c = fmtColor(f.key), have = owns(book.id, f.key);
              return (
                <PressScale scaleTo={0.98} key={f.key} accessibilityRole="radio" accessibilityState={{ checked: on }} accessibilityLabel={`نسخه ${FORMAT_LABEL[f.key]}، ${f.meta}، ${have ? 'خریده‌اید' : `${price(f.price)} تومان`}`} onPress={() => setFmt(f.key)}
                  style={({ pressed }) => [s.row, { gap: 12, paddingHorizontal: 14, paddingVertical: 12, borderRadius: 14, borderWidth: on ? 1.5 : 1, borderColor: on ? colors.ink : colors.border, backgroundColor: pressed ? colors.soft : colors.card }]}>
                  <View style={{ width: 40, height: 40, borderRadius: 12, alignItems: 'center', justifyContent: 'center', backgroundColor: on ? c.t : colors.soft }}><Icon name={fmtIcon(f.key)} size={22} color={c.c} duo accent={c.c} /></View>
                  <View style={{ flex: 1 }}>
                    <T w="bold" size={15}>{FORMAT_LABEL[f.key]}</T>
                    <T size={12.5} color={colors.text2} numberOfLines={1}>{f.meta}</T>
                  </View>
                  {have ? <View style={[s.row, { gap: 4 }]}><Icon name="check" size={16} color={colors.ok} /><T w="bold" size={13} color={colors.ok}>در کتابخانه</T></View> : (
                    <View style={{ alignItems: 'flex-end' }}>
                      {f.oldPrice ? <T size={11.5} color={colors.muted} style={{ textDecorationLine: 'line-through' }}>{price(f.oldPrice)}</T> : null}
                      <T w="bold" size={14.5} color={f.oldPrice ? colors.red : colors.ink}>{price(f.price)}</T>
                    </View>
                  )}
                  <View style={{ width: 20, height: 20, borderRadius: 10, borderWidth: on ? 6 : 1.5, borderColor: on ? colors.ink : colors.borderStrong }} />
                </PressScale>
              );
            })}
          </View>
          {book.upcoming?.map((u) => u.key !== 'summary' && owns(book.id, u.key) ? (
            // not sold in this build (Cafe Bazaar) but already bought on the website: open it
            <PressScale scaleTo={0.98} key={u.key} accessibilityRole="button" accessibilityLabel={`نسخه ${UPCOMING_LABEL[u.key]}، در کتابخانه شما`}
              onPress={() => navigation.navigate(u.key === 'audio' ? 'Player' : 'Reader', { id: book.id })}
              style={({ pressed }) => [s.row, { gap: 12, paddingHorizontal: 14, paddingVertical: 12, borderRadius: 14, borderWidth: 1, borderColor: colors.border, backgroundColor: pressed ? colors.soft : colors.card }]}>
              <View style={{ width: 40, height: 40, borderRadius: 12, alignItems: 'center', justifyContent: 'center', backgroundColor: colors.soft }}>
                <Icon name={fmtIcon(u.key)} size={22} color={fmtColor(u.key).c} duo accent={fmtColor(u.key).c} />
              </View>
              <View style={{ flex: 1 }}>
                <T w="bold" size={15}>{UPCOMING_LABEL[u.key]}</T>
                <T size={12.5} color={colors.text2} numberOfLines={1}>{u.key === 'audio' ? 'شنیدن' : 'خواندن'}</T>
              </View>
              <View style={[s.row, { gap: 4 }]}><Icon name="check" size={16} color={colors.ok} /><T w="bold" size={13} color={colors.ok}>در کتابخانه</T></View>
            </PressScale>
          ) : (
            // priced on the website, not sellable here yet (file not uploaded, a summary, or the Bazaar build)
            <View key={u.key} accessibilityLabel={`نسخه ${UPCOMING_LABEL[u.key]}، به‌زودی، ${price(u.price)} تومان`}
              style={[s.row, { gap: 12, paddingHorizontal: 14, paddingVertical: 12, borderRadius: 14, borderWidth: 1, borderColor: colors.border, backgroundColor: colors.card }]}>
              <View style={{ width: 40, height: 40, borderRadius: 12, alignItems: 'center', justifyContent: 'center', backgroundColor: colors.soft }}>
                <Icon name={u.key === 'summary' ? 'list' : fmtIcon(u.key)} size={22} color={colors.muted} />
              </View>
              <View style={{ flex: 1 }}>
                <T w="bold" size={15} color={colors.text2}>{UPCOMING_LABEL[u.key]}</T>
                <T size={12.5} color={colors.muted} numberOfLines={1}>به‌زودی در اپلیکیشن</T>
              </View>
              <View style={{ alignItems: 'flex-end', gap: 4 }}>
                <View style={{ paddingHorizontal: 8, paddingVertical: 2, borderRadius: 99, backgroundColor: colors.soft }}><T w="bold" size={11} color={colors.text2}>به‌زودی</T></View>
                <T size={12.5} color={colors.muted}>{price(u.price)}</T>
              </View>
            </View>
          ))}
          <View style={[s.row, { gap: 6, paddingHorizontal: 4 }]}>
            <Icon name={owned ? 'check' : fmt === 'print' ? 'truck' : 'zap'} size={15} color={colors.text2} />
            <T size={12.5} color={colors.text2} style={{ flex: 1 }}>{owned ? 'این نسخه در کتابخانه شماست.' : INFO[fmt]}</T>
          </View>
          {fmt !== 'print' && !owned ? (
            <Button variant="secondary" icon={fmt === 'audio' ? 'head' : 'eye'} title={SAMPLE[fmt]}
              onPress={() => navigation.navigate(fmt === 'audio' ? 'Player' : 'Reader', { id: book.id })} style={{ marginTop: 2 }} />
          ) : null}
        </View>

        <View style={{ paddingHorizontal: 16, paddingTop: 32, gap: 10 }}>
          <T w="extrabold" size={17} accessibilityRole="header">درباره کتاب</T>
          <T size={15} color={colors.ink} numberOfLines={more ? undefined : 4} style={{ lineHeight: 28, textAlign: 'justify' }}>{book.description}</T>
          {book.description.length > 160 ? (
            <Pressable accessibilityRole="button" onPress={() => setMore(!more)} hitSlop={8} style={{ alignSelf: 'flex-start' }}><T w="bold" size={14}>{more ? 'بستن' : 'بیشتر بخوانید'}</T></Pressable>
          ) : null}
          <View style={[s.row, { gap: 8, flexWrap: 'wrap', marginTop: 4 }]}>
            {book.tags.map((t) => <Chip key={t} label={t} onPress={() => navigation.navigate('Search', { q: t })} />)}
          </View>
        </View>

        {specs.length ? (
          <View style={{ paddingHorizontal: 16, paddingTop: 32, gap: 10 }}>
            <T w="extrabold" size={17} accessibilityRole="header">مشخصات</T>
            <View>
              {specs.map(([k, v], i) => (
                <View key={k} style={[s.row, { justifyContent: 'space-between', gap: 16, minHeight: 44, borderTopWidth: i ? 1 : 0, borderTopColor: colors.border }]}>
                  <T size={14} color={colors.text2}>{k}</T><T w="medium" size={14} style={{ flexShrink: 1, textAlign: 'left' }}>{v}</T>
                </View>
              ))}
            </View>
          </View>
        ) : null}

        <View style={{ paddingHorizontal: 16, paddingTop: 32, gap: 14 }}>
          <View style={[s.row, { justifyContent: 'space-between' }]}>
            <T w="extrabold" size={17} accessibilityRole="header">نظر خوانندگان</T>
            <Pressable accessibilityRole="button" onPress={() => (loggedIn ? (setStars(mine?.stars ?? 5), setText(mine?.text ?? ''), setReviewOpen(true)) : navigation.navigate('Login'))} hitSlop={8} style={[s.row, { gap: 4, minHeight: 36 }]}>
              <Icon name="edit" size={16} color={colors.ink} /><T w="bold" size={13.5}>{mine ? 'ویرایش نظر' : 'نوشتن نظر'}</T>
            </Pressable>
          </View>
          {ratingCount > 0 ? (
            <View style={[s.row, { gap: 16 }]}>
              <T w="extrabold" size={40} style={{ lineHeight: 52 }}>{fa(ratingAvg.toFixed(1).replace('.', '٫'))}</T>
              <View style={{ gap: 2 }}>
                <Stars value={Math.round(ratingAvg)} size={16} />
                <T size={12.5} color={colors.text2}>از {fa(ratingCount)} نظر</T>
              </View>
            </View>
          ) : !allReviews.length ? (
            <T size={14} color={colors.text2}>هنوز نظری ثبت نشده است. اولین نفری باشید که درباره این کتاب می‌نویسد.</T>
          ) : null}
          {allReviews.map((r) => (
            <View key={r.id} style={{ gap: 6, padding: 16, borderRadius: 16, backgroundColor: colors.soft, borderWidth: r.mine ? 1 : 0, borderColor: colors.borderStrong }}>
              <View style={[s.row, { gap: 10 }]}>
                <View style={{ width: 34, height: 34, borderRadius: 17, backgroundColor: colors.soft2, alignItems: 'center', justifyContent: 'center' }}><T w="bold" size={14}>{r.name[0]}</T></View>
                <View style={{ flex: 1 }}><T w="bold" size={14}>{r.name}</T><T size={11.5} color={colors.muted}>{r.pending ? 'در انتظار تایید' : faDate(r.at)}</T></View>
                <Stars value={r.stars} size={12} />
              </View>
              <T size={14} style={{ lineHeight: 26 }}>{r.text}</T>
            </View>
          ))}
        </View>

        <Section title="کتاب‌های مشابه" onAction={() => navigation.navigate('Tabs', { screen: 'Categories', params: { cat: book.category } })}>
          <HRow>{similarTo(book).map((b) => <BookCard key={b.id} book={b} width={120} onPress={() => navigation.push('Book', { id: b.id })} />)}</HRow>
        </Section>
      </ScrollView>

      <View style={[s.row, { position: 'absolute', left: 0, right: 0, bottom: 0, gap: 16, backgroundColor: colors.card, borderTopWidth: 1, borderTopColor: colors.border, paddingHorizontal: 16, paddingTop: 12, paddingBottom: Math.max(insets.bottom, 12) }]}>
        <Animated.View style={{ flex: 1, transform: [{ scale: cartPop }] }}>
          <Button title={owned ? (fmt === 'audio' ? 'شنیدن' : 'خواندن') : added ? 'مشاهده سبد خرید' : 'افزودن به سبد'} icon={owned ? (fmt === 'audio' ? 'play' : 'ebook') : added ? 'check' : 'bag'}
            variant={added && !owned ? 'secondary' : 'primary'} onPress={primary} />
        </Animated.View>
        {owned ? <View style={{ alignItems: 'flex-end' }}><T size={12} color={colors.text2}>نسخه {FORMAT_LABEL[fmt]}</T><T w="bold" size={16} color={colors.ok}>در کتابخانه شما</T></View>
          : <View style={{ alignItems: 'flex-end' }}><PriceTag value={cur.price} old={cur.oldPrice} big /></View>}
      </View>

      <Sheet visible={reviewOpen} onClose={() => setReviewOpen(false)} title="نظر شما درباره این کتاب"
        footer={<Button title="ثبت نظر" onPress={submitReview} loading={sending} disabled={sending} />}>
        <View style={{ alignItems: 'center', gap: 6, paddingVertical: 6 }}>
          <Stars value={stars} size={34} onChange={setStars} />
          <T size={12.5} color={colors.text2}>{['', 'ضعیف', 'متوسط', 'خوب', 'خیلی خوب', 'عالی'][stars]}</T>
        </View>
        <View style={{ borderWidth: 1, borderColor: colors.borderStrong, borderRadius: 12, paddingHorizontal: 12, minHeight: 120 }}>
          <Input value={text} onChangeText={setText} multiline placeholder="تجربه خواندن یا شنیدن این کتاب را بنویسید…" accessibilityLabel="متن نظر" style={{ minHeight: 110, textAlignVertical: 'top' }} maxLength={600} />
        </View>
        <T size={11.5} color={colors.muted}>{fa(text.length)} از ۶۰۰ نویسه</T>
      </Sheet>
    </View>
  );
}
