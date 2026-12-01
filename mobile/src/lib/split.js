// Tablet (iPad e Android): a partir desta largura a tela se divide em lista à esquerda e conversa à direita.
// 768 é a largura do iPad menor em pé; celular deitado fica de fora porque o app trava o celular em pé.
export const WIDE_MIN = 768;

export function isWide(width) {
  return Number(width) >= WIDE_MIN;
}

/** Largura da coluna da lista: 38% da tela, entre 340 e 420. */
export function listWidth(width) {
  return Math.round(Math.min(420, Math.max(340, Number(width) * 0.38)));
}
