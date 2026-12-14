// Raiz do app: quem não entrou vê o login; quem entrou vê as abas. Tocar numa notificação abre a conversa.
// Celular fica sempre em pé; tablet gira (em pé ou deitado) e divide a tela em lista e conversa.
import { useEffect, useRef, useState } from 'react';
import { ActivityIndicator, View } from 'react-native';
import { Stack } from 'expo-router';
import { StatusBar } from 'expo-status-bar';
import * as SplashScreen from 'expo-splash-screen';
import * as Notifications from 'expo-notifications';
import * as Device from 'expo-device';
import * as ScreenOrientation from 'expo-screen-orientation';
import { SafeAreaProvider } from 'react-native-safe-area-context';
import { AuthProvider, useAuth } from '../lib/auth';
import { SelectionProvider, useSelection } from '../lib/selection';
import { IntroAnimation } from '../components/IntroAnimation';

// a tela nativa (logo da Connect) fica até a animação de abertura desenhar o primeiro quadro, que é igual a ela
SplashScreen.preventAutoHideAsync().catch(() => {});
import { colors } from '../lib/theme';

function notificationConversation(response) {
  return response?.notification?.request?.content?.data?.conversation_id;
}

function Root() {
  const { ready, me } = useAuth();
  const { openConversation } = useSelection();
  const handled = useRef(null); // a mesma notificação abre a conversa uma vez só (girar o tablet refaz o efeito)

  useEffect(() => {
    if (Device.deviceType === Device.DeviceType.PHONE) {
      ScreenOrientation.lockAsync(ScreenOrientation.OrientationLock.PORTRAIT_UP).catch(() => {});
    }
  }, []);

  useEffect(() => {
    const openFromNotification = (response) => {
      const key = response?.notification?.request?.identifier;
      if (key && handled.current === key) return;
      handled.current = key;
      openConversation(notificationConversation(response));
    };
    if (!me) return undefined;
    // app fechado: a notificação que abriu o app
    const last = Notifications.getLastNotificationResponse();
    if (last) openFromNotification(last);
    const sub = Notifications.addNotificationResponseReceivedListener(openFromNotification);
    return () => sub.remove();
  }, [me, openConversation]);

  if (!ready) {
    return (
      <View style={{ flex: 1, alignItems: 'center', justifyContent: 'center', backgroundColor: colors.bg }}>
        <ActivityIndicator color={colors.primary} />
      </View>
    );
  }
  return (
    <Stack screenOptions={{ headerShown: false, contentStyle: { backgroundColor: colors.bg } }}>
      <Stack.Protected guard={!me}>
        <Stack.Screen name="login" />
      </Stack.Protected>
      <Stack.Protected guard={!!me}>
        <Stack.Screen name="(tabs)" />
        <Stack.Screen name="conversa/[id]" />
        <Stack.Screen name="grupo/[id]" />
        <Stack.Screen name="contatos/index" />
        <Stack.Screen name="contatos/[id]" />
      </Stack.Protected>
    </Stack>
  );
}

export default function Layout() {
  const [intro, setIntro] = useState(true);
  return (
    <SafeAreaProvider>
      <AuthProvider>
        <SelectionProvider>
          <StatusBar style="dark" />
          <Root />
          {intro ? <IntroAnimation onFirstFrame={() => SplashScreen.hideAsync().catch(() => {})} onDone={() => setIntro(false)} /> : null}
        </SelectionProvider>
      </AuthProvider>
    </SafeAreaProvider>
  );
}
