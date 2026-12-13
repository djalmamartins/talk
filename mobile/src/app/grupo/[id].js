// Grupo do WhatsApp em tela cheia: mensagens com o nome de quem escreveu, fotos, áudios, documentos, localização,
// figurinha e enquete (só leitura; o resultado detalhado fica na web). Responde com texto, arquivo ou áudio de voz.
// Mesmas rotas da web: /api/groups/{id}/messages|reply|attach|handled.
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
  ActivityIndicator,
  Alert,
  FlatList,
  Image,
  KeyboardAvoidingView,
  Platform,
  Pressable,
  StyleSheet,
  Text,
  TextInput,
  View,
} from 'react-native';
import { router, useLocalSearchParams } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import * as DocumentPicker from 'expo-document-picker';
import * as ImagePicker from 'expo-image-picker';
import { Talk, mediaSource } from '../../lib/api';
import { useDebounced, useRealtime } from '../../lib/realtime';
import { avatarColors, colors } from '../../lib/theme';
import { clock, isSticker, locationParts, mentionNames, quotePreview } from '../../lib/format';
import { openMedia } from '../../lib/media';
import { Avatar, Chip, RoundButton, WaText } from '../../components/ui';
import { AudioAttachment, FileAttachment } from '../../components/Attachment';
import { LocationCard } from '../../components/ConversationView';
import { VoiceRecorder } from '../../components/VoiceRecorder';

const LABEL = { image: 'Foto', audio: 'Áudio', video: 'Vídeo', document: 'Documento', sticker: 'Figurinha' };

/** A mensagem do grupo no formato que os anexos do app usam (m.group = arquivo em /media/grupo/{id}). */
const asFile = (m) => ({ id: m.id, group: true, type: m.type, media_mime: m.media?.mime, media_name: m.media?.name, media_size: m.media?.size });

export default function Grupo() {
  const { id } = useLocalSearchParams();
  const gid = Number(id);
  const insets = useSafeAreaInsets();
  const [group, setGroup] = useState(null);
  const [items, setItems] = useState(null);
  const [error, setError] = useState(null);
  const [text, setText] = useState('');
  const [replyTo, setReplyTo] = useState(null);
  const [sending, setSending] = useState(false);
  const [recording, setRecording] = useState(false);
  const [older, setOlder] = useState({ loading: false, end: false });
  const olderRef = useRef([]); // mensagens antigas já carregadas ao rolar para cima

  const load = useCallback(async () => {
    try {
      const r = await Talk.groupMessages(gid);
      setGroup(r.group);
      const fresh = r.items || [];
      const keep = olderRef.current.filter((o) => !fresh.some((f) => f.id === o.id));
      setItems([...keep, ...fresh]);
      setError(null);
    } catch (e) {
      setError(e.message);
    }
  }, [gid]);
  const later = useDebounced(load, 250);
  useEffect(() => {
    load();
  }, [load]);
  useRealtime((type, ev) => {
    if (type === 'open' || (type === 'group.message' && Number(ev?.group_id) === gid)) later();
  });

  const loadOlder = async () => {
    if (older.loading || older.end || !items?.length) return;
    setOlder({ loading: true, end: false });
    try {
      const r = await Talk.groupMessages(gid, items[0].id);
      const got = r.items || [];
      olderRef.current = [...got, ...olderRef.current];
      setItems((cur) => [...got, ...(cur || [])]);
      setOlder({ loading: false, end: got.length === 0 });
    } catch {
      setOlder({ loading: false, end: false });
    }
  };

  const list = useMemo(() => [...(items || [])].reverse(), [items]); // invertida: a mais nova embaixo
  const pendingMentions = (items || []).some((m) => m.mention && !m.handled);
  const canSend = group?.can_send !== false;
  // telefone => nome de quem já escreveu no grupo, para "@5531…" aparecer como "@Nome" (como na web)
  const names = useMemo(() => {
    const n = {};
    for (const m of items || []) if (m.sender_phone && m.sender && m.sender !== m.sender_phone) n[m.sender_phone] = m.sender;
    return n;
  }, [items]);

  const send = async () => {
    const t = text.trim();
    if (!t || sending) return;
    setSending(true);
    try {
      await Talk.groupReply(gid, t, replyTo?.id || null);
      setText('');
      setReplyTo(null);
      load();
    } catch (e) {
      Alert.alert('Mensagem não enviada', e.message);
    } finally {
      setSending(false);
    }
  };

  const upload = async (file) => {
    setSending(true);
    try {
      await Talk.groupAttach(gid, file);
      load();
    } catch (e) {
      Alert.alert('Arquivo não enviado', e.message);
    } finally {
      setSending(false);
    }
  };

  const attach = () =>
    Alert.alert('Enviar no grupo', undefined, [
      {
        text: 'Foto da galeria',
        onPress: async () => {
          const r = await ImagePicker.launchImageLibraryAsync({ mediaTypes: ['images'], quality: 0.8 });
          if (!r.canceled) upload({ uri: r.assets[0].uri, name: r.assets[0].fileName || 'foto.jpg', mimeType: r.assets[0].mimeType || 'image/jpeg' });
        },
      },
      {
        text: 'Documento',
        onPress: async () => {
          const r = await DocumentPicker.getDocumentAsync({ copyToCacheDirectory: true });
          if (!r.canceled) upload(r.assets[0]);
        },
      },
      { text: 'Cancelar', style: 'cancel' },
    ]);

  const handled = async () => {
    try {
      await Talk.groupHandled(gid);
      load();
    } catch (e) {
      Alert.alert('Não deu certo', e.message);
    }
  };

  return (
    <KeyboardAvoidingView style={{ flex: 1, backgroundColor: colors.chatBg }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
      <View style={[styles.header, { paddingTop: insets.top + 6 }]}>
        <Pressable accessibilityRole="button" accessibilityLabel="Voltar" onPress={() => (router.canGoBack() ? router.back() : router.replace('/grupos'))} style={styles.back}>
          <Ionicons name="chevron-back" size={28} color={colors.primary} />
        </Pressable>
        <Avatar name={group?.name} size={40} />
        <View style={{ flex: 1, minWidth: 0 }}>
          <Text numberOfLines={1} style={styles.hName}>
            {group?.name || 'Grupo'}
          </Text>
          <Text numberOfLines={1} style={styles.hSub}>
            {group?.condominium?.name || 'Grupo do WhatsApp'}
          </Text>
        </View>
      </View>
      {pendingMentions ? (
        <View style={styles.actionsBox}>
          <Text style={styles.mentionInfo}>Marcaram a Connect neste grupo.</Text>
          <Chip label="Marcar como vistas" selected onPress={handled} />
        </View>
      ) : null}

      {error && !items ? (
        <View style={styles.center}>
          <Text style={styles.hSub}>{error}</Text>
        </View>
      ) : !items ? (
        <View style={styles.center}>
          <ActivityIndicator color={colors.primary} />
        </View>
      ) : (
        <FlatList
          inverted
          data={list}
          keyExtractor={(m) => String(m.id)}
          contentContainerStyle={{ padding: 12, gap: 6 }}
          onEndReached={loadOlder}
          onEndReachedThreshold={0.3}
          ListFooterComponent={older.loading ? <ActivityIndicator color={colors.primary} style={{ margin: 12 }} /> : null}
          renderItem={({ item, index }) => (
            <GroupBubble m={item} names={names} first={list[index + 1]?.sender_key !== item.sender_key} onReply={() => setReplyTo(item)} />
          )}
        />
      )}

      {canSend ? (
        <View style={[styles.composerBox, { paddingBottom: Math.max(insets.bottom, 10) }]}>
          {replyTo ? (
            <View style={styles.replyBar}>
              <View style={{ flex: 1 }}>
                <Text style={styles.replyWho}>{replyTo.sender}</Text>
                <Text numberOfLines={1} style={styles.replyText}>
                  {replyTo.body ? quotePreview(replyTo.body) : LABEL[replyTo.type] || 'Mensagem'}
                </Text>
              </View>
              <Pressable accessibilityRole="button" accessibilityLabel="Cancelar resposta" onPress={() => setReplyTo(null)} style={styles.iconBtn}>
                <Ionicons name="close" size={20} color={colors.muted} />
              </Pressable>
            </View>
          ) : null}
          <View style={styles.composer}>
            {recording ? (
              <VoiceRecorder
                onSend={async (file) => {
                  await Talk.groupAttach(gid, file);
                  load();
                }}
                onClose={() => setRecording(false)}
              />
            ) : (
              <>
                <RoundButton label="Anexar arquivo ou foto" onPress={attach}>
                  <Ionicons name="attach" size={22} color={colors.text} />
                </RoundButton>
                <TextInput value={text} onChangeText={setText} placeholder="Mensagem para o grupo" accessibilityLabel="Mensagem para o grupo" multiline style={styles.input} />
                {!text.trim() && !sending ? (
                  <Pressable accessibilityRole="button" accessibilityLabel="Gravar áudio" onPress={() => setRecording(true)} style={styles.send}>
                    <Ionicons name="mic" size={22} color="#FFFFFF" />
                  </Pressable>
                ) : (
                  <Pressable accessibilityRole="button" accessibilityLabel="Enviar" disabled={sending} onPress={send} style={[styles.send, sending && { opacity: 0.4 }]}>
                    {sending ? <ActivityIndicator color="#FFFFFF" /> : <Ionicons name="send" size={20} color="#FFFFFF" />}
                  </Pressable>
                )}
              </>
            )}
          </View>
        </View>
      ) : (
        <View style={[styles.readOnly, { paddingBottom: Math.max(insets.bottom, 10) }]}>
          <Text style={styles.hSub}>Este número da Connect só faz envios; responda pelo número do atendimento.</Text>
        </View>
      )}
    </KeyboardAvoidingView>
  );
}

function GroupBubble({ m, names, first, onReply }) {
  const out = m.direction === 'out';
  if (m.direction === 'system') {
    return (
      <View style={styles.system}>
        <Text style={styles.systemText}>{m.body}</Text>
      </View>
    );
  }
  const ok = m.media?.state === 'ok';
  const file = asFile(m);
  const time = `${clock(m.created_at)}${m.edited ? ' · editada' : ''}${out ? (m.status === 'failed' ? '  falhou' : m.status === 'pending' ? '  …' : '  ✓') : ''}`;
  if (m.type === 'image' && ok && isSticker(m.type, m.media?.mime, m.body)) {
    return (
      <View style={{ alignSelf: out ? 'flex-end' : 'flex-start', gap: 2 }} accessibilityLabel="Figurinha">
        {!out && first ? <Text style={[styles.sender, { color: avatarColors(m.sender_key)[1] }]}>{m.sender}</Text> : null}
        <Image source={mediaSource(m.id, true)} style={{ width: 150, height: 150 }} resizeMode="contain" />
        <Text style={styles.stickerTime}>{time}</Text>
      </View>
    );
  }
  const loc = m.type === 'location' ? locationParts(m.body) : null;
  const reactions = Object.entries(m.reactions || {});
  return (
    <Pressable onLongPress={onReply} delayLongPress={300} accessibilityHint="Toque e segure para responder" style={[styles.bubble, out ? styles.out : styles.in, m.mention && !m.handled && styles.mention]}>
      {!out && first ? <Text style={[styles.sender, { color: avatarColors(m.sender_key)[1] }]}>{m.sender}</Text> : null}
      {out && first && m.sender ? <Text style={[styles.sender, { color: colors.primaryDark }]}>{m.sender}</Text> : null}
      {m.forwarded ? <Text style={styles.meta}>↪ Encaminhada</Text> : null}
      {m.reply_to ? (
        <View style={styles.quote}>
          <Text style={styles.replyWho}>{m.reply_to.sender || ''}</Text>
          <Text numberOfLines={2} style={styles.replyText}>
            {m.reply_to.body == null ? 'Mensagem apagada' : mentionNames(quotePreview(m.reply_to.body), names)}
          </Text>
        </View>
      ) : null}
      {m.deleted ? <Text style={[styles.msgText, { fontStyle: 'italic', color: colors.muted }]}>Mensagem apagada</Text> : null}
      {m.type === 'image' && ok ? (
        <Pressable onPress={() => openMedia(file).catch((e) => Alert.alert('Não deu para abrir', e.message))} accessibilityRole="imagebutton" accessibilityLabel="Abrir foto">
          <Image source={mediaSource(m.id, true)} style={styles.image} resizeMode="cover" />
        </Pressable>
      ) : null}
      {m.type === 'audio' && ok ? <AudioAttachment m={file} /> : null}
      {(m.type === 'document' || m.type === 'video') && ok ? <FileAttachment m={file} /> : null}
      {m.media && !ok && !m.deleted ? (
        <Text style={styles.meta}>{m.media.state === 'failed' ? `${LABEL[m.type] || 'Arquivo'} indisponível` : `${LABEL[m.type] || 'Arquivo'} chegando…`}</Text>
      ) : null}
      {loc ? <LocationCard loc={loc} /> : null}
      {m.poll ? <Poll p={m.poll} /> : null}
      {m.body && !loc && !m.poll && !m.deleted && !(m.type === 'document' && m.body === m.media?.name) ? <WaText text={mentionNames(m.body, names)} style={styles.msgText} /> : null}
      <Text style={styles.time}>{time}</Text>
      {reactions.length ? (
        <View style={styles.reactions}>
          {reactions.map(([emoji, n]) => (
            <Text key={emoji} style={styles.reaction}>
              {emoji}
              {n > 1 ? ` ${n}` : ''}
            </Text>
          ))}
        </View>
      ) : null}
    </Pressable>
  );
}

/** Enquete só para ler: opções, votos e barra (quem votou fica em "Mostrar votos" na web). */
function Poll({ p }) {
  const total = Math.max(1, p.voters || 0);
  return (
    <View style={{ gap: 6, minWidth: 220 }}>
      <Text style={styles.pollQ}>📊 {p.question}</Text>
      {(p.tally || []).map((t) => (
        <View key={t.option} style={{ gap: 3 }}>
          <View style={{ flexDirection: 'row', justifyContent: 'space-between', gap: 8 }}>
            <Text style={styles.msgText}>{t.option}</Text>
            <Text style={styles.pollVotes}>{t.votes}</Text>
          </View>
          <View style={styles.pollTrack}>
            <View style={[styles.pollBar, { width: `${Math.round((t.votes / total) * 100)}%` }]} />
          </View>
        </View>
      ))}
      <Text style={styles.meta}>
        {p.voters || 0} {p.voters === 1 ? 'pessoa votou' : 'pessoas votaram'}
      </Text>
    </View>
  );
}

const styles = StyleSheet.create({
  header: { backgroundColor: '#FFFFFF', flexDirection: 'row', alignItems: 'center', gap: 8, paddingHorizontal: 6, paddingBottom: 8, borderBottomWidth: StyleSheet.hairlineWidth, borderBottomColor: '#CDD5D0' },
  back: { width: 40, height: 44, alignItems: 'center', justifyContent: 'center' },
  hName: { fontSize: 17, fontWeight: '600', color: colors.ink },
  hSub: { fontSize: 13, color: colors.muted },
  actionsBox: { backgroundColor: '#FFF6D6', flexDirection: 'row', alignItems: 'center', gap: 10, paddingHorizontal: 14, paddingVertical: 8 },
  mentionInfo: { flex: 1, fontSize: 14, color: '#6B5A12' },
  center: { flex: 1, alignItems: 'center', justifyContent: 'center', padding: 24 },
  bubble: { maxWidth: '82%', borderRadius: 14, paddingHorizontal: 12, paddingVertical: 8, gap: 4 },
  in: { alignSelf: 'flex-start', backgroundColor: colors.bubbleIn, borderTopLeftRadius: 4 },
  out: { alignSelf: 'flex-end', backgroundColor: colors.bubbleOut, borderTopRightRadius: 4 },
  mention: { borderWidth: 1.5, borderColor: colors.gold },
  sender: { fontSize: 13, fontWeight: '700' },
  meta: { fontSize: 12, color: colors.muted },
  msgText: { fontSize: 15, lineHeight: 21, color: colors.text },
  time: { alignSelf: 'flex-end', fontSize: 11, color: colors.muted },
  stickerTime: { alignSelf: 'flex-end', fontSize: 11, color: colors.muted, backgroundColor: 'rgba(255,255,255,0.85)', borderRadius: 8, paddingHorizontal: 6, overflow: 'hidden' },
  image: { width: 220, height: 220, borderRadius: 10, backgroundColor: '#DDE3E0' },
  quote: { borderLeftWidth: 3, borderLeftColor: colors.primary, backgroundColor: 'rgba(17,21,18,0.05)', borderRadius: 6, paddingHorizontal: 8, paddingVertical: 4 },
  reactions: { flexDirection: 'row', gap: 4, alignSelf: 'flex-start' },
  reaction: { fontSize: 13, backgroundColor: '#FFFFFF', borderRadius: 10, paddingHorizontal: 6, paddingVertical: 1, overflow: 'hidden' },
  pollQ: { fontSize: 15, fontWeight: '700', color: colors.ink },
  pollVotes: { fontSize: 14, fontWeight: '600', color: colors.primaryDark },
  pollTrack: { height: 6, borderRadius: 3, backgroundColor: 'rgba(17,21,18,0.08)' },
  pollBar: { height: 6, borderRadius: 3, backgroundColor: colors.primary },
  system: { alignSelf: 'center', backgroundColor: '#FFFFFF', borderRadius: 12, paddingHorizontal: 12, paddingVertical: 6, maxWidth: '90%' },
  systemText: { fontSize: 13, color: '#4F5A54', textAlign: 'center' },
  composerBox: { backgroundColor: '#FFFFFF', borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: '#CDD5D0', paddingTop: 8 },
  composer: { flexDirection: 'row', alignItems: 'flex-end', gap: 6, paddingHorizontal: 10 },
  replyBar: { flexDirection: 'row', alignItems: 'center', marginHorizontal: 10, marginBottom: 8, paddingLeft: 10, borderLeftWidth: 3, borderLeftColor: colors.primary, backgroundColor: '#F1F3F2', borderRadius: 8 },
  replyWho: { fontSize: 12, fontWeight: '700', color: colors.primaryDark },
  replyText: { fontSize: 13, color: colors.muted },
  input: { flex: 1, minHeight: 44, maxHeight: 120, borderWidth: 1, borderColor: '#CFD8D3', borderRadius: 22, paddingHorizontal: 16, paddingTop: 11, paddingBottom: 11, fontSize: 15, color: colors.text, backgroundColor: '#F6F7F6' },
  iconBtn: { width: 40, height: 40, alignItems: 'center', justifyContent: 'center' },
  send: { width: 44, height: 44, borderRadius: 22, backgroundColor: colors.primary, alignItems: 'center', justifyContent: 'center' },
  readOnly: { backgroundColor: '#FFFFFF', padding: 14, borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: '#CDD5D0' },
});
