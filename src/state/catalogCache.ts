// The live catalogue's copy on the device (instant start, works offline).
// Native: a file in the app's documents folder. Android's AsyncStorage cannot read back a value over
// 2 MB (SQLite CursorWindow) and the catalogue's descriptions alone are several MB, so a cached copy
// there made every later start fail. Web: localStorage, as before.
import { Platform } from 'react-native';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { File, Paths } from 'expo-file-system';

const KEY = 'hk-catalog-v1';
const NATIVE = Platform.OS !== 'web';
const file = () => new File(Paths.document, `${KEY}.json`);

export async function readCatalogCache(): Promise<string | null> {
  if (!NATIVE) return AsyncStorage.getItem(KEY);
  AsyncStorage.removeItem(KEY).catch(() => {}); // where 1.0.1 builds kept it: frees AsyncStorage's 6 MB
  const f = file();
  return f.exists ? f.text() : null;
}

export async function writeCatalogCache(json: string): Promise<void> {
  if (!NATIVE) return AsyncStorage.setItem(KEY, json);
  await file().write(json);
}
