// Designed placeholder covers. Until the real cover art arrives from WooCommerce, every book gets its own
// typographic cover — deterministic per book id (same book → same cover on every device), drawn with
// vectors so it stays crisp from a 40 px thumbnail to the 260 px player artwork.
import React from 'react';
import { Text, TextProps, View } from 'react-native';
import { Image } from 'expo-image';
import Svg, { Circle, Path, Rect } from 'react-native-svg';
import { family } from '../theme';
import { Book, COVER } from '../data/books';
import { API } from '../api';

const T = ({ style, ...p }: TextProps) => <Text {...p} style={[{ writingDirection: 'rtl' }, style]} />;

type Scheme = { bg: string; fg: string; ac: string };
const SCHEMES: Scheme[] = [
  { bg: '#0F4C5C', fg: '#F3E9D2', ac: '#E36414' },
  { bg: '#1D2D50', fg: '#F6E7C1', ac: '#F4B942' },
  { bg: '#6B1E24', fg: '#F2E8CF', ac: '#D9A441' },
  { bg: '#2D4A3E', fg: '#EDE6CF', ac: '#C9A227' },
  { bg: '#E3B04B', fg: '#1F1B16', ac: '#8C2F39' },
  { bg: '#4A2545', fg: '#F7DDC4', ac: '#E8846B' },
  { bg: '#C8553D', fg: '#FFF4E0', ac: '#2B2D42' },
  { bg: '#26313B', fg: '#F0EDE6', ac: '#E9573F' },
  { bg: '#D8CFC0', fg: '#2B2118', ac: '#9E2A2B' },
  { bg: '#3A3F8F', fg: '#FFE8C2', ac: '#FF9F68' },
  { bg: '#5B7553', fg: '#F4EFE3', ac: '#E5C07B' },
  { bg: '#EDE6D6', fg: '#1F2A44', ac: '#C0392B' },
];
type Layout = 'band' | 'frame' | 'arc' | 'spine';
const LAYOUTS: Layout[] = ['band', 'frame', 'arc', 'spine'];

const seed = (id: string) => [...id].reduce((h, c) => (Math.imul(h, 2654435761) ^ c.charCodeAt(0)) >>> 0, 2166136261);
// Hand-picked for the current catalogue so neighbouring books never look alike; new ids fall back to a hash.
const ASSIGN: Record<string, [number, Layout]> = {
  '2': [2, 'frame'], '3': [3, 'band'], '4': [11, 'frame'], '5': [4, 'arc'], '6': [1, 'spine'], '7': [6, 'arc'], '8': [10, 'frame'],
  '9': [7, 'band'], '10': [9, 'spine'], '11': [5, 'band'], '12': [0, 'arc'], '13': [2, 'spine'], '14': [8, 'band'], '15': [5, 'frame'], '16': [6, 'frame'],
};
const pickStyle = (id: string): [Scheme, Layout] => {
  const a = ASSIGN[id];
  if (a) return [SCHEMES[a[0]], a[1]];
  const n = seed(id);
  return [SCHEMES[n % SCHEMES.length], LAYOUTS[(n >>> 8) % LAYOUTS.length]];
};
export const coverScheme = (id: string) => pickStyle(id)[0];

/** Vector cover; `width` in px. */
export function GeneratedCover({ book, width, square }: { book: Book; width: number; square?: boolean }) {
  const [sc, layout] = pickStyle(book.id);
  const W = width, H = square ? width : width * 1.5;
  const pad = Math.max(4, W * 0.09);
  const titleSize = Math.max(5, W * (book.title.length > 14 ? 0.1 : 0.125));
  const small = W < 64;

  const deco = (() => {
    switch (layout) {
      case 'band':
        return <Rect x={0} y={H * 0.62} width={W} height={H * 0.16} fill={sc.ac} />;
      case 'frame':
        return (
          <>
            <Rect x={pad * 0.6} y={pad * 0.6} width={W - pad * 1.2} height={H - pad * 1.2} fill="none" stroke={sc.fg} strokeOpacity={0.55} strokeWidth={Math.max(0.6, W * 0.008)} />
            <Path d={`M${W / 2} ${H * 0.28 - W * 0.04} l${W * 0.04} ${W * 0.04} l${-W * 0.04} ${W * 0.04} l${-W * 0.04} ${-W * 0.04}z`} fill={sc.ac} />
          </>
        );
      case 'arc':
        return (
          <>
            <Circle cx={W * 0.95} cy={H * 0.12} r={W * 0.62} fill={sc.ac} />
            <Circle cx={W * 0.18} cy={H * 0.5} r={W * 0.16} fill="none" stroke={sc.fg} strokeOpacity={0.5} strokeWidth={Math.max(0.6, W * 0.01)} />
          </>
        );
      default:
        return (
          <>
            <Rect x={W * 0.86} y={0} width={W * 0.14} height={H} fill={sc.ac} />
            {[0.2, 0.24, 0.28].map((k) => <Rect key={k} x={pad} y={H * k} width={W * 0.5} height={Math.max(0.6, W * 0.008)} fill={sc.fg} opacity={0.5} />)}
          </>
        );
    }
  })();

  const textBlock = (
    <>
      <T numberOfLines={3} style={{ fontFamily: family.extrabold, fontSize: titleSize, lineHeight: titleSize * 1.35, color: layout === 'band' ? sc.fg : sc.fg, textAlign: layout === 'frame' ? 'center' : undefined }}>
        {book.title}
      </T>
      {!small ? (
        <T numberOfLines={1} style={{ fontFamily: family.medium, fontSize: W * 0.062, lineHeight: W * 0.1, color: sc.fg, opacity: 0.85, marginTop: W * 0.02, textAlign: layout === 'frame' ? 'center' : undefined }}>
          {book.author}
        </T>
      ) : null}
    </>
  );

  return (
    <View style={{ width: W, height: H, backgroundColor: sc.bg }} accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
      <Svg width={W} height={H} style={{ position: 'absolute' }}>{deco}</Svg>
      {layout === 'frame' ? (
        <View style={{ position: 'absolute', top: H * 0.38, left: pad * 1.4, right: pad * 1.4, alignItems: 'center' }}>{textBlock}</View>
      ) : layout === 'arc' ? (
        <View style={{ position: 'absolute', bottom: pad * 1.4, left: pad, right: pad }}>{textBlock}</View>
      ) : layout === 'band' ? (
        <View style={{ position: 'absolute', top: pad * 1.3, left: pad, right: pad }}>{textBlock}</View>
      ) : (
        <View style={{ position: 'absolute', top: H * 0.34, left: pad, right: W * 0.2 }}>{textBlock}</View>
      )}
      {!small && W >= 110 ? (
        <T style={{ position: 'absolute', bottom: pad * 0.7, ...(layout === 'arc' ? { left: pad } : { right: layout === 'spine' ? W * 0.2 : pad }), fontFamily: family.bold, fontSize: W * 0.045, lineHeight: W * 0.07, color: sc.fg, opacity: 0.7 }}>
          {book.publisher}
        </T>
      ) : null}
    </View>
  );
}

/** Real cover art when we have it (server URL, or the bundled sample for book 1), designed cover otherwise.
 *  Android/iOS: expo-image keeps it in memory and on disk, so a cover downloads once. Web: public/sw.js caches it. */
export function CoverArt({ book, width, square }: { book: Book; width: number; square?: boolean }) {
  const [failed, setFailed] = React.useState(false);
  const src = book.cover && !failed ? { uri: book.cover } : API.mock && !book.cover && book.id === '1' ? COVER : null;
  if (src) {
    return <Image source={src} onError={() => setFailed(true)} style={{ width, height: square ? width : width * 1.5 }} contentFit="cover" cachePolicy="memory-disk" accessibilityIgnoresInvertColors />;
  }
  return <GeneratedCover book={book} width={width} square={square} />;
}
