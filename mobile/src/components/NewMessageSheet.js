// Nova conversa: escolhe o setor, escreve a primeira mensagem e manda agora (POST /api/conversations/start).
// Sem contato (número novo), pede também telefone e nome. A conversa já fica com quem mandou.
import { useEffect, useState } from 'react';
import { ActivityIndicator, Alert, KeyboardAvoidingView, Modal, Platform, Pressable, StyleSheet, Text, TextInput, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { Talk } from '../lib/api';
import { useAuth } from '../lib/auth';
import { mySectors, phoneDigits } from '../lib/format';
import { colors } from '../lib/theme';
import { Chip } from './ui';

export function NewMessageSheet({ open, contact, onClose, onStarted }) {
  const insets = useSafeAreaInsets();
  const { me } = useAuth();
  const sectors = mySectors(me);
  const [sector, setSector] = useState(null);
  const [phone, setPhone] = useState('');
  const [name, setName] = useState('');
  const [text, setText] = useState('');
  const [sending, setSending] = useState(false);

  useEffect(() => {
    if (open) {
      setSector(sectors.length === 1 ? Number(sectors[0].id) : null);
      setPhone('');
      setName('');
      setText('');
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open]);

  const digits = contact ? 'ok' : phoneDigits(phone);
  const ready = !!digits && !!sector && text.trim() !== '' && !sending;

  const send = async () => {
    if (!ready) return;
    setSending(true);
    try {
      const body = { sector_id: sector, body: text.trim() };
      if (contact) body.contact_id = contact.id;
      else Object.assign(body, { phone: digits, name: name.trim() });
      const r = await Talk.startConversation(body);
      onClose();
      if (r.existing) {
        Alert.alert('Já tem conversa aberta', 'Este cliente já está numa conversa. Abrimos ela para você continuar; a mensagem não foi enviada.');
      }
      onStarted(r.conversation_id);
    } catch (e) {
      Alert.alert('Mensagem não enviada', e.message);
    } finally {
      setSending(false);
    }
  };

  return (
    <Modal visible={open} animationType="slide" transparent onRequestClose={onClose}>
      <Pressable style={styles.backdrop} onPress={onClose} accessibilityLabel="Fechar" />
      <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
        <View style={[styles.sheet, { paddingBottom: insets.bottom + 16 }]}>
          <Text style={styles.title}>{contact ? `Mensagem para ${contact.name || contact.phone}` : 'Nova conversa'}</Text>
          {!contact ? (
            <>
              <Text style={styles.label} nativeID="lbl-phone">Telefone com DDD</Text>
              <TextInput
                value={phone}
                onChangeText={setPhone}
                placeholder="(31) 99999-0000"
                keyboardType="phone-pad"
                accessibilityLabelledBy="lbl-phone"
                style={styles.input}
              />
              <Text style={styles.label} nativeID="lbl-name">Nome (opcional)</Text>
              <TextInput value={name} onChangeText={setName} placeholder="Nome do cliente" accessibilityLabelledBy="lbl-name" style={styles.input} />
            </>
          ) : null}
          <Text style={styles.label}>Setor</Text>
          <View style={styles.wrap}>
            {sectors.map((s) => (
              <Chip key={s.id} label={s.name} selected={sector === Number(s.id)} onPress={() => setSector(Number(s.id))} />
            ))}
            {!sectors.length ? <Text style={styles.hint}>Você não está em nenhum setor. Peça ao supervisor.</Text> : null}
          </View>
          <Text style={styles.label} nativeID="lbl-msg">Mensagem</Text>
          <TextInput
            value={text}
            onChangeText={setText}
            placeholder="Primeira mensagem ao cliente"
            multiline
            accessibilityLabelledBy="lbl-msg"
            style={[styles.input, { minHeight: 96, textAlignVertical: 'top' }]}
          />
          <Text style={styles.hint}>Vai pelo número de atendimento (QR Code), assinada com o seu nome, e a conversa fica com você.</Text>
          <Pressable
            accessibilityRole="button"
            disabled={!ready}
            onPress={send}
            style={[styles.button, !ready && { opacity: 0.4 }]}
          >
            {sending ? <ActivityIndicator color="#FFFFFF" /> : <Text style={styles.buttonText}>Enviar</Text>}
          </Pressable>
        </View>
      </KeyboardAvoidingView>
    </Modal>
  );
}

const styles = StyleSheet.create({
  backdrop: { flex: 1, backgroundColor: 'rgba(17,21,18,0.35)' },
  sheet: { backgroundColor: colors.bg, borderTopLeftRadius: 22, borderTopRightRadius: 22, padding: 20, gap: 8, width: '100%', maxWidth: 640, alignSelf: 'center' },
  title: { fontSize: 20, fontWeight: '700', color: colors.ink, marginBottom: 4 },
  label: { fontSize: 13, fontWeight: '600', color: colors.muted, marginTop: 6 },
  input: { borderWidth: 1, borderColor: colors.chipLine, borderRadius: 12, paddingHorizontal: 12, paddingVertical: 10, fontSize: 16, color: colors.text },
  wrap: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
  hint: { fontSize: 13, color: colors.muted },
  button: { marginTop: 8, height: 50, borderRadius: 25, backgroundColor: colors.primary, alignItems: 'center', justifyContent: 'center' },
  buttonText: { color: '#FFFFFF', fontSize: 17, fontWeight: '600' },
});
