// Web only: shown instead of the app when it is opened in a browser tab rather than from the home screen.
// The platform itself never renders here — only install instructions for the visitor's device.
import React, { useEffect, useState } from 'react';
import { Animated, Easing, ScrollView, View } from 'react-native';
import * as Clipboard from 'expo-clipboard';
import { SafeAreaView, useSafeAreaInsets } from 'react-native-safe-area-context';
import { colors } from '../theme';
import { Button, Icon, Logo, s, T } from './ui';
import { Appear } from './motion';
import { clearInstallPrompt, installPrompt, webPlatform } from '../web/install';

type Step = { icon: string; t: string; d?: string };

/** The Windows desktop app (desktop/ in this repo); the server sends this address on to the newest installer. */
const WINDOWS_APP = 'https://api.hyperketab.com/downloads/hyperketab-windows.exe';

const STEPS: Record<string, Step[]> = {
  'ios-safari': [
    { icon: 'iosshare', t: 'دکمه «اشتراک‌گذاری» را بزنید', d: 'مربع با فلش رو به بالا، پایین صفحه Safari' },
    { icon: 'plussq', t: 'گزینه «Add to Home Screen» را بزنید', d: 'اگر نمی‌بینید، فهرست را کمی بالا بکشید' },
    { icon: 'check', t: 'روی «Add» بزنید و اپ را از صفحه اصلی باز کنید', d: 'آیکون هایپر کتاب کنار بقیه اپ‌ها می‌نشیند' },
  ],
  'ios-other': [
    { icon: 'copy', t: 'لینک را کپی کنید و در Safari باز کنید', d: 'نصب روی صفحه اصلی آیفون فقط از Safari کامل کار می‌کند' },
    { icon: 'iosshare', t: 'در Safari دکمه «اشتراک‌گذاری» را بزنید' },
    { icon: 'plussq', t: '«Add to Home Screen» و بعد «Add» را بزنید' },
  ],
  'in-app': [
    { icon: 'dots', t: 'منوی ⋯ بالای صفحه را باز کنید', d: 'این صفحه داخل تلگرام، اینستاگرام یا پیام‌رسان باز شده است' },
    { icon: 'cl', t: '«Open in Safari» یا «باز کردن در مرورگر» را بزنید', d: 'یا لینک را کپی کنید و در مرورگر گوشی باز کنید' },
    { icon: 'plussq', t: 'از مرورگر، هایپر کتاب را به صفحه اصلی اضافه کنید' },
  ],
  android: [
    { icon: 'dots', t: 'منوی ⋮ مرورگر کروم را باز کنید', d: 'بالای صفحه، کنار نوار آدرس' },
    { icon: 'download', t: '«نصب برنامه» یا «Add to Home screen» را بزنید' },
    { icon: 'check', t: 'هایپر کتاب را از صفحه اصلی گوشی باز کنید' },
  ],
  desktop: [
    { icon: 'devices', t: 'هایپر کتاب برای گوشی ساخته شده است', d: 'همین لینک را روی آیفون یا اندروید باز کنید' },
    { icon: 'plussq', t: 'آن را به صفحه اصلی گوشی اضافه کنید' },
    { icon: 'check', t: 'از آیکون روی صفحه اصلی وارد شوید' },
  ],
};

const TITLE: Record<string, string> = {
  'ios-safari': 'هایپر کتاب را روی آیفون نصب کنید',
  'ios-other': 'برای نصب، لینک را در Safari باز کنید',
  'in-app': 'لینک را در مرورگر باز کنید',
  android: 'هایپر کتاب را روی گوشی نصب کنید',
  desktop: 'هایپر کتاب را روی گوشی باز کنید',
};

function BounceArrow() {
  const [v] = useState(() => new Animated.Value(0));
  useEffect(() => {
    const loop = Animated.loop(Animated.sequence([
      Animated.timing(v, { toValue: 1, duration: 650, easing: Easing.inOut(Easing.quad), useNativeDriver: false }),
      Animated.timing(v, { toValue: 0, duration: 650, easing: Easing.inOut(Easing.quad), useNativeDriver: false }),
    ]));
    loop.start();
    return () => loop.stop();
  }, [v]);
  return (
    <Animated.View accessibilityElementsHidden importantForAccessibility="no-hide-descendants"
      style={{ alignItems: 'center', gap: 2, transform: [{ translateY: v.interpolate({ inputRange: [0, 1], outputRange: [0, 10] }) }] }}>
      <T w="bold" size={12.5} color={colors.red}>دکمه اشتراک‌گذاری Safari این پایین است</T>
      <Icon name="cd" size={30} color={colors.red} stroke={2.4} />
    </Animated.View>
  );
}

export default function InstallGate() {
  const insets = useSafeAreaInsets();
  const p = webPlatform();
  const [canPrompt, setCanPrompt] = useState(() => !!installPrompt());
  const [installed, setInstalled] = useState(false);
  const [copied, setCopied] = useState(false);
  const isIPad = typeof navigator !== 'undefined' && (/iPad/.test(navigator.userAgent) || (/Macintosh/.test(navigator.userAgent) && navigator.maxTouchPoints > 1));
  const windows = p === 'desktop' && typeof navigator !== 'undefined' && /Windows/.test(navigator.userAgent);

  useEffect(() => {
    const ready = () => setCanPrompt(true);
    const done = () => { setInstalled(true); clearInstallPrompt(); };
    window.addEventListener('hk-install-ready', ready);
    window.addEventListener('appinstalled', done);
    return () => { window.removeEventListener('hk-install-ready', ready); window.removeEventListener('appinstalled', done); };
  }, []);

  const install = async () => {
    const ev = installPrompt();
    if (!ev) return;
    await ev.prompt();
    const { outcome } = await ev.userChoice;
    if (outcome === 'accepted') setInstalled(true);
    clearInstallPrompt();
    setCanPrompt(false);
  };
  const copy = async () => {
    try { await Clipboard.setStringAsync(window.location.href); setCopied(true); setTimeout(() => setCopied(false), 2000); } catch { /* clipboard blocked */ }
  };

  const steps = STEPS[p];
  return (
    <SafeAreaView style={[s.screen, { backgroundColor: colors.bg }]}>
      <ScrollView contentContainerStyle={{ flexGrow: 1, padding: 24, paddingBottom: 24 + insets.bottom, gap: 22, maxWidth: 520, width: '100%', alignSelf: 'center' }}>
        <Appear style={{ alignItems: 'center', gap: 10, paddingTop: 24 }}>
          <View style={[{ width: 92, height: 92, borderRadius: 24, backgroundColor: colors.card, alignItems: 'center', justifyContent: 'center' }, s.coverShadow]}>
            <Logo size={62} />
          </View>
          <T w="extrabold" size={24} accessibilityRole="header">هایپر <T w="extrabold" size={24} color={colors.red}>کتاب</T></T>
          <T size={14} color={colors.text2}>بخوان، بشنو، ورق بزن.</T>
        </Appear>

        <Appear delay={80} style={{ gap: 6 }}>
          <T w="extrabold" size={20} style={{ textAlign: 'center' }}>{installed ? 'نصب شد!' : windows ? 'هایپر کتاب را روی ویندوز نصب کنید' : TITLE[p]}</T>
          <T size={14} color={colors.text2} style={{ textAlign: 'center', lineHeight: 25 }}>
            {installed
              ? 'هایپر کتاب را از آیکون روی صفحه اصلی گوشی باز کنید.'
              : windows
                ? 'برای حفاظت از کتاب‌ها، هایپر کتاب در مرورگر باز نمی‌شود. برنامه ویندوز را نصب کنید، یا همین لینک را روی گوشی باز کنید.'
                : 'برای حفاظت از کتاب‌ها و تجربه تمام‌صفحه، هایپر کتاب فقط بعد از نصب روی صفحه اصلی اجرا می‌شود و در مرورگر باز نمی‌شود.'}
          </T>
        </Appear>

        {!installed ? (
          <>
            {canPrompt && (p === 'android' || p === 'desktop') ? (
              <Appear delay={140}><Button title="نصب هایپر کتاب" icon="download" onPress={install} /></Appear>
            ) : null}
            {windows ? (
              <Appear delay={150} style={{ gap: 6 }}>
                <Button variant={canPrompt ? 'secondary' : undefined} title="دانلود نسخه ویندوز" icon="download" onPress={() => window.location.assign(WINDOWS_APP)} />
                <T size={12.5} color={colors.text2} style={{ textAlign: 'center' }}>برنامه هایپر کتاب برای ویندوز ۱۰ و ۱۱</T>
              </Appear>
            ) : null}

            <Appear delay={180} style={{ backgroundColor: colors.soft, borderRadius: 20, padding: 18, gap: 18 }}>
              {steps.map((st, i) => (
                <View key={st.t} style={[s.row, { gap: 14, alignItems: 'flex-start' }]}>
                  <View style={{ width: 30, height: 30, borderRadius: 15, backgroundColor: colors.ink, alignItems: 'center', justifyContent: 'center' }}>
                    <T w="bold" size={14} color={colors.bg}>{'۱۲۳'[i]}</T>
                  </View>
                  <View style={{ flex: 1, gap: 2 }}>
                    <T w="bold" size={15}>{st.t}</T>
                    {st.d ? <T size={12.5} color={colors.text2}>{st.d}</T> : null}
                  </View>
                  <View style={{ width: 42, height: 42, borderRadius: 12, backgroundColor: colors.card, alignItems: 'center', justifyContent: 'center' }}>
                    <Icon name={st.icon} size={22} color={st.icon === 'iosshare' || st.icon === 'plussq' ? '#0A84FF' : colors.ink} />
                  </View>
                </View>
              ))}
            </Appear>

            {p !== 'ios-safari' && p !== 'android' ? (
              <Appear delay={220}>
                <Button variant="secondary" icon={copied ? 'check' : 'copy'} title={copied ? 'لینک کپی شد' : 'کپی لینک'} onPress={copy} />
              </Appear>
            ) : null}
          </>
        ) : null}

        <View style={{ flex: 1 }} />
        {p === 'ios-safari' && !installed && !isIPad ? <BounceArrow /> : null}
      </ScrollView>
    </SafeAreaView>
  );
}
