import React, { createContext, useCallback, useContext, useEffect, useRef, useState } from 'react';
import {
  ActivityIndicator, Animated, Image, KeyboardAvoidingView, Modal, Platform, Pressable, ScrollView, StyleProp, Text, TextInput,
  TextInputProps, TextProps, TextStyle, View, ViewStyle,
} from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { SvgXml } from 'react-native-svg';
import { colors, family, fa, PHYS_LEFT, PHYS_RIGHT, price, radius, Weight } from '../theme';
import { Book, COVER, FORMAT_LABEL, FormatKey, lowestPrice } from '../data/books';
import { CAT_ICONS, ICONS } from './iconData';
import { ACCENTS, HK_ICONS } from './hkIcons';
import { Appear, PressScale, useBump } from './motion';
import { CoverArt } from './BookCover';

/* ---------- text ---------- */
type TProps = TextProps & { w?: Weight; size?: number; color?: string; style?: StyleProp<TextStyle> };
export function T({ w = 'regular', size = 14, color, style, ...rest }: TProps) {
  return <Text {...rest} style={[{ fontFamily: family[w], fontSize: size, color: color ?? colors.ink, lineHeight: Math.round(size * 1.75), writingDirection: 'rtl' }, style]} />;
}

/* ---------- icons ---------- */
const ALL_ICONS = { ...ICONS, ...HK_ICONS };
/**
 * `duo` adds the brand accent (see hkIcons.ts) under the strokes; `accent` overrides its colour.
 * Use duo for navigation, headers, list rows and empty states — not on coloured buttons.
 */
export function Icon({ name, size = 22, color, stroke = 1.8, duo, accent }: { name: string; size?: number; color?: string; stroke?: number; duo?: boolean; accent?: string }) {
  const ic = ALL_ICONS[name];
  if (!ic) return null;
  const c = color ?? colors.ink;
  const ac = duo ? ACCENTS[name] : undefined;
  const under = ac && ac.d ? `<g fill="${accent ?? colors.red}" fill-opacity="${ac.o ?? 1}" stroke="none">${ac.d}</g>` : '';
  const xml = ic.f
    ? `<svg viewBox="0 0 24 24" fill="${c}">${ic.d}</svg>`
    : `<svg viewBox="0 0 24 24" fill="none" stroke="${c}" stroke-width="${stroke}" stroke-linecap="round" stroke-linejoin="round">${under}${ic.d}</svg>`;
  return <SvgXml xml={xml} width={size} height={size} />;
}

// Website (WooCommerce) category slugs → the closest drawn icon; anything unknown gets a book.
const CAT_ALIASES: [RegExp, string][] = [
  [/psych|self|mind|esteem|personal|develop|habit|success|motiv|روان|ذهن|خود|موفق/i, 'psy'],
  [/business|manag|market|money|financ|communic|skill|کسب|مدیر|مالی|مهارت|ارتباط/i, 'business'],
  [/kid|child|teen|کودک|نوجوان/i, 'kids'],
  [/histor|biograph|تاریخ|زندگی/i, 'history'],
  [/poe|شعر|شاعر/i, 'poetry'],
  [/philo|para|spirit|relig|meta|فلسف|عرفان|فرا/i, 'philo'],
  [/scien|tech|health|med|علم|سلامت|پزشک/i, 'science'],
];
function catIcon(k: string) {
  return CAT_ICONS[k] ?? CAT_ICONS[CAT_ALIASES.find(([re]) => re.test(k))?.[1] ?? 'novel'] ?? CAT_ICONS.novel;
}

export function CatIcon({ k, tile = 66, size = 42 }: { k: string; tile?: number; size?: number }) {
  const c = catIcon(k);
  return (
    <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants" style={{ width: tile, height: tile, borderRadius: tile * 0.32, backgroundColor: colors.soft, alignItems: 'center', justifyContent: 'center' }}>
      <SvgXml xml={`<svg viewBox="0 0 48 48">${c.svg}</svg>`} width={size} height={size} />
    </View>
  );
}

export function IconButton({ name, onPress, label, badge, color, bg = 'transparent', size = 44, disabled, iconSize = 22, duo = true }: { name: string; onPress?: () => void; label: string; badge?: string; color?: string; bg?: string; size?: number; disabled?: boolean; iconSize?: number; duo?: boolean }) {
  const pop = useBump(badge);
  return (
    <Pressable accessibilityRole="button" accessibilityLabel={label} accessibilityState={{ disabled }} onPress={onPress} disabled={disabled} hitSlop={6}
      style={({ pressed }) => [{ width: size, height: size, borderRadius: size / 2, alignItems: 'center', justifyContent: 'center', backgroundColor: pressed && bg === 'transparent' ? colors.soft : bg, opacity: disabled ? 0.35 : pressed ? 0.75 : 1 }]}>
      <Icon name={name} size={iconSize} color={color ?? colors.ink} duo={duo && !color} />
      {badge ? (
        <Animated.View style={[s.badge, { transform: [{ scale: pop }] }]}><T w="bold" size={10} color="#fff" style={{ lineHeight: 14 }}>{badge}</T></Animated.View>
      ) : null}
    </Pressable>
  );
}

/* ---------- buttons & chips ---------- */
export type ButtonVariant = 'primary' | 'outline' | 'soft' | 'dark' | 'ghost' | 'secondary';
export function Button({ title, onPress, variant = 'primary', icon, style, pill, loading, disabled, small }: { title: string; onPress?: () => void; variant?: ButtonVariant; icon?: string; style?: StyleProp<ViewStyle>; pill?: boolean; loading?: boolean; disabled?: boolean; small?: boolean }) {
  const v = {
    primary: { bg: colors.red, fg: '#fff', border: colors.red, pressed: colors.redDark },
    outline: { bg: 'transparent', fg: colors.ink, border: colors.borderStrong, pressed: colors.soft },
    soft: { bg: colors.redTint, fg: colors.red, border: colors.redTint, pressed: colors.redTint },
    secondary: { bg: colors.soft, fg: colors.ink, border: colors.soft, pressed: colors.soft2 },
    dark: { bg: colors.ink, fg: colors.bg, border: colors.ink, pressed: colors.ink },
    ghost: { bg: 'transparent', fg: colors.ink, border: 'transparent', pressed: colors.soft },
  }[variant];
  const off = disabled || loading;
  return (
    <PressScale scaleTo={0.97} accessibilityRole="button" accessibilityLabel={title} accessibilityState={{ disabled: !!off, busy: !!loading }} onPress={onPress} disabled={off}
      style={({ pressed }) => [{ height: small ? 40 : 50, borderRadius: pill ? radius.pill : small ? 10 : 14, backgroundColor: pressed ? v.pressed : v.bg, borderWidth: 1, borderColor: v.border, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, paddingHorizontal: small ? 14 : 20, opacity: disabled ? 0.4 : 1 }, style]}>
      {loading ? <ActivityIndicator color={v.fg} /> : (
        <>
          {icon ? <Icon name={icon} size={small ? 18 : 20} color={v.fg} /> : null}
          <T w="bold" size={small ? 13.5 : 15} color={v.fg}>{title}</T>
        </>
      )}
    </PressScale>
  );
}

export function Chip({ label, active, onPress, dot, icon }: { label: string; active?: boolean; onPress?: () => void; dot?: string; icon?: string }) {
  return (
    <PressScale scaleTo={0.94} accessibilityRole="button" accessibilityState={{ selected: !!active }} onPress={onPress}
      style={({ pressed }) => ({ height: 36, paddingHorizontal: 14, borderRadius: radius.pill, flexDirection: 'row', alignItems: 'center', gap: 6, backgroundColor: active ? colors.ink : pressed ? colors.soft2 : colors.soft })}>
      {dot ? <View style={{ width: 7, height: 7, borderRadius: 4, backgroundColor: active ? colors.bg : dot }} /> : null}
      {icon ? <Icon name={icon} size={15} color={active ? colors.bg : colors.text2} duo={!active} /> : null}
      <T w={active ? 'bold' : 'medium'} size={13.5} color={active ? colors.bg : colors.ink}>{label}</T>
    </PressScale>
  );
}

export function Segmented({ items, value, onChange }: { items: string[]; value: string; onChange: (v: string) => void }) {
  return (
    <View accessibilityRole="tablist" style={{ flexDirection: 'row', padding: 3, gap: 2, backgroundColor: colors.soft, borderRadius: 12 }}>
      {items.map((it) => {
        const on = it === value;
        return (
          <Pressable key={it} accessibilityRole="tab" accessibilityState={{ selected: on }} onPress={() => onChange(it)}
            style={{ flex: 1, height: 34, borderRadius: 9, alignItems: 'center', justifyContent: 'center', backgroundColor: on ? colors.card : 'transparent', ...(on ? s.shadowSm : null) }}>
            <T w={on ? 'bold' : 'medium'} size={13} color={on ? colors.ink : colors.text2} numberOfLines={1}>{it}</T>
          </Pressable>
        );
      })}
    </View>
  );
}

export function Toggle({ value, onChange, label }: { value: boolean; onChange: (v: boolean) => void; label: string }) {
  const [v] = useState(() => new Animated.Value(value ? 1 : 0));
  useEffect(() => {
    Animated.spring(v, { toValue: value ? 1 : 0, useNativeDriver: false, speed: 22, bounciness: 6 }).start();
  }, [value, v]);
  return (
    <Pressable accessibilityRole="switch" accessibilityLabel={label} accessibilityState={{ checked: value }} onPress={() => onChange(!value)} hitSlop={8}>
      <Animated.View style={{ width: 50, height: 30, borderRadius: 15, backgroundColor: v.interpolate({ inputRange: [0, 1], outputRange: [colors.borderStrong, colors.red] }) }}>
        {/* RTL switch: "on" moves the knob to the left */}
        <Animated.View style={[{ position: 'absolute', top: 3, [PHYS_RIGHT]: 3, width: 24, height: 24, borderRadius: 12, backgroundColor: '#fff', transform: [{ translateX: v.interpolate({ inputRange: [0, 1], outputRange: [0, -20] }) }] }, s.shadowSm]} />
      </Animated.View>
    </Pressable>
  );
}

/* ---------- form ---------- */
export function Field({ label, error, hint, children }: { label?: string; error?: string | null; hint?: string; children: React.ReactNode }) {
  return (
    <View style={{ gap: 6 }}>
      {label ? <T w="bold" size={13.5}>{label}</T> : null}
      <View style={[s.row, { minHeight: 52, borderWidth: error ? 1.5 : 1, borderColor: error ? colors.red : colors.borderStrong, borderRadius: 12, paddingHorizontal: 14, gap: 8, backgroundColor: colors.card }]}>{children}</View>
      {error ? <T size={12} color={colors.red}>{error}</T> : hint ? <T size={12} color={colors.text2}>{hint}</T> : null}
    </View>
  );
}

export type InputRef = React.ComponentRef<typeof TextInput>;
export const Input = React.forwardRef<InputRef, TextInputProps & { ltr?: boolean }>(function Input({ ltr, style, ...p }, ref) {
  return (
    <TextInput ref={ref} placeholderTextColor={colors.muted} {...p}
      style={[{ flex: 1, alignSelf: 'stretch', fontFamily: family.medium, fontSize: 15.5, color: colors.ink, textAlign: ltr ? 'left' : 'right', writingDirection: ltr ? 'ltr' : 'rtl', paddingVertical: 12 }, Platform.OS === 'web' ? ({ outlineStyle: 'none' } as any) : null, style]} />
  );
});

/* ---------- book bits ---------- */
export function Cover({ book, width, square, radiusPx = 6 }: { width: number | `${number}%`; square?: boolean; radiusPx?: number; book?: Book }) {
  const fixed = typeof width === 'number';
  const [w, setW] = useState(fixed ? width : 0);
  return (
    <View style={[{ width, aspectRatio: square ? 1 : 2 / 3, borderRadius: radiusPx, backgroundColor: colors.coverBg }, s.coverShadow]}
      onLayout={fixed ? undefined : (e) => setW(Math.round(e.nativeEvent.layout.width))}>
      <View style={{ flex: 1, borderRadius: radiusPx, overflow: 'hidden' }}>
        {book ? (w ? <CoverArt book={book} width={fixed ? (width as number) : w} square={square} /> : null)
          : <Image source={COVER} style={{ width: '100%', height: '100%' }} resizeMode="cover" accessibilityIgnoresInvertColors />}
        {!square ? (
          // binding edge (right-hand spine for Persian books) — makes flat art read as a physical book
          <View pointerEvents="none" style={{ position: 'absolute', top: 0, bottom: 0, [PHYS_RIGHT]: 0, width: '4%', backgroundColor: 'rgba(0,0,0,0.14)', [PHYS_LEFT === 'left' ? 'borderLeftWidth' : 'borderRightWidth']: 0.5, [PHYS_LEFT === 'left' ? 'borderLeftColor' : 'borderRightColor']: 'rgba(255,255,255,0.25)' }} />
        ) : null}
        <View pointerEvents="none" style={{ position: 'absolute', top: 0, bottom: 0, left: 0, right: 0, borderRadius: radiusPx, borderWidth: 0.5, borderColor: 'rgba(0,0,0,0.1)' }} />
      </View>
    </View>
  );
}

const FMT_ICON: Record<FormatKey, string> = { ebook: 'ebook', audio: 'head', print: 'pbook' };
export const fmtColor = (k: FormatKey) => ({
  ebook: { c: colors.ebook, t: colors.ebookTint },
  audio: { c: colors.audio, t: colors.audioTint },
  print: { c: colors.print, t: colors.printTint },
}[k]);
export const fmtIcon = (k: FormatKey) => FMT_ICON[k];

export function FormatIcons({ book }: { book: Book }) {
  return (
    <View style={{ flexDirection: 'row', gap: 4 }}>
      {book.formats.map((f) => (
        <View key={f.key} accessibilityLabel={'نسخه ' + FORMAT_LABEL[f.key]}><Icon name={FMT_ICON[f.key]} size={16} color={colors.muted} /></View>
      ))}
    </View>
  );
}

export function FormatBadge({ k }: { k: FormatKey }) {
  const c = fmtColor(k);
  return <View style={{ alignSelf: 'flex-start', paddingHorizontal: 9, borderRadius: 99, backgroundColor: c.t }}><T w="bold" size={11} color={c.c}>{FORMAT_LABEL[k]}</T></View>;
}

export function Rating({ value }: { value: number }) {
  return (
    <View style={{ flexDirection: 'row', alignItems: 'center', gap: 3 }}>
      <Icon name="star" size={14} color={colors.gold} />
      <T w="bold" size={12}>{fa(value.toFixed(1).replace('.', '٫'))}</T>
    </View>
  );
}

export function Stars({ value, size = 14, onChange }: { value: number; size?: number; onChange?: (v: number) => void }) {
  return (
    <View style={{ flexDirection: 'row', gap: onChange ? 6 : 1 }} accessibilityLabel={`${fa(value)} از ۵ ستاره`}>
      {[1, 2, 3, 4, 5].map((i) => {
        const star = <Icon name="star" size={size} color={i <= value ? colors.gold : colors.borderStrong} />;
        return onChange
          ? <Pressable key={i} accessibilityRole="button" accessibilityLabel={`${fa(i)} ستاره`} onPress={() => onChange(i)} hitSlop={4}>{star}</Pressable>
          : <View key={i}>{star}</View>;
      })}
    </View>
  );
}

export function PriceTag({ value, old, big }: { value: number; old?: number; big?: boolean }) {
  const off = old ? Math.round((1 - value / old) * 100) : 0;
  return (
    <View style={{ gap: 1 }}>
      {old ? (
        <View style={{ flexDirection: 'row', alignItems: 'center', gap: 6 }}>
          <View style={{ backgroundColor: colors.red, borderRadius: 6, paddingHorizontal: 5 }}><T w="bold" size={11} color="#fff" style={{ lineHeight: 17 }}>{fa(off)}٪</T></View>
          <T size={12} color={colors.muted} style={{ textDecorationLine: 'line-through' }}>{price(old)}</T>
        </View>
      ) : null}
      <T w="bold" size={big ? 20 : 14.5}>{price(value)} <T size={big ? 12 : 11} color={colors.text2}>تومان</T></T>
    </View>
  );
}

/** `fmt`: show that edition's price (e.g. the printed price under the «چاپی» filter) instead of the lowest. */
export function BookCard({ book, width, onPress, fmt }: { book: Book; width?: number; onPress?: () => void; fmt?: FormatKey }) {
  const lp = (fmt && book.formats.find((f) => f.key === fmt)) || lowestPrice(book);
  return (
    <PressScale scaleTo={0.955} accessibilityRole="link" accessibilityLabel={`${book.title}، ${book.author}`} onPress={onPress} style={{ width: width ?? '100%', gap: 10 }}>
      <Cover book={book} width="100%" />
      <View style={{ gap: 1 }}>
        <T w="bold" size={14} numberOfLines={1}>{book.title}</T>
        <T size={12.5} color={colors.text2} numberOfLines={1}>{book.author}</T>
      </View>
      <PriceTag value={lp.price} old={lp.oldPrice} />
    </PressScale>
  );
}

export function BookRow({ book, onPress, right, sub }: { book: Book; onPress?: () => void; right?: React.ReactNode; sub?: string }) {
  return (
    <Pressable accessibilityRole="link" accessibilityLabel={book.title} onPress={onPress} style={({ pressed }) => [s.row, { gap: 14, paddingVertical: 12, opacity: pressed ? 0.75 : 1 }]}>
      <Cover book={book} width={52} radiusPx={4} />
      <View style={{ flex: 1, gap: 2 }}>
        <T w="bold" size={15} numberOfLines={1}>{book.title}</T>
        {(sub ?? book.author) ? <T size={12.5} color={colors.text2} numberOfLines={1}>{sub ?? book.author}</T> : null}
        <View style={[s.row, { gap: 10, marginTop: 2 }]}>{book.rating > 0 ? <Rating value={book.rating} /> : null}<FormatIcons book={book} /></View>
      </View>
      {right}
    </Pressable>
  );
}

export function Section({ title, sub, action = 'مشاهده همه', onAction, children, pad = 16 }: { title: string; sub?: string; action?: string | null; onAction?: () => void; children: React.ReactNode; pad?: number }) {
  return (
    <View style={{ gap: 14, paddingTop: 32 }}>
      <View style={{ flexDirection: 'row', alignItems: 'flex-end', justifyContent: 'space-between', paddingHorizontal: pad, gap: 12 }}>
        <View style={{ flex: 1 }}>
          <T w="extrabold" size={19} accessibilityRole="header">{title}</T>
          {sub ? <T size={13} color={colors.text2}>{sub}</T> : null}
        </View>
        {action && onAction ? (
          <Pressable accessibilityRole="button" accessibilityLabel={`${action}: ${title}`} onPress={onAction} hitSlop={8} style={({ pressed }) => ({ flexDirection: 'row', alignItems: 'center', gap: 2, minHeight: 36, opacity: pressed ? 0.6 : 1 })}>
            <T w="medium" size={13} color={colors.text2}>{action}</T>
            <Icon name="cl" size={16} color={colors.text2} />
          </Pressable>
        ) : null}
      </View>
      {children}
    </View>
  );
}

export function HRow({ children, gap = 14 }: { children: React.ReactNode; gap?: number }) {
  return (
    <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ paddingHorizontal: 16, gap }}>
      {children}
    </ScrollView>
  );
}

/** Filled surface (no outline) — the default container. */
export function Card({ children, style }: { children: React.ReactNode; style?: StyleProp<ViewStyle> }) {
  return <View style={[{ backgroundColor: colors.soft, borderRadius: radius.lg, padding: 16 }, style]}>{children}</View>;
}

export function Progress({ value, color, track, height = 4 }: { value: number; color?: string; track?: string; height?: number }) {
  return (
    <View accessibilityRole="progressbar" accessibilityValue={{ min: 0, max: 100, now: Math.round(value) }} style={{ height, borderRadius: height, backgroundColor: track ?? colors.track, overflow: 'hidden', flex: 1 }}>
      <View style={{ width: `${Math.max(0, Math.min(100, value))}%`, height: '100%', backgroundColor: color ?? colors.red, borderRadius: height, alignSelf: 'flex-start' }} />
    </View>
  );
}

export function TopBar({ title, onBack, right }: { title: string; onBack?: () => void; right?: React.ReactNode }) {
  return (
    <View style={{ flexDirection: 'row', alignItems: 'center', minHeight: 52, paddingHorizontal: 8 }}>
      <View style={{ flex: 1, alignItems: 'flex-start' }}>
        {onBack ? <IconButton name="cr" label="بازگشت" iconSize={24} onPress={onBack} /> : null}
      </View>
      <T w="bold" size={17} numberOfLines={1} style={{ maxWidth: '56%' }} accessibilityRole="header">{title}</T>
      <View style={{ flex: 1, alignItems: 'flex-end', flexDirection: 'row', justifyContent: 'flex-end' }}>{right}</View>
    </View>
  );
}

/** Settings-style row used by profile, settings, support… */
export function ListRow({ icon, label, sub, onPress, right, badge, danger, first }: { icon?: string; label: string; sub?: string; onPress?: () => void; right?: React.ReactNode; badge?: string; danger?: boolean; first?: boolean }) {
  return (
    <Pressable accessibilityRole={onPress ? 'button' : undefined} accessibilityLabel={sub ? `${label}، ${sub}` : label} onPress={onPress} disabled={!onPress}
      style={({ pressed }) => [s.row, { gap: 14, minHeight: 54, paddingVertical: 8, marginHorizontal: -16, paddingHorizontal: 16, backgroundColor: pressed ? colors.soft2 : 'transparent' }]}>
      {icon ? <View accessibilityElementsHidden importantForAccessibility="no"><Icon name={icon} size={22} color={danger ? colors.red : colors.ink} duo={!danger} /></View> : null}
      <View style={{ flex: 1, alignSelf: 'stretch', justifyContent: 'center', borderTopWidth: first ? 0 : 0, minHeight: 38 }}>
        <T w="medium" size={15} color={danger ? colors.red : colors.ink}>{label}</T>
        {sub ? <T size={12.5} color={colors.text2}>{sub}</T> : null}
      </View>
      {badge ? <View style={{ minWidth: 22, paddingHorizontal: 7, borderRadius: 99, backgroundColor: colors.red, alignItems: 'center' }}><T w="bold" size={11} color="#fff" style={{ lineHeight: 20 }}>{badge}</T></View> : null}
      {right ?? (onPress ? <Icon name="cl" size={18} color={colors.muted} /> : null)}
    </Pressable>
  );
}

/** Grouped list container (iOS inset-grouped style): rows separated by hairlines. */
export function Group({ children, style }: { children: React.ReactNode; style?: StyleProp<ViewStyle> }) {
  const rows = React.Children.toArray(children).filter(Boolean);
  return (
    <View style={[{ borderRadius: radius.lg, paddingHorizontal: 16, backgroundColor: colors.soft, overflow: 'hidden' }, style]}>
      {rows.map((c, i) => (
        <React.Fragment key={i}>
          {i ? <View style={{ height: 1, backgroundColor: colors.soft2, [PHYS_RIGHT === 'right' ? 'marginRight' : 'marginLeft']: 35 }} /> : null}
          {c}
        </React.Fragment>
      ))}
    </View>
  );
}

export function Pill({ label, tone = 'muted' }: { label: string; tone?: 'ok' | 'print' | 'red' | 'muted' | 'ebook' | 'audio' }) {
  const m = { ok: [colors.okTint, colors.ok], print: [colors.printTint, colors.print], red: [colors.redTint, colors.red], muted: [colors.soft2, colors.text2], ebook: [colors.ebookTint, colors.ebook], audio: [colors.audioTint, colors.audio] }[tone];
  return <View style={{ backgroundColor: m[0], borderRadius: 6, paddingHorizontal: 8, alignSelf: 'flex-start' }}><T w="bold" size={11.5} color={m[1]} style={{ lineHeight: 22 }}>{label}</T></View>;
}

export function Empty({ icon, title, sub, action, onAction }: { icon: string; title: string; sub?: string; action?: string; onAction?: () => void }) {
  return (
    <Appear style={{ alignItems: 'center', justifyContent: 'center', gap: 8, padding: 32, flexGrow: 1 }}>
      <View style={{ width: 96, height: 96, borderRadius: 48, backgroundColor: colors.soft, alignItems: 'center', justifyContent: 'center' }}><Icon name={icon} size={46} color={colors.ink} stroke={1.5} duo /></View>
      <T w="bold" size={17} style={{ textAlign: 'center', marginTop: 8 }}>{title}</T>
      {sub ? <T size={14} color={colors.text2} style={{ textAlign: 'center', lineHeight: 25, maxWidth: 320 }}>{sub}</T> : null}
      {action ? <Button title={action} onPress={onAction} style={{ marginTop: 14, minWidth: 200 }} /> : null}
    </Appear>
  );
}

/* ---------- bottom sheet ---------- */
export function Sheet({ visible, onClose, title, children, footer }: { visible: boolean; onClose: () => void; title?: string; children: React.ReactNode; footer?: React.ReactNode }) {
  const insets = useSafeAreaInsets();
  return (
    <Modal visible={visible} transparent animationType="slide" onRequestClose={onClose} statusBarTranslucent>
      <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} style={{ flex: 1, justifyContent: 'flex-end' }}>
        <Pressable accessibilityRole="button" accessibilityLabel="بستن" onPress={onClose} style={{ position: 'absolute', top: 0, left: 0, right: 0, bottom: 0, backgroundColor: colors.overlay }} />
        <View style={{ backgroundColor: colors.card, borderTopLeftRadius: 22, borderTopRightRadius: 22, paddingTop: 8, paddingBottom: Math.max(insets.bottom, 16), maxHeight: '88%' }}>
          <View style={{ width: 40, height: 5, borderRadius: 3, backgroundColor: colors.borderStrong, alignSelf: 'center', marginBottom: 6 }} />
          {title ? (
            <View style={[s.row, { paddingHorizontal: 16, paddingBottom: 6, justifyContent: 'space-between' }]}>
              <T w="extrabold" size={17}>{title}</T>
              <IconButton name="x" label="بستن" onPress={onClose} size={38} />
            </View>
          ) : null}
          <ScrollView keyboardShouldPersistTaps="handled" contentContainerStyle={{ paddingHorizontal: 16, paddingBottom: 8, gap: 12 }}>{children}</ScrollView>
          {footer ? <View style={{ paddingHorizontal: 16, paddingTop: 8 }}>{footer}</View> : null}
        </View>
      </KeyboardAvoidingView>
    </Modal>
  );
}

/** Confirm dialog that works the same on web and native (Alert.alert is a no-op on web). */
export function Confirm({ visible, title, body, confirm = 'تایید', danger, onConfirm, onClose }: { visible: boolean; title: string; body?: string; confirm?: string; danger?: boolean; onConfirm: () => void; onClose: () => void }) {
  return (
    <Modal visible={visible} transparent animationType="fade" onRequestClose={onClose}>
      <View style={{ flex: 1, backgroundColor: colors.overlay, alignItems: 'center', justifyContent: 'center', padding: 28 }}>
        <View style={{ width: '100%', maxWidth: 360, backgroundColor: colors.card, borderRadius: 18, padding: 20, gap: 10 }}>
          <T w="extrabold" size={17}>{title}</T>
          {body ? <T size={13.5} color={colors.text2} style={{ lineHeight: 25 }}>{body}</T> : null}
          <View style={[s.row, { gap: 10, marginTop: 8 }]}>
            <Button title="انصراف" variant="outline" small style={{ flex: 1 }} onPress={onClose} />
            <Button title={confirm} variant={danger ? 'primary' : 'dark'} small style={{ flex: 1 }} onPress={() => { onClose(); onConfirm(); }} />
          </View>
        </View>
      </View>
    </Modal>
  );
}

/* ---------- toast ---------- */
type ToastFn = (msg: string, icon?: string) => void;
const ToastCtx = createContext<ToastFn>(() => {});
export const useToast = () => useContext(ToastCtx);

export function ToastProvider({ children }: { children: React.ReactNode }) {
  const insets = useSafeAreaInsets();
  const [msg, setMsg] = useState<{ t: string; icon?: string } | null>(null);
  const [a] = useState(() => new Animated.Value(0));
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const show = useCallback<ToastFn>((t, icon) => {
    setMsg({ t, icon });
    Animated.timing(a, { toValue: 1, duration: 180, useNativeDriver: Platform.OS !== 'web' }).start();
    if (timer.current) clearTimeout(timer.current);
    timer.current = setTimeout(() => Animated.timing(a, { toValue: 0, duration: 200, useNativeDriver: Platform.OS !== 'web' }).start(() => setMsg(null)), 2300);
  }, [a]);
  useEffect(() => () => { if (timer.current) clearTimeout(timer.current); }, []);
  return (
    <ToastCtx.Provider value={show}>
      {children}
      {msg ? (
        <Animated.View pointerEvents="none" accessibilityLiveRegion="polite" accessibilityRole="alert"
          style={{ position: 'absolute', left: 16, right: 16, bottom: insets.bottom + 84, alignItems: 'center', opacity: a, transform: [{ translateY: a.interpolate({ inputRange: [0, 1], outputRange: [12, 0] }) }] }}>
          <View style={[s.row, { gap: 8, backgroundColor: '#1F1F24', paddingHorizontal: 16, paddingVertical: 11, borderRadius: 14, maxWidth: 420 }]}>
            {msg.icon ? <Icon name={msg.icon} size={18} color="#fff" /> : null}
            <T w="medium" size={13.5} color="#fff" style={{ flexShrink: 1 }}>{msg.t}</T>
          </View>
        </Animated.View>
      ) : null}
    </ToastCtx.Provider>
  );
}

export function Logo({ size = 36 }: { size?: number }) {
  return <Image source={require('../../assets/logo.png')} style={{ width: size, height: size * 0.94 }} resizeMode="contain" accessibilityIgnoresInvertColors />;
}

/** Timestamp captured once per mount — render-safe replacement for Date.now() in expiry checks. */
export function useNow() {
  const [now] = useState(() => Date.now());
  return now;
}

/* ---------- shared styles (getters → always read the current palette) ---------- */
export const s = {
  get badge(): ViewStyle { return { position: 'absolute', top: 4, left: 4, minWidth: 18, height: 18, paddingHorizontal: 4, borderRadius: 9, backgroundColor: colors.red, alignItems: 'center', justifyContent: 'center', borderWidth: 2, borderColor: colors.bg }; },
  shadowSm: { shadowColor: '#000', shadowOpacity: 0.12, shadowRadius: 3, shadowOffset: { width: 0, height: 1 }, elevation: 1 } as ViewStyle,
  coverShadow: { shadowColor: '#1C1917', shadowOpacity: 0.18, shadowRadius: 8, shadowOffset: { width: 0, height: 4 }, elevation: 3 } as ViewStyle,
  get screen(): ViewStyle { return { flex: 1, backgroundColor: colors.bg }; },
  row: { flexDirection: 'row', alignItems: 'center' } as ViewStyle,
};
