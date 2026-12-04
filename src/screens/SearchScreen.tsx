import React, { useMemo, useState } from 'react';
import { FlatList, Pressable, ScrollView, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, fa, price } from '../theme';
import { bestsellers, byId, CATEGORIES, lowestPrice, searchBooks } from '../data/books';
import { BookRow, Chip, Empty, Icon, IconButton, Input, s, T } from '../components/ui';
import { useStore } from '../state/store';
import type { ScreenProps } from '../navigation';
import { Appear } from '../components/motion';

export default function SearchScreen({ navigation, route }: ScreenProps<'Search'>) {
  const scope = route.params?.scope;
  const { searches, pushSearch, clearSearches, library } = useStore();
  const [q, setQ] = useState(route.params?.q ?? '');
  const results = useMemo(() => {
    const r = searchBooks(q);
    if (scope !== 'library') return r;
    const owned = new Set(library.map((l) => l.bookId));
    return r.filter((b) => owned.has(b.id));
  }, [q, scope, library]);

  const openBook = (id: string) => {
    pushSearch(q);
    if (scope === 'library') {
      const it = library.find((l) => l.bookId === id);
      if (it) return navigation.navigate(it.format === 'audio' ? 'Player' : 'Reader', { id });
    }
    navigation.navigate('Book', { id });
  };

  return (
    <SafeAreaView style={s.screen}>
      <View style={[s.row, { gap: 6, paddingHorizontal: 10, paddingTop: 6, paddingBottom: 8 }]}>
        <View style={[s.row, { flex: 1, gap: 8, height: 48, paddingHorizontal: 12, backgroundColor: colors.soft, borderRadius: 10 }]}>
          <Icon name="search" size={20} color={colors.text2} />
          <Input value={q} onChangeText={setQ} autoFocus returnKeyType="search" onSubmitEditing={() => pushSearch(q)}
            placeholder={scope === 'library' ? 'جستجو در کتابخانه من' : 'جستجوی کتاب، نویسنده، ناشر…'} accessibilityLabel="عبارت جستجو" style={{ fontSize: 14.5 }} />
          {q ? <IconButton name="x" label="پاک کردن" size={34} color={colors.text2} onPress={() => setQ('')} /> : null}
        </View>
        <Pressable accessibilityRole="button" onPress={() => navigation.goBack()} style={{ paddingHorizontal: 8, minHeight: 44, justifyContent: 'center' }}>
          <T w="bold" color={colors.red}>انصراف</T>
        </Pressable>
      </View>

      {q.trim() ? (
        <FlatList
          data={results}
          keyExtractor={(b) => b.id}
          keyboardShouldPersistTaps="handled"
          contentContainerStyle={{ paddingHorizontal: 16, paddingBottom: 24, flexGrow: 1 }}
          ListHeaderComponent={<T size={12.5} color={colors.text2} style={{ paddingVertical: 6 }}>{fa(results.length)} نتیجه برای «{q.trim()}»</T>}
          ItemSeparatorComponent={() => <View style={{ height: 1, backgroundColor: colors.border }} />}
          renderItem={({ item, index }) => (
            <Appear delay={Math.min(index, 8) * 35} from={8}><BookRow book={item} onPress={() => openBook(item.id)} sub={[item.author, item.category].filter(Boolean).join(' · ')}
              right={scope === 'library' ? <Icon name="cl" size={18} color={colors.text2} /> : <T w="bold" size={13}>{price(lowestPrice(item).price)}</T>} /></Appear>
          )}
          ListEmptyComponent={<Empty icon="search" title="نتیجه‌ای پیدا نشد" sub="املای عبارت را بررسی کنید یا نام نویسنده، مترجم یا ناشر را امتحان کنید." />}
        />
      ) : (
        <ScrollView keyboardShouldPersistTaps="handled" contentContainerStyle={{ padding: 16, gap: 22 }}>
          {searches.length ? (
            <View style={{ gap: 10 }}>
              <View style={[s.row, { justifyContent: 'space-between' }]}>
                <T w="extrabold" size={16}>جستجوهای اخیر</T>
                <Pressable accessibilityRole="button" onPress={clearSearches} hitSlop={8}><T w="bold" size={13} color={colors.red}>پاک کردن</T></Pressable>
              </View>
              <View style={[s.row, { flexWrap: 'wrap', gap: 8 }]}>
                {searches.map((x) => <Chip key={x} label={x} icon="clock" onPress={() => setQ(x)} />)}
              </View>
            </View>
          ) : null}
          {scope !== 'library' ? (
            <>
              <View style={{ gap: 10 }}>
                <T w="extrabold" size={16}>دسته‌بندی‌ها</T>
                <View style={[s.row, { flexWrap: 'wrap', gap: 8 }]}>
                  {CATEGORIES.map((c) => <Chip key={c.key} label={c.name} onPress={() => navigation.navigate('Tabs', { screen: 'Categories', params: { cat: c.name } })} />)}
                </View>
              </View>
              <View style={{ gap: 4 }}>
                <T w="extrabold" size={16}>پرجستجوترین‌ها</T>
                {bestsellers(5).map((b, i) => (
                  <Pressable key={b.id} accessibilityRole="link" onPress={() => navigation.navigate('Book', { id: b.id })} style={[s.row, { gap: 12, minHeight: 48, borderTopWidth: i ? 1 : 0, borderTopColor: colors.border }]}>
                    <T w="extrabold" color={colors.red} style={{ width: 20 }}>{fa(i + 1)}</T>
                    <T w="medium" style={{ flex: 1 }}>{b.title}</T>
                    <T size={12} color={colors.text2}>{byId(b.id).author}</T>
                  </Pressable>
                ))}
              </View>
            </>
          ) : (
            <T color={colors.text2} style={{ textAlign: 'center', paddingTop: 24 }}>نام کتاب یا نویسنده را بنویسید.</T>
          )}
        </ScrollView>
      )}
    </SafeAreaView>
  );
}
