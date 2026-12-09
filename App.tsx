import React from 'react';
import { ActivityIndicator, Animated, I18nManager, Platform, Pressable, View } from 'react-native';
import { useFonts } from 'expo-font';
import { StatusBar } from 'expo-status-bar';
import { createNavigationContainerRef, NavigationContainer, DefaultTheme, DarkTheme, InitialState, LinkingOptions } from '@react-navigation/native';
import { createNativeStackNavigator } from '@react-navigation/native-stack';
import { createBottomTabNavigator, BottomTabBarProps } from '@react-navigation/bottom-tabs';
import { SafeAreaProvider, useSafeAreaInsets } from 'react-native-safe-area-context';

import { applyScheme, colors, fa, FONT_FILES, isDark, PHYS_LEFT } from './src/theme';
import { Icon, T, ToastProvider } from './src/components/ui';
import { RouteProgressProvider, ScreenEnter, useBump, useRouteProgress } from './src/components/motion';
import InstallGate from './src/components/InstallGate';
import ErrorBoundary from './src/components/ErrorBoundary';
import PushBridge from './src/push/PushBridge';
import { isStandalone } from './src/web/install';
import { StoreProvider, useStore } from './src/state/store';
import { BOOKS } from './src/data/books';
import type { RootStack, Tabs } from './src/navigation';
import HomeScreen from './src/screens/HomeScreen';
import CategoriesScreen from './src/screens/CategoriesScreen';
import BookScreen from './src/screens/BookScreen';
import LibraryScreen from './src/screens/LibraryScreen';
import CartScreen from './src/screens/CartScreen';
import CheckoutScreen from './src/screens/CheckoutScreen';
import { GatewayScreen, PayResultScreen } from './src/screens/PaymentScreens';
import OrdersScreen from './src/screens/OrdersScreen';
import OrderDetailScreen from './src/screens/OrderDetailScreen';
import ProfileScreen from './src/screens/ProfileScreen';
import { ForgotScreen, LinkPhoneScreen, LoginScreen, OtpScreen, RegisterScreen } from './src/screens/AuthScreens';
import PlayerScreen from './src/screens/PlayerScreen';
import ReaderScreen from './src/screens/ReaderScreen';
import OfflineScreen from './src/screens/OfflineScreen';
import DevicesScreen from './src/screens/DevicesScreen';
import InstallScreen from './src/screens/InstallScreen';
import SearchScreen from './src/screens/SearchScreen';
import NotificationsScreen from './src/screens/NotificationsScreen';
import FavoritesScreen from './src/screens/FavoritesScreen';
import AddressesScreen from './src/screens/AddressesScreen';
import AddressFormScreen from './src/screens/AddressFormScreen';
import CouponsScreen from './src/screens/CouponsScreen';
import WalletScreen from './src/screens/WalletScreen';
import InviteScreen from './src/screens/InviteScreen';
import SupportScreen from './src/screens/SupportScreen';
import TicketsScreen from './src/screens/TicketsScreen';
import NewTicketScreen from './src/screens/NewTicketScreen';
import TicketScreen from './src/screens/TicketScreen';
import SettingsScreen from './src/screens/SettingsScreen';
import EditProfileScreen from './src/screens/EditProfileScreen';

if (Platform.OS !== 'web' && !I18nManager.isRTL) {
  I18nManager.allowRTL(true);
  I18nManager.forceRTL(true);
}

const Stack = createNativeStackNavigator<RootStack>();
const Tab = createBottomTabNavigator<Tabs>();

const TABS: { name: keyof Tabs; label: string; icon: string }[] = [
  { name: 'Home', label: 'خانه', icon: 'home' },
  { name: 'Categories', label: 'دسته‌بندی', icon: 'grid' },
  { name: 'Library', label: 'کتابخانه', icon: 'library' },
  { name: 'Cart', label: 'سبد خرید', icon: 'bag' },
  { name: 'Profile', label: 'پروفایل', icon: 'user' },
];

function TabItem({ t, on, onPress, badge }: { t: (typeof TABS)[number]; on: boolean; onPress: () => void; badge?: number }) {
  const pop = useBump(on);
  const badgePop = useBump(badge);
  const col = on ? colors.ink : colors.muted;
  return (
    <Pressable accessibilityRole="tab" accessibilityLabel={badge ? `${t.label}، ${fa(badge)} مورد` : t.label} accessibilityState={{ selected: on }} onPress={onPress}
      style={{ flex: 1, alignItems: 'center', justifyContent: 'center', minHeight: 52, gap: 3 }}>
      <Animated.View style={{ transform: [{ scale: on ? pop : 1 }] }}>
        <Icon name={t.icon} size={25} color={col} stroke={on ? 2 : 1.7} duo={on} />
        {badge ? (
          <Animated.View style={{ position: 'absolute', top: -5, [PHYS_LEFT]: -9, minWidth: 18, height: 18, borderRadius: 9, backgroundColor: colors.red, alignItems: 'center', justifyContent: 'center', paddingHorizontal: 4, borderWidth: 2, borderColor: colors.bg, transform: [{ scale: badgePop }] }}>
            <T w="bold" size={10} color="#fff" style={{ lineHeight: 13 }}>{fa(badge)}</T>
          </Animated.View>
        ) : null}
      </Animated.View>
      <T w={on ? 'bold' : 'medium'} size={11} color={col}>{t.label}</T>
    </Pressable>
  );
}

function TabBar({ state, navigation }: BottomTabBarProps) {
  const insets = useSafeAreaInsets();
  const { totals } = useStore();
  return (
    <View accessibilityRole="tablist" style={{ flexDirection: 'row', backgroundColor: colors.tabBar, borderTopWidth: 1, borderTopColor: colors.tabBorder, paddingTop: 4, paddingBottom: Math.max(insets.bottom, 8) }}>
      {TABS.map((t, i) => (
        <TabItem key={t.name} t={t} on={state.index === i} badge={t.name === 'Cart' && totals.items > 0 ? totals.items : undefined}
          onPress={() => {
            const ev = navigation.emit({ type: 'tabPress', target: state.routes[i].key, canPreventDefault: true });
            if (state.index !== i && !ev.defaultPrevented) navigation.navigate(t.name);
          }} />
      ))}
    </View>
  );
}

function TabsNav() {
  return (
    <Tab.Navigator tabBar={(p) => <TabBar {...p} />} screenOptions={{ headerShown: false, animation: 'shift' }}>
      <Tab.Screen name="Home" component={HomeScreen} />
      <Tab.Screen name="Categories" component={CategoriesScreen} />
      <Tab.Screen name="Library" component={LibraryScreen} />
      <Tab.Screen name="Cart" component={CartScreen} />
      <Tab.Screen name="Profile" component={ProfileScreen} />
    </Tab.Navigator>
  );
}

/** Key of the deepest focused route — changes only on real navigation, not on setParams. */
function focusedKey(state: { index?: number; routes: { key: string; state?: unknown }[] } | undefined): string | undefined {
  if (!state) return undefined;
  const r = state.routes[state.index ?? 0];
  return r?.state ? focusedKey(r.state as typeof state) ?? r.key : r?.key;
}

// Deep links: hyperketab://book/5, hyperketab://pay/result?…, and readable URLs on the PWA.
const linking: LinkingOptions<RootStack> = {
  prefixes: ['hyperketab://'],
  config: {
    screens: {
      Tabs: { screens: { Home: '', Categories: 'categories', Library: 'library', Cart: 'cart', Profile: 'profile' } },
      Book: 'book/:id',
      Player: 'listen/:id',
      Reader: 'read/:id',
      Search: 'search',
      Orders: 'orders',
      OrderDetail: 'orders/:id',
      // the backend's Zibal callback returns here: hyperketab://pay/result?ok=1&kind=order&order=HK-…&amount=…&ref=…
      PayResult: 'pay/result',
      Wallet: 'wallet',
      Install: 'install',
      Tickets: 'support/tickets',
      Ticket: 'support/tickets/:id',
    },
  },
};

// Web: the bank returns the browser to WEB_RETURN_URL (…/?pay=result&ok=1&kind=order|topup&order=…&amount=…&ref=…).
// Open the payment result once, then drop the query so a reload doesn't show it again.
function webPayReturn(): InitialState | undefined {
  if (Platform.OS !== 'web' || typeof window === 'undefined') return undefined;
  const q = new URLSearchParams(window.location.search);
  if (q.get('pay') !== 'result') return undefined;
  const params = {
    ok: q.get('ok') === '1',
    kind: q.get('kind') === 'topup' ? 'wallet' : 'order',
    orderId: q.get('order') ?? undefined,
    amount: Number(q.get('amount')) || 0,
    ref: q.get('ref') ?? undefined,
  };
  try { window.history.replaceState(null, '', window.location.pathname); } catch {}
  return { index: 1, routes: [{ name: 'Tabs' }, { name: 'PayResult', params }] } as InitialState;
}

// Kept outside React so a theme switch (which remounts the navigator) restores the same screen.
let lastNavState: InitialState | undefined = webPayReturn();

// Web: the website's BookFix «ادامه و خرید در اپلیکیشن» opens …/?wc=<product id>&edition=audio|pdf|summary
// (backend/wordpress/hyperketab-app.php). Kept for a day, so a link opened in the browser before installing the
// app still opens the book in the installed app (Android shares the storage; iOS doesn't).
const BOOK_LINK = 'hk-open-book';
type BookLink = { wc: string; fmt?: 'ebook' | 'audio'; at: number };
function webBookLink(): BookLink | null {
  if (Platform.OS !== 'web' || typeof window === 'undefined') return null;
  try {
    const q = new URLSearchParams(window.location.search);
    const wc = q.get('wc');
    if (wc && /^\d+$/.test(wc)) {
      const edition = q.get('edition');
      const link: BookLink = { wc, fmt: edition === 'audio' ? 'audio' : edition === 'pdf' ? 'ebook' : undefined, at: Date.now() };
      window.localStorage.setItem(BOOK_LINK, JSON.stringify(link));
      window.history.replaceState(null, '', window.location.pathname);
    }
    const saved = JSON.parse(window.localStorage.getItem(BOOK_LINK) ?? 'null') as BookLink | null;
    if (saved?.wc && Date.now() - saved.at < 864e5) return saved;
    window.localStorage.removeItem(BOOK_LINK);
  } catch {}
  return null;
}
let bookLink = webBookLink();
const navRef = createNavigationContainerRef<RootStack>();

/** Opens the linked book once it is in the catalogue. `fresh`: the server's catalogue has arrived — a cached copy
 *  may be older than the link's book (or than wcId), so only then is a link to an unknown book dropped. */
function openBookLink(fresh: boolean) {
  if (!bookLink || !navRef.isReady()) return;
  const link = bookLink;
  const book = BOOKS.find((b) => b.wcId === link.wc);
  if (!book && !fresh) return;
  bookLink = null;
  try { window.localStorage.removeItem(BOOK_LINK); } catch {}
  if (book) navRef.navigate('Book', { id: book.id, fmt: book.formats.some((f) => f.key === link.fmt) ? link.fmt : undefined });
}

/** A tapped notification's target: Book {id}, Tabs › Categories {cat}, or the bell. */
function openPushTarget(to: { screen: string; params?: any }) {
  if (!navRef.isReady()) return;
  (navRef as unknown as { navigate: (screen: string, params?: object) => void }).navigate(to.screen, to.params);
}

function Root() {
  const { hydrated, settings, catalogRev } = useStore();
  const progress = useRouteProgress();
  const [navReady, setNavReady] = React.useState(0);
  React.useEffect(() => { if (navReady) openBookLink(catalogRev > 0); }, [navReady, catalogRev]);
  // Swap the palette synchronously before this render; the key below remounts the tree so every
  // screen re-reads `colors`, while initialState keeps the user exactly where they were.
  if (isDark !== settings.dark) applyScheme(settings.dark);
  if (!hydrated) return <Splash />;
  const base = settings.dark ? DarkTheme : DefaultTheme;
  const theme = { ...base, colors: { ...base.colors, background: colors.bg, card: colors.card, text: colors.ink, border: colors.border, primary: colors.red } };
  return (
    <View style={{ flex: 1, backgroundColor: colors.bg }}>
      <NavigationContainer key={settings.dark ? 'dark' : 'light'} ref={navRef} onReady={() => setNavReady((n) => n + 1)}
        theme={theme} direction="rtl" linking={Platform.OS === 'web' ? undefined : linking}
        initialState={lastNavState}
        onStateChange={(s) => {
          const k = focusedKey(s as never);
          if (k && k !== focusedKey(lastNavState as never)) progress.start();
          lastNavState = s as InitialState;
        }}>
        <StatusBar style={settings.dark ? 'light' : 'dark'} />
        <Stack.Navigator
          screenOptions={{ headerShown: false, animation: 'slide_from_left', animationDuration: 280, contentStyle: { backgroundColor: colors.bg } }}
          screenLayout={({ children, options, route }) => (
            route.name === 'Tabs' ? children
              : <ScreenEnter kind={options.presentation === 'modal' ? 'modal' : options.animation === 'fade' ? 'fade' : 'push'}>{children}</ScreenEnter>
          )}>
          <Stack.Screen name="Tabs" component={TabsNav} />
          <Stack.Screen name="Book" component={BookScreen} />
          <Stack.Screen name="Reader" component={ReaderScreen} options={{ animation: 'fade' }} />
          <Stack.Screen name="Player" component={PlayerScreen} options={{ presentation: 'modal', animation: 'slide_from_bottom' }} />
          <Stack.Screen name="Search" component={SearchScreen} options={{ animation: 'fade' }} />
          <Stack.Screen name="Login" component={LoginScreen} />
          <Stack.Screen name="Otp" component={OtpScreen} />
          <Stack.Screen name="Register" component={RegisterScreen} />
          <Stack.Screen name="Forgot" component={ForgotScreen} />
          <Stack.Screen name="LinkPhone" component={LinkPhoneScreen} />
          <Stack.Screen name="Checkout" component={CheckoutScreen} />
          <Stack.Screen name="Gateway" component={GatewayScreen} options={{ animation: 'slide_from_bottom', gestureEnabled: false }} />
          <Stack.Screen name="PayResult" component={PayResultScreen} options={{ animation: 'fade', gestureEnabled: false }} />
          <Stack.Screen name="Orders" component={OrdersScreen} />
          <Stack.Screen name="OrderDetail" component={OrderDetailScreen} />
          <Stack.Screen name="Offline" component={OfflineScreen} />
          <Stack.Screen name="Devices" component={DevicesScreen} />
          <Stack.Screen name="Install" component={InstallScreen} />
          <Stack.Screen name="Notifications" component={NotificationsScreen} />
          <Stack.Screen name="Favorites" component={FavoritesScreen} />
          <Stack.Screen name="Addresses" component={AddressesScreen} />
          <Stack.Screen name="AddressForm" component={AddressFormScreen} />
          <Stack.Screen name="Coupons" component={CouponsScreen} />
          <Stack.Screen name="Wallet" component={WalletScreen} />
          <Stack.Screen name="Invite" component={InviteScreen} />
          <Stack.Screen name="Support" component={SupportScreen} />
          <Stack.Screen name="Tickets" component={TicketsScreen} />
          <Stack.Screen name="NewTicket" component={NewTicketScreen} />
          <Stack.Screen name="Ticket" component={TicketScreen} />
          <Stack.Screen name="Settings" component={SettingsScreen} />
          <Stack.Screen name="EditProfile" component={EditProfileScreen} />
        </Stack.Navigator>
      </NavigationContainer>
      <PushBridge ready={navReady > 0} open={openPushTarget} />
    </View>
  );
}

function Splash() {
  return <View style={{ flex: 1, alignItems: 'center', justifyContent: 'center', backgroundColor: colors.bg }}><ActivityIndicator color={colors.red} /></View>;
}

export default function App() {
  const [loaded] = useFonts(FONT_FILES);
  if (!loaded) return <Splash />;
  // Web: the platform only runs as an installed home-screen app; in a browser tab show install steps instead.
  // (Skipped in development so `expo start --web` stays usable.)
  if (Platform.OS === 'web' && !__DEV__ && !isStandalone()) {
    return <SafeAreaProvider><InstallGate /></SafeAreaProvider>;
  }
  return (
    <SafeAreaProvider>
      <ErrorBoundary>
        <StoreProvider>
          <ToastProvider>
            <RouteProgressProvider>
              <Root />
            </RouteProgressProvider>
          </ToastProvider>
        </StoreProvider>
      </ErrorBoundary>
    </SafeAreaProvider>
  );
}
