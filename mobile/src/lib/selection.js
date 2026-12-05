// Conversa aberta. No celular, abrir uma conversa empurra a tela /conversa/{id}; no tablet, ela aparece no painel da
// direita, ao lado da lista. As listas, os avisos e as notificações chamam openConversation e não precisam saber qual.
import { createContext, createElement, useCallback, useContext, useEffect, useMemo, useState } from 'react';
import { useWindowDimensions } from 'react-native';
import { router } from 'expo-router';
import { isWide } from './split';

const SelectionContext = createContext({ wide: false, selected: null, openConversation: () => {}, closeConversation: () => {} });

export function SelectionProvider({ children }) {
  const { width } = useWindowDimensions();
  const wide = isWide(width);
  const [selected, setSelected] = useState(null);

  const openConversation = useCallback(
    (id) => {
      const n = Number(id);
      if (!n) return;
      if (wide) {
        setSelected(n);
        if (router.canDismiss()) router.dismissTo('/'); // veio de uma tela empurrada: volta para a divisão
      } else {
        router.push(`/conversa/${n}`);
      }
    },
    [wide],
  );
  const closeConversation = useCallback(() => setSelected(null), []);

  // a janela encolheu (iPad em tela dividida com outro app): a conversa aberta vira tela cheia
  useEffect(() => {
    if (!wide && selected) {
      router.push(`/conversa/${selected}`);
      setSelected(null);
    }
  }, [wide, selected]);

  const value = useMemo(() => ({ wide, selected, openConversation, closeConversation }), [wide, selected, openConversation, closeConversation]);
  return createElement(SelectionContext.Provider, { value }, children);
}

export function useSelection() {
  return useContext(SelectionContext);
}
