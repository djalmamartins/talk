// Contato: dados (e o que veio do ERP), conversas anteriores, notas e "Mandar mensagem" (GET /api/contacts/{id}).
import { useCallback, useEffect, useState } from 'react';
import { ActivityIndicator, Pressable, ScrollView, StyleSheet, Text, View } from 'react-native';
import { router, useLocalSearchParams } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { Talk } from '../../lib/api';
import { useSelection } from '../../lib/selection';
import { colors } from '../../lib/theme';
import { displayName, erpLine, listTime } from '../../lib/format';
import { Avatar, Empty } from '../../components/ui';
import { NewMessageSheet } from '../../components/NewMessageSheet';

const STATUS = { pending: 'Na fila', open: 'Em atendimento', closed: 'Encerrada' };

export default function Contato() {
  const { id } = useLocalSearchParams();
  const insets = useSafeAreaInsets();
  const { openConversation } = useSelection();
  const [c, setC] = useState(null);
  const [error, setError] = useState(null);
  const [sheet, setSheet] = useState(false);

  const load = useCallback(async () => {
    try {
      setC(await Talk.contact(Number(id)));
      setError(null);
    } catch (e) {
      setError(e.message);
    }
  }, [id]);
  useEffect(() => {
    load();
  }, [load]);

  const open = (c?.history || []).find((h) => h.status !== 'closed');

  return (
    <View style={{ flex: 1, backgroundColor: colors.bg }}>
      <View style={[styles.top, { paddingTop: insets.top + 4 }]}>
        <Pressable accessibilityRole="button" accessibilityLabel="Voltar" onPress={() => router.back()} style={styles.back}>
          <Ionicons name="chevron-back" size={28} color={colors.primary} />
        </Pressable>
      </View>
      {!c ? (
        <View style={styles.center}>{error ? <Empty title="Não deu para abrir" text={error} /> : <ActivityIndicator color={colors.primary} />}</View>
      ) : (
        <ScrollView contentContainerStyle={[styles.body, { paddingBottom: 40 + insets.bottom }]}>
          <View style={styles.head}>
            <Avatar name={c.name} phone={c.phone} size={84} />
            <Text style={styles.name}>{displayName(c.name, c.phone)}</Text>
            <Text style={styles.sub}>{c.phone}</Text>
            {erpLine(c.erp_snapshot) ? <Text style={styles.sub}>{erpLine(c.erp_snapshot)}</Text> : null}
            {!c.erp_person_id ? <Text style={styles.hint}>Não identificado no Connect ERP</Text> : null}
          </View>

          {c.blocked_at ? (
            <View style={styles.blocked}>
              <Text style={styles.blockedText}>Contato bloqueado{c.block_reason ? `: ${c.block_reason}` : ''}. Desbloqueie pela web.</Text>
            </View>
          ) : open ? (
            <Pressable accessibilityRole="button" onPress={() => openConversation(open.id)} style={styles.button}>
              <Ionicons name="chatbubble" size={18} color="#FFFFFF" />
              <Text style={styles.buttonText}>Abrir a conversa em andamento</Text>
            </Pressable>
          ) : (
            <Pressable accessibilityRole="button" onPress={() => setSheet(true)} style={styles.button}>
              <Ionicons name="create-outline" size={18} color="#FFFFFF" />
              <Text style={styles.buttonText}>Mandar mensagem</Text>
            </Pressable>
          )}

          <Text style={styles.section}>Conversas</Text>
          {(c.history || []).length === 0 ? <Text style={styles.hint}>Nenhuma conversa que você possa ver.</Text> : null}
          {(c.history || []).map((h) => (
            <Pressable
              key={h.id}
              onPress={() => openConversation(h.id)}
              style={({ pressed }) => [styles.item, pressed && { backgroundColor: '#F4F6F5' }]}
            >
              <View style={{ flex: 1, minWidth: 0 }}>
                <Text numberOfLines={1} style={styles.itemTitle}>
                  {h.subject || 'Sem mensagem'}
                </Text>
                <Text numberOfLines={1} style={styles.itemSub}>
                  {[h.protocol, h.sector_name, STATUS[h.status] || h.status, listTime(h.opened_at)].filter(Boolean).join(' · ')}
                </Text>
              </View>
              <Ionicons name="chevron-forward" size={18} color={colors.chipLine} />
            </Pressable>
          ))}

          {(c.notes || []).length ? <Text style={styles.section}>Notas do contato</Text> : null}
          {(c.notes || []).map((n) => (
            <View key={n.id} style={styles.note}>
              <Text style={styles.noteHead}>
                {n.user_name || '—'} · {listTime(n.created_at)}
              </Text>
              <Text style={styles.noteBody}>{n.body}</Text>
            </View>
          ))}
        </ScrollView>
      )}
      <NewMessageSheet open={sheet} contact={c} onClose={() => setSheet(false)} onStarted={openConversation} />
    </View>
  );
}

const styles = StyleSheet.create({
  top: { flexDirection: 'row', paddingHorizontal: 8 },
  back: { width: 44, height: 44, alignItems: 'center', justifyContent: 'center' },
  center: { flex: 1, alignItems: 'center', justifyContent: 'center' },
  body: { paddingHorizontal: 18, gap: 10, width: '100%', maxWidth: 640, alignSelf: 'center' },
  head: { alignItems: 'center', gap: 4, paddingVertical: 8 },
  name: { fontSize: 24, fontWeight: '700', color: colors.ink, marginTop: 8, textAlign: 'center' },
  sub: { fontSize: 15, color: colors.muted, textAlign: 'center' },
  hint: { fontSize: 13, color: colors.muted },
  button: { flexDirection: 'row', gap: 8, height: 50, borderRadius: 25, backgroundColor: colors.primary, alignItems: 'center', justifyContent: 'center', marginVertical: 6 },
  buttonText: { color: '#FFFFFF', fontSize: 17, fontWeight: '600' },
  blocked: { backgroundColor: '#FBECD3', borderRadius: 12, padding: 12 },
  blockedText: { color: '#7A4B00', fontSize: 14 },
  section: { fontSize: 20, fontWeight: '700', color: colors.ink, marginTop: 14 },
  item: { flexDirection: 'row', alignItems: 'center', gap: 10, paddingVertical: 10, borderBottomWidth: StyleSheet.hairlineWidth, borderBottomColor: colors.line },
  itemTitle: { fontSize: 16, color: colors.text },
  itemSub: { fontSize: 13, color: colors.muted, marginTop: 2 },
  note: { backgroundColor: colors.note, borderRadius: 12, padding: 10, gap: 4 },
  noteHead: { fontSize: 12, fontWeight: '600', color: '#6B5A12' },
  noteBody: { fontSize: 15, color: colors.text },
});
