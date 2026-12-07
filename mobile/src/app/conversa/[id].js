// Conversa em tela cheia (celular, ou tablet quando a notificação abre direto). O conteúdo está em ConversationView,
// que o tablet também usa no painel da direita.
import { router, useLocalSearchParams } from 'expo-router';
import { ConversationView } from '../../components/ConversationView';

export default function Conversa() {
  const { id } = useLocalSearchParams();
  return <ConversationView id={Number(id)} onClose={() => (router.canGoBack() ? router.back() : router.replace('/'))} />;
}
