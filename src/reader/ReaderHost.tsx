// Native: the same secure reader module, inside a WebView.
// READER_URL: app.json → expo.extra.readerUrl when set; in development the Expo dev server (which serves public/);
// otherwise the reader hosted next to the PWA. In production the licence/key exchange goes through the
// hyperketab-api WooCommerce plugin.
import React, { useMemo, useRef, useState } from 'react';
import { Platform } from 'react-native';
import Constants from 'expo-constants';
import { Paths } from 'expo-file-system';
import { WebView, type WebViewMessageEvent } from 'react-native-webview';
import { answerReaderNeed, handleReaderMessage, readerQuery, type ReaderHostProps } from './shared';

export type { ReaderHostProps } from './shared';

const extra = (Constants.expoConfig?.extra ?? {}) as { readerUrl?: unknown };
const hostUri = Constants.expoConfig?.hostUri;

// Release builds ship the reader + encrypted books inside the app (plugins/with-native-reader.js):
// Android as APK assets, iOS as an `hk` folder in the app bundle.
function bundledBase(): string {
  if (Platform.OS === 'android') return 'file:///android_asset/hk/';
  if (Platform.OS === 'ios') {
    try { return Paths.bundle.uri.replace(/\/?$/, '/') + 'hk/'; } catch { return ''; }
  }
  return '';
}
const BUNDLED = bundledBase();

export const READER_URL: string =
  typeof extra.readerUrl === 'string' && extra.readerUrl
    ? extra.readerUrl
    : __DEV__ && hostUri
      ? `http://${hostUri}/reader/index.html`
      : BUNDLED
        ? `${BUNDLED}reader/index.html`
        : 'https://hyperketab.com/app/reader/index.html';

const LOCAL = !!BUNDLED && READER_URL.startsWith(BUNDLED);
// Where the WebView may navigate: the reader's origin (scheme://host[:port]) or, for the bundled copy,
// only our own `hk` folder — never other files on the device.
const READER_ORIGIN = LOCAL ? BUNDLED.slice(0, -1) : (/^[a-z][a-z0-9+.-]*:\/\/[^/?#]+/i.exec(READER_URL) || [READER_URL])[0];
const fromReader = (url?: string) => !!url && (url === READER_ORIGIN || url.startsWith(READER_ORIGIN + '/'));
// A message carries its page's address on iOS but only its origin on Android, and a file:// page (the bundled reader)
// has no origin: it arrives as the string "null". Navigation is locked to our `hk` folder, so such a page is ours.
const sentByReader = (url?: string) => fromReader(url) || (LOCAL && (url === 'null' || url === 'file://'));

export function ReaderHost({ bookId, startPage, sample, onClose, onProgress, onBuy, onReady }: ReaderHostProps) {
  // startPage is only the initial position: progress updates must not change the uri (that would reload the book)
  const [firstPage] = useState(startPage);
  const uri = useMemo(() => `${READER_URL}?${readerQuery(bookId, firstPage, sample, true)}`, [bookId, firstPage, sample]);
  const web = useRef<React.ComponentRef<typeof WebView>>(null);

  const onMessage = (e: WebViewMessageEvent) => {
    if (e.nativeEvent.url && !sentByReader(e.nativeEvent.url)) return;
    try {
      handleReaderMessage(JSON.parse(e.nativeEvent.data), {
        onClose, onProgress, onBuy, onReady,
        // live: licence + encrypted file from the API, posted back into the reader
        onNeed: (what) => { answerReaderNeed(bookId, !!sample, what).then((r) => { if (r) web.current?.postMessage(JSON.stringify(r)); }); },
      });
    } catch {}
  };

  return (
    <WebView
      ref={web}
      source={{ uri }}
      originWhitelist={LOCAL ? ['file://*'] : [READER_ORIGIN]}
      onShouldStartLoadWithRequest={(req) => fromReader(req.url) || req.url === 'about:blank'}
      onMessage={onMessage}
      // anti-copy / anti-leak
      allowsLinkPreview={false}
      textInteractionEnabled={false}
      setSupportMultipleWindows={false}
      javaScriptCanOpenWindowsAutomatically={false}
      // the bundled reader loads its own scripts/books from the app's `hk` folder (navigation is locked to it above)
      allowFileAccess={LOCAL}
      allowingReadAccessToURL={LOCAL ? BUNDLED : undefined}
      allowFileAccessFromFileURLs={LOCAL}
      allowUniversalAccessFromFileURLs={false}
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
