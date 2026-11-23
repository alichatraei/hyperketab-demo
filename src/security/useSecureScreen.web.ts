// Web / PWA (iOS home-screen web app).
// Browsers expose no screenshot or screen-recording API, so the reader relies on:
// encrypted delivery, in-memory decryption, canvas rendering with a burned-in watermark,
// blocked copy/print/save shortcuts, and hiding the page when the app goes to the background.
import { useEffect, useState } from 'react';

export function useSecureScreen(enabled = true) {
  const [hidden, setHidden] = useState(false);
  useEffect(() => {
    if (!enabled || typeof document === 'undefined') return;
    const onVis = () => setHidden(document.visibilityState !== 'visible');
    document.addEventListener('visibilitychange', onVis);
    return () => document.removeEventListener('visibilitychange', onVis);
  }, [enabled]);
  return { recording: hidden, status: undefined };
}
