// Floral da Connect (o contorno do símbolo repetido em quatro direções), o mesmo do fundo do ícone do app
// (public/assets/icons/talk.svg). Ocupa o pai inteiro; use dentro de uma View com position relative.
import { memo } from 'react';
import { StyleSheet } from 'react-native';
import Svg, { Defs, G, Path, Pattern, Rect } from 'react-native-svg';

const MARK =
  'M35.6,14.8c-10.4,2.1-18.2,11.3-18.2,22.3c0,6.1,2.4,11.7,6.4,15.8l16.4,16.5l16.4-16.5c3.9-4.1,6.4-9.7,6.4-15.8c0-12.1-9.4-21.9-21.3-22.7v8.9c0,0,0,0,0,0h0v4.6l2.7-4c5.5,1.8,9.4,6.9,9.4,13c0,3.7-1.4,7-3.8,9.4l0,0l-9.9,9.9l-9.9-9.9l0,0c-2.4-2.5-3.8-5.8-3.8-9.4c0-7,5.3-12.8,12.1-13.6v-8.9c0,0,0,0,0,0v-4.2L35.6,14.8L35.6,14.8z';
const SPOTS = [
  [0, 0],
  [150, 0],
  [0, 150],
  [150, 150],
  [75, 75],
];

/** @param tile tamanho de cada repetição em pontos (o desenho base tem 150) */
export const Floral = memo(function Floral({ color = '#B7BCB9', tile = 120, strokeWidth = 0.9, opacity = 0.9, id = 'floral' }) {
  const scale = tile / 150;
  return (
    <Svg style={StyleSheet.absoluteFill} pointerEvents="none" accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
      <Defs>
        <Pattern id={id} width={tile} height={tile} patternUnits="userSpaceOnUse">
          <G scale={scale} opacity={opacity}>
            {SPOTS.flatMap(([x, y]) =>
              [0, 90, 180, 270].map((r) => (
                <G key={`${x}-${y}-${r}`} transform={`translate(${x} ${y}) rotate(${r}) translate(-40.2 -70.4)`}>
                  <Path d={MARK} fill="none" stroke={color} strokeWidth={strokeWidth / scale} />
                </G>
              )),
            )}
          </G>
        </Pattern>
      </Defs>
      <Rect width="100%" height="100%" fill={`url(#${id})`} />
    </Svg>
  );
});
