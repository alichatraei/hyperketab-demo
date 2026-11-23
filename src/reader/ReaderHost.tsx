// Native: the same secure reader module, inside a WebView.
// READER_URL: app.json → expo.extra.readerUrl when set; in development the Expo dev server (which serves public/);
// otherwise the reader hosted next to the PWA. In production the licence/key exchange goes through the
// hyperketab-api WooCommerce plugin.
import React, { useMemo, useState } from 'react';
import Constants from 'expo-constants';
import { WebView, type WebViewMessageEvent } from 'react-native-webview';
import { handleReaderMessage, readerQuery, type ReaderHostProps } from './shared';

export type { ReaderHostProps } from './shared';

const extra = (Constants.expoConfig?.extra ?? {}) as { readerUrl?: unknown };
const hostUri = Constants.expoConfig?.hostUri;

export const READER_URL: string =
  typeof extra.readerUrl === 'string' && extra.readerUrl
    ? extra.readerUrl
    : __DEV__ && hostUri
      ? `http://${hostUri}/reader/index.html`
      : 'https://hyperketab.com/app/reader/index.html';

// scheme://host[:port] of the reader; the WebView may only show pages from there (dev http included)
const READER_ORIGIN = (/^[a-z][a-z0-9+.-]*:\/\/[^/?#]+/i.exec(READER_URL) || [READER_URL])[0];
const fromReader = (url?: string) => !!url && (url === READER_ORIGIN || url.startsWith(READER_ORIGIN + '/'));

export function ReaderHost({ bookId, startPage, sample, onClose, onProgress, onBuy, onReady }: ReaderHostProps) {
  // startPage is only the initial position: progress updates must not change the uri (that would reload the book)
  const [firstPage] = useState(startPage);
  const uri = useMemo(() => `${READER_URL}?${readerQuery(bookId, firstPage, sample, true)}`, [bookId, firstPage, sample]);

  const onMessage = (e: WebViewMessageEvent) => {
    if (e.nativeEvent.url && !fromReader(e.nativeEvent.url)) return;
    try {
      handleReaderMessage(JSON.parse(e.nativeEvent.data), { onClose, onProgress, onBuy, onReady });
    } catch {}
  };

  return (
    <WebView
      source={{ uri }}
      originWhitelist={[READER_ORIGIN]}
      onShouldStartLoadWithRequest={(req) => fromReader(req.url) || req.url === 'about:blank'}
      onMessage={onMessage}
      // anti-copy / anti-leak
      allowsLinkPreview={false}
      textInteractionEnabled={false}
      setSupportMultipleWindows={false}
      javaScriptCanOpenWindowsAutomatically={false}
      allowFileAccess={false}
      allowsBackForwardNavigationGestures={false}
      mixedContentMode="never"
      // the reader keeps highlights in localStorage and the encrypted offline copy in IndexedDB
      domStorageEnabled
      bounces={false}
      overScrollMode="never"
      webviewDebuggingEnabled={__DEV__}
      style={{ flex: 1, backgroundColor: '#E8E8EC' }}
    />
  );
}
