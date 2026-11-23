// Motion primitives. One easing family (ease-out "quint") and three durations keep the app's movement
// consistent; everything collapses to instant when the OS "reduce motion" setting is on.
import React, { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import { AccessibilityInfo, Animated, Easing, Platform, Pressable, PressableProps, StyleProp, View, ViewStyle } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { colors, PHYS_RIGHT } from '../theme';

const ND = Platform.OS !== 'web';
let reduce = false;
AccessibilityInfo.isReduceMotionEnabled?.().then((v) => { reduce = !!v; }).catch(() => {});
AccessibilityInfo.addEventListener?.('reduceMotionChanged', (v) => { reduce = !!v; });
export const reducedMotion = () => reduce;

export const EASE_OUT = Easing.bezier(0.22, 1, 0.36, 1);
export const DUR = { fast: 120, base: 240, slow: 420 };

const APressable = Animated.createAnimatedComponent(Pressable);
type PressStyle = StyleProp<ViewStyle> | ((s: { pressed: boolean }) => StyleProp<ViewStyle>);

/** Pressable that sinks slightly on touch and springs back on release (no layout shift). */
export function PressScale({ style, scaleTo = 0.965, onPressIn, onPressOut, children, ...p }: Omit<PressableProps, 'style' | 'children'> & { style?: PressStyle; scaleTo?: number; children?: React.ReactNode }) {
  const [v] = useState(() => new Animated.Value(1));
  const [pressed, setPressed] = useState(false);
  const go = (x: number, spring: boolean) => {
    if (reduce) { v.setValue(1); return; }
    (spring
      ? Animated.spring(v, { toValue: x, useNativeDriver: ND, speed: 30, bounciness: 7 })
      : Animated.timing(v, { toValue: x, duration: 90, easing: Easing.out(Easing.quad), useNativeDriver: ND })).start();
  };
  const st = typeof style === 'function' ? style({ pressed }) : style;
  return (
    <APressable {...p}
      onPressIn={(e) => { setPressed(true); go(scaleTo, false); onPressIn?.(e); }}
      onPressOut={(e) => { setPressed(false); go(1, true); onPressOut?.(e); }}
      style={[st, { transform: [{ scale: v }] }]}>
      {children}
    </APressable>
  );
}

/** Fades + rises into place on mount. Pass `delay` (e.g. index × 50) to stagger a list. */
export function Appear({ children, delay = 0, from = 14, style }: { children: React.ReactNode; delay?: number; from?: number; style?: StyleProp<ViewStyle> }) {
  const [v] = useState(() => new Animated.Value(reduce ? 1 : 0));
  useEffect(() => {
    if (reduce) return;
    Animated.timing(v, { toValue: 1, duration: DUR.slow, delay: Math.min(delay, 400), easing: EASE_OUT, useNativeDriver: ND }).start();
  }, [v, delay]);
  return <Animated.View style={[style, { opacity: v, transform: [{ translateY: v.interpolate({ inputRange: [0, 1], outputRange: [from, 0] }) }] }]}>{children}</Animated.View>;
}

/** Returns a scale value that "pops" every time `key` changes (badge counts, hearts…). */
export function useBump(key: unknown) {
  const [v] = useState(() => new Animated.Value(1));
  const first = useRef(true);
  useEffect(() => {
    if (first.current) { first.current = false; return; }
    if (reduce) return;
    v.setValue(0.55);
    Animated.spring(v, { toValue: 1, useNativeDriver: ND, speed: 16, bounciness: 16 }).start();
  }, [key, v]);
  return v;
}

/**
 * Web-only screen transition (native-stack animates natively on iOS/Android).
 * push: slides in from the left (RTL forward), modal: rises from below, fade: cross-fade.
 */
export function ScreenEnter({ kind = 'push', children }: { kind?: 'push' | 'modal' | 'fade'; children: React.ReactNode }) {
  const animate = Platform.OS === 'web' && !reduce;
  const [v] = useState(() => new Animated.Value(animate ? 0 : 1));
  useEffect(() => {
    if (!animate) return;
    Animated.timing(v, { toValue: 1, duration: kind === 'modal' ? 340 : 300, easing: EASE_OUT, useNativeDriver: false }).start();
  }, [v, animate, kind]);
  const t = kind === 'modal'
    ? [{ translateY: v.interpolate({ inputRange: [0, 1], outputRange: [60, 0] }) }]
    : kind === 'push' ? [{ translateX: v.interpolate({ inputRange: [0, 1], outputRange: [-36, 0] }) }] : [];
  return <Animated.View style={{ flex: 1, opacity: v, transform: t }}>{children}</Animated.View>;
}

/* ---------- route progress bar ---------- */
type ProgressCtl = { start: () => void; hold: () => () => void };
const ProgressCtx = createContext<ProgressCtl>({ start: () => {}, hold: () => () => {} });
export const useRouteProgress = () => useContext(ProgressCtx);

/**
 * Thin brand-red bar at the top that runs on every route change. Screens that really load something
 * (the reader decrypting a book) call `hold()` and release it when ready, so the bar reflects real work.
 */
export function RouteProgressProvider({ children }: { children: React.ReactNode }) {
  const insets = useSafeAreaInsets();
  const [w] = useState(() => new Animated.Value(0));
  const [o] = useState(() => new Animated.Value(0));
  const holds = useRef(0);
  const anim = useRef<Animated.CompositeAnimation | null>(null);
  const running = useRef(false);

  const finish = useCallback(() => {
    anim.current?.stop();
    anim.current = Animated.sequence([
      Animated.timing(w, { toValue: 1, duration: 180, easing: EASE_OUT, useNativeDriver: false }),
      Animated.timing(o, { toValue: 0, duration: 260, delay: 60, useNativeDriver: false }),
    ]);
    anim.current.start(() => { running.current = false; });
  }, [w, o]);

  const trickle = useCallback(() => {
    anim.current?.stop();
    anim.current = Animated.timing(w, { toValue: 0.94, duration: 6000, easing: Easing.out(Easing.cubic), useNativeDriver: false });
    anim.current.start();
  }, [w]);

  const start = useCallback(() => {
    anim.current?.stop();
    running.current = true;
    w.setValue(0.06);
    o.setValue(1);
    anim.current = Animated.timing(w, { toValue: 0.72, duration: 260, easing: Easing.out(Easing.cubic), useNativeDriver: false });
    anim.current.start(({ finished }) => {
      if (!finished) return;
      if (holds.current > 0) trickle(); else finish();
    });
  }, [w, o, finish, trickle]);

  const hold = useCallback(() => {
    holds.current += 1;
    if (!running.current) { running.current = true; o.setValue(1); w.setValue(0.1); trickle(); }
    let released = false;
    return () => {
      if (released) return;
      released = true;
      holds.current = Math.max(0, holds.current - 1);
      if (holds.current === 0) finish();
    };
  }, [o, w, finish, trickle]);

  const ctl = useMemo<ProgressCtl>(() => ({ start, hold }), [start, hold]);

  return (
    <ProgressCtx.Provider value={ctl}>
      {children}
      <View pointerEvents="none" accessibilityElementsHidden importantForAccessibility="no-hide-descendants"
        style={{ position: 'absolute', top: insets.top, left: 0, right: 0, height: 3, zIndex: 999 }}>
        <Animated.View style={{ position: 'absolute', top: 0, bottom: 0, [PHYS_RIGHT]: 0, opacity: o, backgroundColor: colors.red, borderRadius: 2,
          width: w.interpolate({ inputRange: [0, 1], outputRange: ['0%', '100%'] }),
          shadowColor: colors.red, shadowOpacity: 0.6, shadowRadius: 4, shadowOffset: { width: 0, height: 0 } }} />
      </View>
    </ProgressCtx.Provider>
  );
}
