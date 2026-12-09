// Picking one image or PDF for a support ticket (expo-document-picker: the system file picker on Android, a file
// input on the web, where iPhones offer the photo library and camera too). The server checks the type again from the
// file's content and refuses anything over 4 MB.
import * as DocumentPicker from 'expo-document-picker';
import { Platform } from 'react-native';
import type { PickedFile } from '../api';
import { fa } from '../theme';

export const MAX_ATTACHMENT_MB = 4;
const TYPES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];
const BY_EXT: Record<string, string> = { jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', webp: 'image/webp', pdf: 'application/pdf' };

export type PickResult = { file: PickedFile } | { error: string } | null;

/** Opens the picker (call it straight from a press: browsers need the tap). null = cancelled. */
export async function pickAttachment(): Promise<PickResult> {
  let res: DocumentPicker.DocumentPickerResult;
  try {
    res = await DocumentPicker.getDocumentAsync({ type: TYPES, multiple: false, copyToCacheDirectory: true, base64: false });
  } catch {
    return { error: 'انتخاب فایل ممکن نشد. دوباره تلاش کنید.' };
  }
  if (res.canceled || !res.assets?.length) return null;
  const a = res.assets[0];
  const ext = (a.name.split('.').pop() ?? '').toLowerCase();
  const mime = (a.mimeType && TYPES.includes(a.mimeType) ? a.mimeType : BY_EXT[ext]) ?? '';
  if (!mime) return { error: 'فقط تصویر (JPG، PNG، WebP) یا PDF را می‌توانید پیوست کنید.' };
  const size = a.size ?? (a.file as File | undefined)?.size;
  if (size && size > MAX_ATTACHMENT_MB * 1024 * 1024) return { error: `حجم فایل پیوست حداکثر ${fa(MAX_ATTACHMENT_MB)} مگابایت است.` };
  return { file: { uri: a.uri, name: a.name || `attachment.${ext || 'jpg'}`, mime, size, file: Platform.OS === 'web' ? a.file : undefined } };
}

/** 52341 → «۵۲ کیلوبایت», 1830000 → «۱٫۷ مگابایت» (Persian units: a Latin «KB» flips sides in RTL text) */
export function fileSize(bytes?: number | null): string {
  if (!bytes) return '';
  return bytes >= 1048576 ? `${fa((bytes / 1048576).toFixed(1)).replace('.', '٫')} مگابایت` : `${fa(Math.max(1, Math.round(bytes / 1024)))} کیلوبایت`;
}
