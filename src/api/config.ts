// Settings the admin edits in the panel («تنظیمات اپ»): support contacts, FAQ, feature switches.
// Live: GET /app/config, cached on the device so the support screen works offline. Demo: built-in values.
import { useEffect, useState } from 'react';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { FAQ, SUPPORT } from '../data/books';
import { api, API, AppConfig } from './index';

const KEY = 'hk-app-config-v1';
const DEMO: AppConfig = {
  support: { phone: SUPPORT.phone, email: SUPPORT.email, hours: SUPPORT.hours },
  faq: FAQ.map(([q, a]) => ({ q, a })),
  invite: { enabled: true },
};
const EMPTY: AppConfig = { support: { phone: null, email: null, hours: null }, faq: [], invite: { enabled: false } };

let current: AppConfig = API.mock ? DEMO : EMPTY;
let loaded = API.mock;
const listeners = new Set<(c: AppConfig) => void>();

async function refresh() {
  if (API.mock) return;
  if (!loaded) {
    loaded = true;
    try {
      const raw = await AsyncStorage.getItem(KEY);
      if (raw) { current = JSON.parse(raw); listeners.forEach((l) => l(current)); }
    } catch {}
  }
  try {
    current = await api.appConfig();
    listeners.forEach((l) => l(current));
    AsyncStorage.setItem(KEY, JSON.stringify(current)).catch(() => {});
  } catch {}
}

/** The admin-set app config; the built-in FAQ fills in while the server has none. */
export function useAppConfig(): AppConfig & { faqOrDefault: { q: string; a: string }[] } {
  const [cfg, setCfg] = useState(current);
  useEffect(() => {
    listeners.add(setCfg);
    refresh();
    return () => { listeners.delete(setCfg); };
  }, []);
  return { ...cfg, faqOrDefault: cfg.faq.length ? cfg.faq : FAQ.map(([q, a]) => ({ q, a })) };
}
