// Native (Android + iOS build distributed via Sibapp/Sibche).
// Android → FLAG_SECURE (real block of screenshots/recording/cast).
// iOS     → secure-layer trick + capture detection + app-switcher blur (best effort; iOS has no official block API).
import { useEffect, useState } from 'react';
import { CaptureProtection, useCaptureProtection } from 'react-native-capture-protection';

export function useSecureScreen(enabled = true) {
  const { status } = useCaptureProtection();
  const [recording, setRecording] = useState(false);

  useEffect(() => {
    if (!enabled) return;
    CaptureProtection.prevent({ screenshot: true, record: true, appSwitcher: true });
    return () => {
      // FLAG_SECURE is per-window: always release it when leaving the reader.
      CaptureProtection.allow();
    };
  }, [enabled]);

  useEffect(() => {
    let alive = true;
    CaptureProtection.isScreenRecording().then((v) => alive && setRecording(!!v)).catch(() => {});
    return () => { alive = false; };
  }, [status]);

  return { recording, status };
}
