import React from 'react';
import { ScrollView, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, fa } from '../theme';
import { BookCard, Empty, IconButton, s, T, TopBar, useToast } from '../components/ui';
import { useStore } from '../state/store';
import { Book, BOOKS } from '../data/books';
import type { ScreenProps } from '../navigation';

export default function FavoritesScreen({ navigation }: ScreenProps<'Favorites'>) {
  const { favorites, toggleFav } = useStore();
  const toast = useToast();
  // keep the store's order (newest first) and skip ids that no longer exist in the catalogue
  const books = favorites.map((id) => BOOKS.find((b) => b.id === id)).filter((b): b is Book => !!b);

  const unfav = (id: string, title: string) => {
    toggleFav(id);
    toast(`«${title}» از علاقه‌مندی‌ها حذف شد`, 'heart');
  };

  return (
    <SafeAreaView style={s.screen}>
      <TopBar title="علاقه‌مندی‌ها" onBack={() => navigation.goBack()} />
      {books.length === 0 ? (
        <Empty icon="heart" title="فهرست علاقه‌مندی‌ها خالی است" sub="در صفحه هر کتاب روی آیکون قلب بزنید تا اینجا ذخیره شود و بعداً راحت پیدایش کنید."
          action="گشتن در کتاب‌ها" onAction={() => navigation.navigate('Tabs', { screen: 'Home' })} />
      ) : (
        <ScrollView contentContainerStyle={{ padding: 16, paddingBottom: 32, gap: 14 }}>
          <T size={13} color={colors.text2}>{fa(books.length)} کتاب</T>
          <View style={{ flexDirection: 'row', flexWrap: 'wrap', justifyContent: 'space-between', rowGap: 22 }}>
            {books.map((b) => (
              <View key={b.id} style={{ width: '47.5%' }}>
                <BookCard book={b} onPress={() => navigation.navigate('Book', { id: b.id })} />
                <View style={{ position: 'absolute', top: 8, left: 8 }}>
                  <IconButton name="heartf" label={`حذف «${b.title}» از علاقه‌مندی‌ها`} color={colors.red} bg={colors.card} size={36} onPress={() => unfav(b.id, b.title)} />
                </View>
              </View>
            ))}
          </View>
        </ScrollView>
      )}
    </SafeAreaView>
  );
}
