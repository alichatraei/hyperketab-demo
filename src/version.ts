// The app version from app.json (expo.version) in Persian digits, e.g. ۱٫۰٫۱ — one source for every screen.
import Constants from 'expo-constants';
import { fa } from './theme';

export const VERSION = fa(Constants.expoConfig?.version ?? '1.0.0').replace(/\./g, '٫');
