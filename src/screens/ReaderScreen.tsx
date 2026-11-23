import React, { useCallback, useEffect, useRef, useState } from 'react';
import { useRouteProgress } from '../components/motion';
import { View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { ReaderHost } from '../reader/ReaderHost';
import { useSecureScreen } from '../security/useSecureScreen';
import { useStore } from '../state/store';
import { Icon, T } from '../components/ui';
import type { ScreenProps } from '../navigation';

export default function ReaderScreen({ route, navigation }: ScreenProps<'Reader'>) {
  const { id } = route.params;
  const { owns, libItem, updateProgress, hydrated } = useStore();
  const { recording } = useSecureScreen(true);

  const owned = owns(id, 'ebook');
  const sample = !owned;
  // read once (the app renders only after the saved library is loaded): later progress updates must not move or reload the reader
  const [startPage] = useState(() => libItem(id, 'ebook')?.page);

  const onProgress = useCallback(
    (page: number, pages: number) => {
      if (!owned) return;
      updateProgress(id, 'ebook', { page, pages, progress: Math.max(0, Math.min(100, Math.round((page / pages) * 100))) });
    },
    [id, owned, updateProgress],
  );
  const onBuy = useCallback(() => {
    // opened from this book's page → just go back to it (React Navigation 7's navigate() would push a second copy)
    const { routes, index } = navigation.getState();
    const prev = routes[index - 1];
    if (prev?.name === 'Book' && (prev.params as { id?: string } | undefined)?.id === id) navigation.goBack();
    else navigation.navigate('Book', { id });
  }, [navigation, id]);
  const onClose = useCallback(() => navigation.goBack(), [navigation]);

  // keep the top progress bar running until the book is decrypted and rendered (max 10 s)
  const progress = useRouteProgress();
  const release = useRef<(() => void) | null>(null);
  useEffect(() => {
    release.current = progress.hold();
    const t = setTimeout(() => release.current?.(), 10000);
    return () => { clearTimeout(t); release.current?.(); };
  }, [progress, id]);
  const onReady = useCallback(() => release.current?.(), []);

  return (
    <SafeAreaView style={{ flex: 1, backgroundColor: '#E8E8EC' }} edges={['top', 'bottom']}>
      {hydrated ? (
        <ReaderHost key={id} bookId={id} startPage={startPage} sample={sample} onClose={onClose} onProgress={onProgress} onBuy={onBuy} onReady={onReady} />
      ) : null}
      {recording ? (
        <View style={{ position: 'absolute', top: 0, left: 0, right: 0, bottom: 0, backgroundColor: '#1F1F24', alignItems: 'center', justifyContent: 'center', gap: 12, padding: 32 }}>
          <Icon name="lock" size={40} color="#fff" />
          <T w="bold" size={17} color="#fff">ضبط یا اشتراک صفحه فعال است</T>
          <T size={13.5} color="#B4B6BF" style={{ textAlign: 'center', lineHeight: 26 }}>برای حفظ حقوق نویسنده و ناشر، تا وقتی ضبط صفحه روشن است متن کتاب نمایش داده نمی‌شود.</T>
        </View>
      ) : null}
    </SafeAreaView>
  );
}
