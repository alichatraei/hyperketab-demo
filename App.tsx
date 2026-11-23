import React from 'react';
import { ActivityIndicator, I18nManager, Platform, Pressable, View } from 'react-native';
import { useFonts } from 'expo-font';
import { StatusBar } from 'expo-status-bar';
import { NavigationContainer, DefaultTheme, DarkTheme, InitialState, LinkingOptions } from '@react-navigation/native';
import { createNativeStackNavigator } from '@react-navigation/native-stack';
import { createBottomTabNavigator, BottomTabBarProps } from '@react-navigation/bottom-tabs';
import { SafeAreaProvider, useSafeAreaInsets } from 'react-native-safe-area-context';

import { applyScheme, colors, fa, FONT_FILES, isDark } from './src/theme';
import { Icon, T, ToastProvider } from './src/components/ui';
import { StoreProvider, useStore } from './src/state/store';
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
import { ForgotScreen, LoginScreen, OtpScreen, RegisterScreen } from './src/screens/AuthScreens';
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

function TabBar({ state, navigation }: BottomTabBarProps) {
  const insets = useSafeAreaInsets();
  const { totals } = useStore();
  return (
    <View accessibilityRole="tablist" style={{ flexDirection: 'row', backgroundColor: colors.tabBar, borderTopWidth: 1, borderTopColor: colors.tabBorder, paddingTop: 6, paddingBottom: Math.max(insets.bottom, 10) }}>
      {TABS.map((t, i) => {
        const on = state.index === i;
        const col = on ? colors.red : colors.muted;
        return (
          <Pressable key={t.name} accessibilityRole="tab" accessibilityLabel={t.label} accessibilityState={{ selected: on }}
            onPress={() => {
              const ev = navigation.emit({ type: 'tabPress', target: state.routes[i].key, canPreventDefault: true });
              if (!on && !ev.defaultPrevented) navigation.navigate(t.name);
            }}
            style={{ flex: 1, alignItems: 'center', justifyContent: 'center', minHeight: 50, gap: 2 }}>
            <View>
              <Icon name={t.icon} size={24} color={col} stroke={on ? 2.1 : 1.7} />
              {t.name === 'Cart' && totals.items > 0 ? (
                <View style={{ position: 'absolute', top: -4, right: -10, minWidth: 18, height: 18, borderRadius: 9, backgroundColor: colors.red, alignItems: 'center', justifyContent: 'center', paddingHorizontal: 4 }}>
                  <T w="bold" size={10} color="#fff" style={{ lineHeight: 14 }}>{fa(totals.items)}</T>
                </View>
              ) : null}
            </View>
            <T w={on ? 'bold' : 'medium'} size={11} color={col}>{t.label}</T>
          </Pressable>
        );
      })}
    </View>
  );
}

function TabsNav() {
  return (
    <Tab.Navigator tabBar={(p) => <TabBar {...p} />} screenOptions={{ headerShown: false }}>
      <Tab.Screen name="Home" component={HomeScreen} />
      <Tab.Screen name="Categories" component={CategoriesScreen} />
      <Tab.Screen name="Library" component={LibraryScreen} />
      <Tab.Screen name="Cart" component={CartScreen} />
      <Tab.Screen name="Profile" component={ProfileScreen} />
    </Tab.Navigator>
  );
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
      Wallet: 'wallet',
      Install: 'install',
    },
  },
};

// Kept outside React so a theme switch (which remounts the navigator) restores the same screen.
let lastNavState: InitialState | undefined;

function Root() {
  const { hydrated, settings } = useStore();
  // Swap the palette synchronously before this render; the key below remounts the tree so every
  // screen re-reads `colors`, while initialState keeps the user exactly where they were.
  if (isDark !== settings.dark) applyScheme(settings.dark);
  if (!hydrated) return <Splash />;
  const base = settings.dark ? DarkTheme : DefaultTheme;
  const theme = { ...base, colors: { ...base.colors, background: colors.bg, card: colors.card, text: colors.ink, border: colors.border, primary: colors.red } };
  return (
    <View style={{ flex: 1, backgroundColor: colors.bg }}>
      <NavigationContainer key={settings.dark ? 'dark' : 'light'} theme={theme} direction="rtl" linking={Platform.OS === 'web' ? undefined : linking}
        initialState={lastNavState} onStateChange={(s) => { lastNavState = s as InitialState; }}>
        <StatusBar style={settings.dark ? 'light' : 'dark'} />
        <Stack.Navigator screenOptions={{ headerShown: false, animation: 'slide_from_left', contentStyle: { backgroundColor: colors.bg } }}>
          <Stack.Screen name="Tabs" component={TabsNav} />
          <Stack.Screen name="Book" component={BookScreen} />
          <Stack.Screen name="Reader" component={ReaderScreen} options={{ animation: 'fade' }} />
          <Stack.Screen name="Player" component={PlayerScreen} options={{ presentation: 'modal', animation: 'slide_from_bottom' }} />
          <Stack.Screen name="Search" component={SearchScreen} options={{ animation: 'fade' }} />
          <Stack.Screen name="Login" component={LoginScreen} />
          <Stack.Screen name="Otp" component={OtpScreen} />
          <Stack.Screen name="Register" component={RegisterScreen} />
          <Stack.Screen name="Forgot" component={ForgotScreen} />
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
          <Stack.Screen name="Settings" component={SettingsScreen} />
          <Stack.Screen name="EditProfile" component={EditProfileScreen} />
        </Stack.Navigator>
      </NavigationContainer>
    </View>
  );
}

function Splash() {
  return <View style={{ flex: 1, alignItems: 'center', justifyContent: 'center', backgroundColor: colors.bg }}><ActivityIndicator color={colors.red} /></View>;
}

export default function App() {
  const [loaded] = useFonts(FONT_FILES);
  if (!loaded) return <Splash />;
  return (
    <SafeAreaProvider>
      <StoreProvider>
        <ToastProvider>
          <Root />
        </ToastProvider>
      </StoreProvider>
    </SafeAreaProvider>
  );
}
