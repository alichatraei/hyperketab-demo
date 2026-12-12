// Web-only helpers for the "install to home screen first" gate.
import { Platform } from 'react-native';

type Nav = Navigator & { standalone?: boolean };

/** What the desktop app (desktop/ in this repo, Electron) puts on `window.hkDesktop` from its preload script. */
export type DesktopApp = { platform: string; version: string; secure: (on: boolean) => void };

/** The Windows desktop app, which loads this web app in its own window; undefined in a browser or on a phone. */
export function desktopApp(): DesktopApp | undefined {
  if (Platform.OS !== 'web' || typeof window === 'undefined') return undefined;
  return (window as Window & { hkDesktop?: DesktopApp }).hkDesktop;
}

/** True when the web app runs from the home screen / as an installed app (not in a browser tab). */
export function isStandalone(): boolean {
  if (Platform.OS !== 'web' || typeof window === 'undefined') return true;
  if (desktopApp()) return true;
  const mm = (q: string) => !!window.matchMedia && window.matchMedia(q).matches;
  return (navigator as Nav).standalone === true || mm('(display-mode: standalone)') || mm('(display-mode: fullscreen)') || mm('(display-mode: minimal-ui)');
}

export type WebPlatform = 'ios-safari' | 'ios-other' | 'in-app' | 'android' | 'desktop';

export function webPlatform(): WebPlatform {
  if (typeof navigator === 'undefined') return 'desktop';
  const ua = navigator.userAgent;
  // In-app browsers (Instagram, Telegram, WhatsApp…) cannot add to the home screen.
  if (/Instagram|FBAN|FBAV|Telegram|WhatsApp|LinkedInApp|Line\/|Snapchat|Twitter|; wv\)/i.test(ua)) return 'in-app';
  if (/Android/i.test(ua)) return 'android';
  // iPadOS Safari reports a Mac user agent; it is the only "Mac" with a touch screen.
  const ios = /iPhone|iPad|iPod/.test(ua) || (/Macintosh/.test(ua) && navigator.maxTouchPoints > 1);
  if (ios) return /CriOS|FxiOS|EdgiOS|OPiOS|YaBrowser|DuckDuckGo|GSA\//.test(ua) ? 'ios-other' : 'ios-safari';
  return 'desktop';
}

type InstallEvent = Event & { prompt: () => Promise<void>; userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }> };
type HkWindow = Window & { __hkInstall?: InstallEvent };

/** The deferred `beforeinstallprompt` captured in public/index.html (Chrome on Android/desktop). */
export const installPrompt = () => (typeof window === 'undefined' ? undefined : (window as HkWindow).__hkInstall);
export const clearInstallPrompt = () => { if (typeof window !== 'undefined') (window as HkWindow).__hkInstall = undefined; };
