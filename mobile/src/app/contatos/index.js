// Contatos: busca por nome, telefone, condomínio ou unidade (GET /api/contacts) e "Nova conversa" para um número novo.
import { useCallback, useEffect, useRef, useState } from 'react';
import { ActivityIndicator, FlatList, Pressable, StyleSheet, Text, TextInput, View } from 'react-native';
import { router } from 'expo-router';
import { Ionicons } from '@expo/vector-icons';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { Talk } from '../../lib/api';
import { useSelection } from '../../lib/selection';
import { colors } from '../../lib/theme';
import { displayName, erpLine, listTime } from '../../lib/format';
import { Avatar, Empty, LargeTitle } from '../../components/ui';
import { NewMessageSheet } from '../../components/NewMessageSheet';

export default function Contatos() {
  const insets = useSafeAreaInsets();
  const { openConversation } = useSelection();
  const [q, setQ] = useState('');
  const [items, setItems] = useState(null);
  const [page, setPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState(null);
  const [newOpen, setNewOpen] = useState(false);
  const seq = useRef(0); // resposta de uma busca antiga não sobrescreve a nova

  const load = useCallback(async (query, p) => {
    const mine = ++seq.current;
    setLoading(true);
    try {
      const r = await Talk.contacts(query, p);
      if (mine !== seq.current) return;
      setItems((prev) => (p === 1 ? r.items : [...(prev || []), ...r.items]));
      setPage(p);
      setTotal(r.total);
      setError(null);
    } catch (e) {
      if (mine === seq.current) setError(e.message);
    } finally {
      if (mine === seq.current) setLoading(false);
    }
  }, []);

  useEffect(() => {
    const t = setTimeout(() => load(q.trim(), 1), q ? 350 : 0);
    return () => clearTimeout(t);
  }, [q, load]);

  return (
    <View style={{ flex: 1, backgroundColor: colors.bg, paddingTop: insets.top }}>
      <View style={styles.top}>
        <Pressable accessibilityRole="button" accessibilityLabel="Voltar" onPress={() => router.back()} style={styles.back}>
          <Ionicons name="chevron-back" size={28} color={colors.primary} />
        </Pressable>
      </View>
      <LargeTitle subtitle={items ? `${total} ${total === 1 ? 'contato' : 'contatos'}` : ' '}>Contatos</LargeTitle>
      <View style={styles.searchBox}>
        <Ionicons name="search" size={18} color={colors.muted} />
        <TextInput
          value={q}
          onChangeText={setQ}
          placeholder="Nome, telefone, condomínio ou unidade"
          accessibilityLabel="Buscar contato"
          autoCorrect={false}
          returnKeyType="search"
          style={styles.search}
        />
        {loading ? <ActivityIndicator size="small" color={colors.primary} /> : null}
      </View>
      <FlatList
        data={items || []}
        keyExtractor={(c) => String(c.id)}
        keyboardShouldPersistTaps="handled"
        contentContainerStyle={{ paddingBottom: 40 + insets.bottom }}
        onEndReachedThreshold={0.4}
        onEndReached={() => {
          if (!loading && items && items.length < total) load(q.trim(), page + 1);
        }}
        ListHeaderComponent={
          <Pressable accessibilityRole="button" onPress={() => setNewOpen(true)} style={styles.newRow}>
            <View style={styles.newIcon}>
              <Ionicons name="create-outline" size={22} color="#FFFFFF" />
            </View>
            <Text style={styles.newText}>Nova conversa com um número</Text>
          </Pressable>
        }
        ListEmptyComponent={
          error ? <Empty title="Não deu para carregar" text={error} /> : items ? <Empty title="Ninguém encontrado" text="Tente outro nome ou o telefone com DDD." /> : null
        }
        renderItem={({ item }) => (
          <Pressable
            onPress={() => router.push(`/contatos/${item.id}`)}
            style={({ pressed }) => [styles.row, pressed && { backgroundColor: '#F4F6F5' }]}
          >
            <Avatar name={item.name} phone={item.phone} size={46} />
            <View style={{ flex: 1, minWidth: 0 }}>
              <Text numberOfLines={1} style={styles.name}>
                {displayName(item.name, item.phone)}
                {item.blocked_at ? '  · bloqueado' : ''}
              </Text>
              <Text numberOfLines={1} style={styles.sub}>
                {[erpLine(item.erp_snapshot) || item.phone, item.last_contact_at ? `último contato ${listTime(item.last_contact_at)}` : null]
                  .filter(Boolean)
                  .join(' · ')}
              </Text>
            </View>
            <Ionicons name="chevron-forward" size={18} color={colors.chipLine} />
          </Pressable>
        )}
      />
      <NewMessageSheet open={newOpen} onClose={() => setNewOpen(false)} onStarted={openConversation} />
    </View>
  );
}

const styles = StyleSheet.create({
  top: { flexDirection: 'row', paddingHorizontal: 8, paddingTop: 4 },
  back: { width: 44, height: 44, alignItems: 'center', justifyContent: 'center' },
  searchBox: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
    marginHorizontal: 18,
    marginVertical: 10,
    paddingHorizontal: 12,
    height: 44,
    borderRadius: 12,
    backgroundColor: '#F1F3F2',
  },
  search: { flex: 1, fontSize: 16, color: colors.text },
  newRow: { flexDirection: 'row', alignItems: 'center', gap: 14, paddingHorizontal: 18, paddingVertical: 12 },
  newIcon: { width: 46, height: 46, borderRadius: 23, backgroundColor: colors.primary, alignItems: 'center', justifyContent: 'center' },
  newText: { fontSize: 17, fontWeight: '600', color: colors.primaryDark },
  row: { flexDirection: 'row', alignItems: 'center', gap: 14, paddingHorizontal: 18, paddingVertical: 10 },
  name: { fontSize: 17, fontWeight: '600', color: colors.text },
  sub: { fontSize: 14, color: colors.muted, marginTop: 2 },
});
