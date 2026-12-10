import React, { useEffect, useMemo, useState } from 'react';
import { FlatList, Pressable, ScrollView, useWindowDimensions, View } from 'react-native';
import { useNavigation, useRoute, RouteProp } from '@react-navigation/native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, fa } from '../theme';
import { BOOKS, catalogFormats, CATEGORIES, FormatKey, lowestPrice, SORTS, SortKey, sortBooks } from '../data/books';
import { BookCard, Button, CatIcon, Chip, Empty, Icon, IconButton, s, Segmented, Sheet, T } from '../components/ui';
import { useStore } from '../state/store';
import type { Tabs } from '../navigation';
import { Appear } from '../components/motion';

const FMT_KEY: Record<string, FormatKey | undefined> = { الکترونیک: 'ebook', صوتی: 'audio', چاپی: 'print' };
const KEY_FMT: Record<FormatKey, string> = { ebook: 'الکترونیک', audio: 'صوتی', print: 'چاپی' };
const PRICES = [
  { k: 'all', label: 'همه قیمت‌ها', min: 0, max: Infinity },
  { k: 'u50', label: 'زیر ۵۰ هزار', min: 0, max: 50000 },
  { k: '50-100', label: '۵۰ تا ۱۰۰ هزار', min: 50000, max: 100000 },
  { k: '100-200', label: '۱۰۰ تا ۲۰۰ هزار', min: 100000, max: 200000 },
  { k: 'o200', label: 'بالای ۲۰۰ هزار', min: 200000, max: Infinity },
];
const RATINGS = [0, 4, 4.5];

export default function CategoriesScreen() {
  const nav = useNavigation<any>();
  const route = useRoute<RouteProp<Tabs, 'Categories'>>();
  const p = route.params;
  const [cat, setCat] = useState(p?.cat ?? 'همه');
  const [fmt, setFmt] = useState(p?.fmt ? KEY_FMT[p.fmt] : 'همه');
  const [discount, setDiscount] = useState(!!p?.discount);
  const [sort, setSort] = useState<SortKey>(p?.sort && SORTS.some((x) => x.k === p.sort) ? (p.sort as SortKey) : 'popular');
  const [priceK, setPriceK] = useState('all');
  const [minRating, setMinRating] = useState(0);
  const [sheet, setSheet] = useState<'filter' | 'sort' | null>(null);
  const fmts = ['همه', ...catalogFormats().map((k) => KEY_FMT[k])];
  const colW = (Math.min(useWindowDimensions().width, 900) - 48) / 2;

  // Opened from Home: a back button to Home. Opened from the bottom tab (or Book, Search, a push…): none, as before.
  const [fromHome, setFromHome] = useState(p?.from === 'home');
  useEffect(() => nav.addListener('tabPress', () => setFromHome(false)), [nav]);

  // Another screen deep-linked into this tab with new params (home banners, category tiles, search…):
  // reset the filters to match, during render (no effect → no extra paint with stale filters).
  const [seen, setSeen] = useState(p);
  if (p !== seen) {
    setSeen(p);
    setFromHome(p?.from === 'home');
    if (p) {
      setCat(p.cat ?? 'همه');
      setFmt(p.fmt ? KEY_FMT[p.fmt] : 'همه');
      setDiscount(!!p.discount);
      if (p.sort && SORTS.some((x) => x.k === p.sort)) setSort(p.sort as SortKey);
      setPriceK('all'); setMinRating(0);
    }
  }

  const pr = PRICES.find((x) => x.k === priceK)!;
  const { catalogRev } = useStore(); // live catalogue refreshed → recompute
  const data = useMemo(() => sortBooks(BOOKS.filter((b) => {
    const fk = FMT_KEY[fmt];
    const f = fk ? b.formats.find((x) => x.key === fk) : lowestPrice(b);
    return (cat === 'همه' || b.category === cat) && !!f &&
      (!discount || (fk ? !!f.oldPrice : b.formats.some((x) => x.oldPrice))) &&
      f.price >= pr.min && f.price < pr.max && b.rating >= minRating;
  }), sort), [cat, fmt, discount, sort, pr, minRating, catalogRev]); // eslint-disable-line react-hooks/exhaustive-deps
  const activeFilters = Number(priceK !== 'all') + Number(minRating > 0);

  const reset = () => { setCat('همه'); setFmt('همه'); setDiscount(false); setPriceK('all'); setMinRating(0); nav.setParams({ cat: undefined, fmt: undefined, discount: undefined, sort: undefined }); };

  return (
    <SafeAreaView style={s.screen} edges={['top']}>
      <View style={[s.row, { justifyContent: 'space-between', paddingHorizontal: 16, paddingTop: 8 }]}>
        <View style={[s.row, { gap: 2 }]}>
          {fromHome ? <View style={{ marginStart: -10 }}><IconButton name="cr" label="بازگشت به خانه" iconSize={24} onPress={() => nav.navigate('Home')} /></View> : null}
          <T w="extrabold" size={26} accessibilityRole="header">دسته‌بندی‌ها</T>
        </View>
        <IconButton name="search" label="جستجو" onPress={() => nav.navigate('Search')} />
      </View>
      <FlatList
        data={data}
        keyExtractor={(b) => b.id}
        numColumns={2}
        columnWrapperStyle={{ gap: 16, paddingHorizontal: 16 }}
        contentContainerStyle={{ gap: 24, paddingBottom: 28, flexGrow: 1 }}
        ListHeaderComponent={
          <View style={{ gap: 14 }}>
            <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ gap: 10, paddingHorizontal: 16, paddingTop: 8 }}>
              {[{ key: 'all', name: 'همه' }, ...CATEGORIES].map((c) => {
                const on = cat === c.name;
                return (
                  <Pressable key={c.key} accessibilityRole="tab" accessibilityState={{ selected: on }} onPress={() => setCat(c.name)} style={{ alignItems: 'center', gap: 6, width: 68 }}>
                    {c.key === 'all'
                      ? <View style={{ width: 58, height: 58, borderRadius: 19, backgroundColor: on ? colors.ink : colors.soft, alignItems: 'center', justifyContent: 'center' }}><Icon name="grid" color={on ? colors.bg : colors.ink} /></View>
                      : <View style={{ borderRadius: 21, borderWidth: 2, borderColor: on ? colors.ink : 'transparent', padding: 0 }}><CatIcon k={c.key} tile={54} size={36} /></View>}
                    <T w={on ? 'bold' : 'medium'} size={12.5} color={on ? colors.ink : colors.text2}>{c.name}</T>
                  </Pressable>
                );
              })}
            </ScrollView>
            {fmts.length > 2 ? <View style={{ paddingHorizontal: 16 }}><Segmented items={fmts} value={fmt} onChange={setFmt} /></View> : null}
            <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ gap: 8, paddingHorizontal: 16 }}>
              <Pressable accessibilityRole="button" onPress={() => setSheet('filter')} style={[s.row, { gap: 6, height: 36, paddingHorizontal: 14, borderRadius: 99, backgroundColor: activeFilters ? colors.ink : colors.soft }]}>
                <Icon name="filter" size={16} color={activeFilters ? colors.bg : colors.ink} /><T w="bold" size={13} color={activeFilters ? colors.bg : colors.ink}>فیلترها{activeFilters ? ` (${fa(activeFilters)})` : ''}</T>
              </Pressable>
              <Pressable accessibilityRole="button" onPress={() => setSheet('sort')} style={[s.row, { gap: 4, height: 36, paddingHorizontal: 14, borderRadius: 99, backgroundColor: colors.soft }]}>
                <T w="bold" size={13}>{SORTS.find((x) => x.k === sort)!.label}</T><Icon name="cd" size={15} />
              </Pressable>
              <Pressable accessibilityRole="switch" accessibilityState={{ checked: discount }} onPress={() => setDiscount(!discount)} style={[s.row, { gap: 6, height: 36, paddingHorizontal: 14, borderRadius: 99, backgroundColor: discount ? colors.ink : colors.soft }]}>
                <Icon name="tag" size={15} color={discount ? colors.bg : colors.red} /><T w="bold" size={13} color={discount ? colors.bg : colors.ink}>تخفیف‌دار</T>
              </Pressable>
            </ScrollView>
            <T size={12.5} color={colors.text2} style={{ paddingHorizontal: 16 }}>{fa(data.length)} عنوان</T>
          </View>
        }
        renderItem={({ item, index }) => (
          <Appear delay={(index % 8) * 45} style={{ flex: 1, maxWidth: colW }}>
            <BookCard book={item} fmt={FMT_KEY[fmt]} onPress={() => nav.navigate('Book', { id: item.id })} />
          </Appear>
        )}
        ListEmptyComponent={<Empty icon="filter" title="کتابی با این فیلترها پیدا نشد" sub="فیلترها را کمتر کنید یا دسته دیگری را ببینید." action="حذف همه فیلترها" onAction={reset} />}
      />

      <Sheet visible={sheet === 'sort'} onClose={() => setSheet(null)} title="مرتب‌سازی">
        {SORTS.map((x) => (
          <Pressable key={x.k} accessibilityRole="radio" accessibilityState={{ checked: sort === x.k }} onPress={() => { setSort(x.k); setSheet(null); }}
            style={[s.row, { minHeight: 50, gap: 10, borderBottomWidth: 1, borderBottomColor: colors.border }]}>
            <T w={sort === x.k ? 'bold' : 'regular'} style={{ flex: 1 }} color={sort === x.k ? colors.red : colors.ink}>{x.label}</T>
            {sort === x.k ? <Icon name="check" color={colors.red} /> : null}
          </Pressable>
        ))}
      </Sheet>

      <Sheet visible={sheet === 'filter'} onClose={() => setSheet(null)} title="فیلترها"
        footer={<View style={[s.row, { gap: 10 }]}>
          <Button title="حذف فیلترها" variant="outline" style={{ flex: 1 }} onPress={() => { setPriceK('all'); setMinRating(0); }} />
          <Button title={`نمایش ${fa(data.length)} کتاب`} style={{ flex: 1.4 }} onPress={() => setSheet(null)} />
        </View>}>
        <T w="bold">قیمت{fmt !== 'همه' ? ` نسخه ${fmt}` : ''}</T>
        <View style={[s.row, { flexWrap: 'wrap', gap: 8 }]}>
          {PRICES.map((x) => <Chip key={x.k} label={x.label} active={priceK === x.k} onPress={() => setPriceK(x.k)} />)}
        </View>
        <T w="bold" style={{ marginTop: 6 }}>امتیاز خوانندگان</T>
        <View style={[s.row, { flexWrap: 'wrap', gap: 8 }]}>
          {RATINGS.map((r) => <Chip key={r} label={r ? `${fa(String(r).replace('.', '٫'))} به بالا` : 'همه'} icon={r ? 'star' : undefined} active={minRating === r} onPress={() => setMinRating(r)} />)}
        </View>
      </Sheet>
    </SafeAreaView>
  );
}
