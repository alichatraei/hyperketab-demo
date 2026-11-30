// Opens Zibal's payment page. The bank returns to the backend's /payments/zibal/callback, which verifies
// the payment and then redirects to hyperketab://pay/result?ok=1&kind=order|topup&order=…&amount=…&ref=…
// (App.tsx deep links → PayResult, which re-syncs the store).
import { Linking, Platform } from 'react-native';
import { ApiError } from './index';

export async function openPayment(url: string) {
  if (!/^https:\/\//i.test(url)) throw new ApiError('آدرس درگاه پرداخت معتبر نیست.');
  if (Platform.OS === 'web') { window.location.assign(url); return; }
  try { await Linking.openURL(url); } catch { throw new ApiError('باز کردن درگاه پرداخت ممکن نشد.'); }
}
