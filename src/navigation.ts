import type { NativeStackScreenProps } from '@react-navigation/native-stack';
import type { NavigatorScreenParams } from '@react-navigation/native';
import type { TicketCategory } from './api';

export type Tabs = {
  Home: undefined;
  /** from: 'home' when Home opened it (its «مشاهده همه», tiles, banners): the navbar then shows a back button */
  Categories: { cat?: string; fmt?: 'ebook' | 'audio' | 'print'; discount?: boolean; sort?: string; from?: 'home' } | undefined;
  Library: undefined;
  Cart: undefined;
  Profile: undefined;
};

export type RootStack = {
  Tabs: NavigatorScreenParams<Tabs> | undefined;
  /** fmt: the edition to select (a website link may name one) */
  Book: { id: string; fmt?: 'ebook' | 'audio' | 'print' };
  Reader: { id: string };
  Player: { id: string };
  Search: { q?: string; scope?: 'library' } | undefined;
  Login: { next?: keyof RootStack } | undefined;
  Otp: { phone: string; next?: keyof RootStack; length?: number };
  Register: undefined;
  Forgot: undefined;
  /** confirm a mobile for an e-mail account (then continue to `next`) */
  LinkPhone: { next?: keyof RootStack } | undefined;
  Checkout: undefined;
  Gateway: { kind: 'order' | 'wallet'; amount: number; orderId?: string; payload?: any };
  PayResult: { ok: boolean; kind: 'order' | 'wallet'; orderId?: string; amount: number; ref?: string };
  Orders: undefined;
  OrderDetail: { id: string };
  Offline: undefined;
  Devices: undefined;
  Install: undefined;
  Notifications: undefined;
  Favorites: undefined;
  Addresses: { pick?: boolean } | undefined;
  AddressForm: { id?: string } | undefined;
  Coupons: undefined;
  Wallet: undefined;
  Invite: undefined;
  Support: undefined;
  /** «تیکت‌های پشتیبانی»: the customer's conversations with support */
  Tickets: undefined;
  /** order: an order number to attach (from the order page); category: preselected */
  NewTicket: { category?: TicketCategory; order?: string; bookId?: string } | undefined;
  Ticket: { id: string };
  Settings: undefined;
  EditProfile: undefined;
};

export type ScreenProps<K extends keyof RootStack> = NativeStackScreenProps<RootStack, K>;

declare global {
  namespace ReactNavigation {
    // eslint-disable-next-line @typescript-eslint/no-empty-object-type
    interface RootParamList extends RootStack {}
  }
}
