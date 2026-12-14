// Grupos do WhatsApp (como a tela Grupos da web, 1.12.0): ficam fora da fila e toda a equipe acompanha e responde.
// Lista com busca e o filtro "Me marcaram" (quando alguém marca o número da Connect). GET /api/groups.
import { useCallback, useEffect, useState } from 'react';
import { FlatList, RefreshControl, ScrollView, StyleSheet, TextInput, View } from 'react-native';
import { router } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { Talk } from '../../lib/api';
import { useDebounced, useRealtime } from '../../lib/realtime';
import { colors } from '../../lib/theme';
import { listTime, plain } from '../../lib/format';
import { Badge, Chip, ConversationRow, Empty, LargeTitle, RoundButton } from '../../components/ui';

export default function Grupos() {
  const insets = useSafeAreaInsets();
  const [q, setQ] = useState('');
  const [onlyMentions, setOnlyMentions] = useState(false);
  const [rows, setRows] = useState(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState(null);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const r = await Talk.groups(q.trim(), onlyMentions);
      setRows(r?.items || []);
      setError(null);
    } catch (e) {
      setError(e.message);
    } finally {
      setLoading(false);
    }
  }, [q, onlyMentions]);
  const later = useDebounced(load, 500);

  useEffect(() => {
    later();
  }, [q, onlyMentions, later]);
  useRealtime((type) => {
    if (type === 'open' || type === 'group.message') later();
  });

  const mentions = (rows || []).reduce((n, g) => n + (g.mentions > 0 ? 1 : 0), 0);

  return (
    <View style={{ flex: 1, backgroundColor: colors.bg, paddingTop: insets.top }}>
      <View style={styles.top}>
        <RoundButton label="Atualizar" onPress={load}>
          <Ionicons name="refresh" size={20} color={colors.ink} />
        </RoundButton>
      </View>
      <LargeTitle subtitle="Acompanhe e responda; grupo não entra na fila">Grupos</LargeTitle>
      <View style={styles.searchBox}>
        <Ionicons name="search" size={18} color={colors.muted} />
        <TextInput
          value={q}
          onChangeText={setQ}
          placeholder="Buscar grupo"
          accessibilityLabel="Buscar grupo"
          returnKeyType="search"
          style={styles.search}
        />
      </View>
      <View>
        <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={styles.chips}>
          <Chip label="Todos" selected={!onlyMentions} onPress={() => setOnlyMentions(false)} />
          <Chip label={mentions && !onlyMentions ? `Me marcaram ${mentions}` : 'Me marcaram'} selected={onlyMentions} onPress={() => setOnlyMentions(true)} />
        </ScrollView>
      </View>
      <FlatList
        data={rows || []}
        keyExtractor={(g) => String(g.id)}
        refreshControl={<RefreshControl refreshing={loading} onRefresh={load} tintColor={colors.primary} />}
        contentContainerStyle={{ paddingBottom: 110 + insets.bottom }}
        ListEmptyComponent={
          error ? (
            <Empty title="Sem conexão" text={error} />
          ) : rows ? (
            <Empty
              title={onlyMentions ? 'Ninguém marcou a Connect' : 'Nenhum grupo'}
              text={onlyMentions ? 'Quando alguém marcar o número num grupo, aparece aqui.' : 'Os grupos aparecem quando chega a primeira mensagem.'}
            />
          ) : null
        }
        renderItem={({ item }) => (
          <ConversationRow
            name={item.name}
            time={listTime(item.last_message_at)}
            timeStyle={item.unread ? { color: colors.primary, fontWeight: '600' } : null}
            preview={plain(item.preview) || 'Sem mensagem'}
            footer={[item.channel, item.mentions ? `${item.mentions} ${item.mentions === 1 ? 'marcação' : 'marcações'}` : null].filter(Boolean).join(' · ')}
            right={item.mentions ? <Badge count={`@${item.mentions}`} color={colors.gold} /> : item.unread ? <Badge count={item.unread} /> : null}
            onPress={() => router.push(`/grupo/${item.id}`)}
          />
        )}
      />
    </View>
  );
}

const styles = StyleSheet.create({
  top: { flexDirection: 'row', justifyContent: 'space-between', paddingHorizontal: 18, paddingTop: 8 },
  searchBox: { flexDirection: 'row', alignItems: 'center', gap: 8, marginHorizontal: 18, marginTop: 10, paddingHorizontal: 12, height: 40, borderRadius: 12, backgroundColor: '#F1F3F2' },
  search: { flex: 1, fontSize: 16, color: colors.text },
  chips: { gap: 8, paddingHorizontal: 18, paddingTop: 12, paddingBottom: 8 },
});
