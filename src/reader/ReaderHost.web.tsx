// Web/PWA: the secure reader is a standalone web module (public/reader) loaded in a same-origin iframe.
// The native app loads the very same module in a WebView (ReaderHost.tsx) — one reader, one codebase.
import React, { useEffect, useMemo, useRef, useState } from 'react';
import { answerReaderNeed, handleReaderMessage, readerQuery, type ReaderHostProps } from './shared';

export type { ReaderHostProps } from './shared';

export function ReaderHost({ bookId, startPage, sample, onClose, onProgress, onBuy, onReady }: ReaderHostProps) {
  const frame = useRef<HTMLIFrameElement | null>(null);
  // latest callbacks without re-subscribing
  const cb = useRef({ onClose, onProgress, onBuy, onReady });
  useEffect(() => { cb.current = { onClose, onProgress, onBuy, onReady }; });
  const book = useRef({ bookId, sample: !!sample });
  useEffect(() => { book.current = { bookId, sample: !!sample }; });

  // startPage is only the initial position: progress updates must not change src (that would reload the book)
  const [firstPage] = useState(startPage);
  const src = useMemo(() => `reader/index.html?${readerQuery(bookId, firstPage, sample)}`, [bookId, firstPage, sample]);

  useEffect(() => {
    const onMsg = (e: MessageEvent) => {
      // accept only our own reader: same origin AND sent by this very iframe
      if (e.origin !== window.location.origin) return;
      if (!frame.current || e.source !== frame.current.contentWindow) return;
      handleReaderMessage(e.data, {
        ...cb.current,
        // live: licence + encrypted file from the API, posted back to this iframe only
        onNeed: (what) => {
          answerReaderNeed(book.current.bookId, book.current.sample, what).then((r) => {
            if (r) frame.current?.contentWindow?.postMessage(r, window.location.origin);
          });
        },
      });
    };
    window.addEventListener('message', onMsg);
    return () => window.removeEventListener('message', onMsg);
  }, []);

  return React.createElement('iframe', {
    ref: frame,
    src,
    title: 'کتاب‌خوان امن هایپر کتاب',
    style: { border: 0, flex: 1, width: '100%', height: '100%', minHeight: 0, display: 'block', background: '#E8E8EC' },
  });
}
