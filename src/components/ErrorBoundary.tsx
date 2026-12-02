// Last line of defence: a render error anywhere shows a short message and a retry instead of a blank screen.
import React from 'react';
import { Platform, Pressable, Text, View } from 'react-native';
import { colors, family } from '../theme';

type State = { error: Error | null };

export default class ErrorBoundary extends React.Component<{ children: React.ReactNode }, State> {
  state: State = { error: null };

  static getDerivedStateFromError(error: Error): State {
    return { error };
  }

  componentDidCatch(error: Error, info: React.ErrorInfo) {
    console.error('HK render error', error, info.componentStack);
  }

  private retry = () => {
    if (Platform.OS === 'web' && typeof location !== 'undefined') location.reload();
    else this.setState({ error: null });
  };

  render() {
    if (!this.state.error) return this.props.children;
    return (
      <View style={{ flex: 1, alignItems: 'center', justifyContent: 'center', padding: 32, backgroundColor: colors.bg }}>
        <Text style={{ fontFamily: family.bold, fontSize: 17, color: colors.ink, textAlign: 'center', writingDirection: 'rtl' }}>
          مشکلی پیش آمد
        </Text>
        <Text style={{ fontFamily: family.regular, fontSize: 14, color: colors.ink, opacity: 0.7, marginTop: 8, textAlign: 'center', lineHeight: 24, writingDirection: 'rtl' }}>
          برنامه نتوانست این صفحه را نشان دهد. دوباره امتحان کنید.
        </Text>
        <Pressable accessibilityRole="button" onPress={this.retry}
          style={({ pressed }) => ({ marginTop: 20, backgroundColor: colors.red, borderRadius: 14, paddingVertical: 12, paddingHorizontal: 28, opacity: pressed ? 0.8 : 1 })}>
          <Text style={{ fontFamily: family.bold, fontSize: 15, color: '#fff' }}>تلاش دوباره</Text>
        </Pressable>
      </View>
    );
  }
}
