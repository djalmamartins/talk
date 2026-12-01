// Abertura do app (pedido do Djalma em 01/12/2026): primeiro o logo da Connect, depois as letras de "talk" pulando
// uma a uma (t, a, l, k) e por fim o contorno do balão sendo desenhado. Depois some e mostra o app.
// A tela nativa de abertura já mostra o logo da Connect do mesmo tamanho (240 de largura), então a troca não pisca.
// Ao sair o logo, entra no fundo o floral do ícone, e as cores são o grafite do ícone.
// Tocar pula a animação; com "Reduzir movimento" ligado no celular, só aparece e some.
import { useEffect, useMemo, useRef } from 'react';
import { AccessibilityInfo, Animated, Easing, Pressable, StyleSheet, useWindowDimensions } from 'react-native';
import Svg, { Path } from 'react-native-svg';
import { Floral } from './Floral';
import { CONNECT_GOLD, CONNECT_LOGO_PATH, CONNECT_LOGO_VIEWBOX } from '../lib/connectLogo';

const BG = '#ECEEED';
const INK = '#3B403D';
const BUBBLE = 'M54 22.5 H22 a5 5 0 0 0 -5 5 V44 a5 5 0 0 0 5 5 H25 V54.5 L31 49 H58 a5 5 0 0 0 5 -5 V33';
const BUBBLE_LENGTH = 130; // comprimento do contorno no desenho de 80×80 (um pouco acima do real, ~127)
const LETTERS = ['t', 'a', 'l', 'k'];
const AnimatedPath = Animated.createAnimatedComponent(Path);

export function IntroAnimation({ onDone, onFirstFrame }) {
  const { width, height } = useWindowDimensions();
  const size = Math.min(320, Math.round(Math.min(width, height) * 0.62)); // desenho do ícone (80×80) nesta medida
  const k = size / 80;

  const logo = useRef(new Animated.Value(1)).current; // começa visível, igual à tela nativa
  const letters = useMemo(() => LETTERS.map(() => new Animated.Value(0)), []);
  const draw = useRef(new Animated.Value(BUBBLE_LENGTH)).current;
  const fade = useRef(new Animated.Value(1)).current;
  const finished = useRef(false);

  const finish = () => {
    if (finished.current) return;
    finished.current = true;
    Animated.timing(fade, { toValue: 0, duration: 280, useNativeDriver: true }).start(() => onDone());
  };

  useEffect(() => {
    let anim;
    AccessibilityInfo.isReduceMotionEnabled()
      .catch(() => false)
      .then((reduce) => {
        if (finished.current) return;
        if (reduce) {
          letters.forEach((v) => v.setValue(1));
          draw.setValue(0);
          anim = Animated.sequence([
            Animated.delay(500),
            Animated.timing(logo, { toValue: 0, duration: 200, useNativeDriver: true }),
            Animated.delay(700),
          ]);
        } else {
          anim = Animated.sequence([
            Animated.delay(700), // o logo da Connect fica um instante
            Animated.timing(logo, { toValue: 0, duration: 320, easing: Easing.in(Easing.quad), useNativeDriver: true }),
            Animated.stagger(
              130,
              letters.map((v) => Animated.spring(v, { toValue: 1, friction: 4, tension: 120, useNativeDriver: true })),
            ),
            // o contorno do balão (não roda no driver nativo: é atributo do SVG)
            Animated.timing(draw, { toValue: 0, duration: 750, easing: Easing.inOut(Easing.cubic), useNativeDriver: false }),
            Animated.delay(450),
          ]);
        }
        anim.start(({ finished: ok }) => ok && finish());
      });
    return () => anim?.stop();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const fontSize = 19 * k;
  return (
    <Animated.View style={[StyleSheet.absoluteFill, styles.root, { opacity: fade }]} onLayout={onFirstFrame}>
      {/* o floral do fundo do ícone aparece enquanto o logo da Connect sai */}
      <Animated.View style={[StyleSheet.absoluteFill, { opacity: logo.interpolate({ inputRange: [0, 1], outputRange: [1, 0] }) }]}>
        <Floral id="intro-floral" />
      </Animated.View>
      <Pressable style={styles.center} onPress={finish} accessibilityRole="button" accessibilityLabel="Connect Talk. Toque para entrar">
        <Animated.View
          style={[styles.layer, { opacity: logo, transform: [{ scale: logo.interpolate({ inputRange: [0, 1], outputRange: [0.92, 1] }) }] }]}
        >
          <Svg width={240} height={80} viewBox={CONNECT_LOGO_VIEWBOX}>
            <Path d={CONNECT_LOGO_PATH} fill={CONNECT_GOLD} />
          </Svg>
        </Animated.View>

        <Animated.View style={{ width: size, height: size }}>
          <Svg width={size} height={size} viewBox="0 0 80 80" style={StyleSheet.absoluteFill}>
            <AnimatedPath
              d={BUBBLE}
              fill="none"
              stroke={INK}
              strokeWidth={2.1}
              strokeLinecap="round"
              strokeLinejoin="round"
              strokeDasharray={[BUBBLE_LENGTH, BUBBLE_LENGTH]}
              strokeDashoffset={draw}
            />
          </Svg>
          {/* "talk" com a linha de base em y=41 do desenho de 80×80, como no ícone */}
          <Animated.View style={[styles.word, { top: 41 * k - 0.92 * fontSize, height: fontSize * 1.25 }]}>
            {LETTERS.map((ch, i) => (
              <Animated.Text
                key={ch}
                style={{
                  fontSize,
                  lineHeight: fontSize * 1.25,
                  fontWeight: '600',
                  letterSpacing: -0.4 * k,
                  color: INK,
                  opacity: letters[i].interpolate({ inputRange: [0, 0.3, 1], outputRange: [0, 1, 1] }),
                  transform: [
                    { translateY: letters[i].interpolate({ inputRange: [0, 1], outputRange: [-fontSize * 1.6, 0] }) },
                    { scale: letters[i].interpolate({ inputRange: [0, 1], outputRange: [0.6, 1] }) },
                  ],
                }}
              >
                {ch}
              </Animated.Text>
            ))}
          </Animated.View>
        </Animated.View>
      </Pressable>
    </Animated.View>
  );
}

const styles = StyleSheet.create({
  root: { backgroundColor: BG, zIndex: 100 },
  center: { flex: 1, alignItems: 'center', justifyContent: 'center' },
  layer: { position: 'absolute' },
  word: { position: 'absolute', left: 0, right: 0, flexDirection: 'row', justifyContent: 'center', alignItems: 'flex-end' },
});
