// Gravar áudio para o cliente: toca no microfone, grava (o tempo aparece), e escolhe Enviar ou Descartar.
// Grava em M4A (AAC, mono, 64 kbps); o Talk manda ao WhatsApp como mensagem de voz. O microfone só é pedido aqui.
import { useEffect, useRef, useState } from 'react';
import { ActivityIndicator, Alert, Pressable, StyleSheet, Text, View } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import {
  RecordingPresets,
  requestRecordingPermissionsAsync,
  setAudioModeAsync,
  useAudioRecorder,
  useAudioRecorderState,
} from 'expo-audio';
import { duration } from '../lib/format';
import { colors } from '../lib/theme';

const VOICE = { ...RecordingPresets.HIGH_QUALITY, numberOfChannels: 1, bitRate: 64000 };
const MAX_SECONDS = 600; // 10 min: para sozinho e fica esperando Enviar ou Descartar

/** Barra que substitui o campo de mensagem enquanto grava. onSend recebe { uri, name, mimeType }. */
export function VoiceRecorder({ onSend, onClose }) {
  const recorder = useAudioRecorder(VOICE);
  const state = useAudioRecorderState(recorder, 250);
  const [phase, setPhase] = useState('starting'); // starting | recording | stopped | sending
  const stopped = useRef(false);

  useEffect(() => {
    let alive = true;
    (async () => {
      const perm = await requestRecordingPermissionsAsync();
      if (!perm.granted) {
        Alert.alert('Sem acesso ao microfone', 'Libere o microfone para o Connect Talk nos Ajustes do celular para gravar áudio.');
        onClose();
        return;
      }
      await setAudioModeAsync({ allowsRecording: true, playsInSilentMode: true });
      await recorder.prepareToRecordAsync();
      if (!alive) return;
      recorder.record();
      setPhase('recording');
    })().catch((e) => {
      Alert.alert('Não deu para gravar', e?.message || 'Tente de novo.');
      onClose();
    });
    return () => {
      alive = false;
      if (!stopped.current) recorder.stop().catch(() => {});
      setAudioModeAsync({ allowsRecording: false, playsInSilentMode: true }).catch(() => {}); // volta o som para o alto-falante
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const stop = async () => {
    if (stopped.current) return recorder.uri;
    stopped.current = true;
    await recorder.stop();
    return recorder.uri;
  };

  useEffect(() => {
    if (phase === 'recording' && state.durationMillis >= MAX_SECONDS * 1000) {
      stop().then(() => setPhase('stopped'));
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [state.durationMillis, phase]);

  const send = async () => {
    if (phase === 'starting' || phase === 'sending') return;
    setPhase('sending');
    try {
      const uri = await stop();
      if (!uri) throw new Error('A gravação não foi salva.');
      if ((state.durationMillis || 0) < 700) {
        onClose(); // toque sem querer: não manda meio segundo de silêncio
        return;
      }
      await onSend({ uri, name: 'audio.m4a', mimeType: 'audio/mp4', voice: true }); // voice: vai como mensagem de voz (Ogg/Opus)
      onClose();
    } catch (e) {
      Alert.alert('Áudio não enviado', e?.message || 'Tente de novo.');
      setPhase('stopped');
    }
  };

  const discard = async () => {
    await stop().catch(() => {});
    onClose();
  };

  const secs = Math.floor((state.durationMillis || 0) / 1000);
  return (
    <View style={styles.bar}>
      <Pressable accessibilityRole="button" accessibilityLabel="Descartar áudio" onPress={discard} style={styles.trash} hitSlop={8}>
        <Ionicons name="trash-outline" size={22} color={colors.danger} />
      </Pressable>
      <View style={styles.middle} accessibilityLiveRegion="polite">
        {phase === 'starting' ? <ActivityIndicator color={colors.primary} /> : <View style={[styles.dot, phase !== 'recording' && { backgroundColor: colors.muted }]} />}
        <Text style={styles.time}>{duration(secs)}</Text>
        <Text style={styles.hint}>{phase === 'recording' ? 'Gravando…' : phase === 'sending' ? 'Enviando…' : phase === 'stopped' ? 'Parou' : ''}</Text>
      </View>
      <Pressable
        accessibilityRole="button"
        accessibilityLabel="Enviar áudio"
        onPress={send}
        disabled={phase === 'starting' || phase === 'sending'}
        style={[styles.send, (phase === 'starting' || phase === 'sending') && { opacity: 0.5 }]}
      >
        {phase === 'sending' ? <ActivityIndicator color="#FFFFFF" /> : <Ionicons name="send" size={20} color="#FFFFFF" />}
      </Pressable>
    </View>
  );
}

const styles = StyleSheet.create({
  bar: { flex: 1, flexDirection: 'row', alignItems: 'center', gap: 10 },
  trash: { width: 40, height: 40, alignItems: 'center', justifyContent: 'center' },
  middle: { flex: 1, flexDirection: 'row', alignItems: 'center', gap: 10, height: 44, paddingHorizontal: 14, borderRadius: 22, backgroundColor: '#F1F3F2' },
  dot: { width: 10, height: 10, borderRadius: 5, backgroundColor: colors.danger },
  time: { fontSize: 16, fontWeight: '600', color: colors.text, fontVariant: ['tabular-nums'] },
  hint: { fontSize: 14, color: colors.muted },
  send: { width: 44, height: 44, borderRadius: 22, backgroundColor: colors.primary, alignItems: 'center', justifyContent: 'center' },
});
