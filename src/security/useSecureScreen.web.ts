// Web / PWA (iOS home-screen web app).
// Browsers expose no screenshot or screen-recording API, so the reader relies on:
// encrypted delivery, in-memory decryption, canvas rendering with a burned-in watermark,
// blocked copy/print/save shortcuts, and hiding the page when the app goes to the background.
// The Windows desktop app also hides its window from screenshots and screen recording while the reader is open.
import { useEffect, useState } from 'react';
import { desktopApp } from '../web/install';

export function useSecureScreen(enabled = true) {
  const [hidden, setHidden] = useState(false);
  useEffect(() => {
    const desktop = desktopApp();
    if (!enabled || !desktop) return;
    desktop.secure(true);
    return () => desktop.secure(false);
  }, [enabled]);
  useEffect(() => {
    if (!enabled || typeof document === 'undefined') return;
    const onVis = () => setHidden(document.visibilityState !== 'visible');
    document.addEventListener('visibilitychange', onVis);
    return () => document.removeEventListener('visibilitychange', onVis);
  }, [enabled]);
  return { recording: hidden, status: undefined };
}
