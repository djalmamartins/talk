// Anexos dentro da conversa: áudio com tocador (play, barra e tempo) e documento ou vídeo que abre no visualizador do
// celular. O tocador só é criado quando a pessoa toca no play (uma conversa pode ter dezenas de áudios).
import { useEffect, useRef, useState } from 'react';
import { ActivityIndicator, Alert, Pressable, StyleSheet, Text, View } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { setAudioModeAsync, useAudioPlayer, useAudioPlayerStatus } from 'expo-audio';
import { audioSource, openMedia } from '../lib/media';
import { duration, fileSize } from '../lib/format';
import { colors } from '../lib/theme';

const LABEL = { audio: 'Áudio', video: 'Vídeo', document: 'Documento', image: 'Foto' };
let audioModeSet = false;

async function openOrWarn(m, setBusy) {
  setBusy(true);
  try {
    await openMedia(m);
  } catch (e) {
    Alert.alert('Não deu para abrir', e.message);
  } finally {
    setBusy(false);
  }
}

export function FileAttachment({ m }) {
  const [busy, setBusy] = useState(false);
  const icon = m.type === 'video' ? 'videocam-outline' : 'document-text-outline';
  const size = fileSize(m.media_size);
  return (
    <Pressable
      style={styles.file}
      onPress={() => !busy && openOrWarn(m, setBusy)}
      accessibilityRole="button"
      accessibilityLabel={`Abrir ${m.media_name || LABEL[m.type] || 'arquivo'}`}
    >
      <Ionicons name={icon} size={26} color={colors.primaryDark} />
      <View style={styles.fileText}>
        <Text numberOfLines={2} style={styles.fileName}>
          {m.media_name || LABEL[m.type] || 'Arquivo'}
        </Text>
        <Text style={styles.fileMeta}>{[LABEL[m.type], size].filter(Boolean).join(' · ')} · Tocar para abrir</Text>
      </View>
      {busy ? <ActivityIndicator color={colors.primary} /> : <Ionicons name="open-outline" size={18} color={colors.muted} />}
    </Pressable>
  );
}

export function AudioAttachment({ m }) {
  const [started, setStarted] = useState(false);
  if (!started) {
    return (
      <AudioShell
        playing={false}
        onToggle={() => setStarted(true)}
        progress={0}
        label="Áudio"
        m={m}
      />
    );
  }
  return <LiveAudio m={m} />;
}

function LiveAudio({ m }) {
  const player = useAudioPlayer(audioSource(m), { updateInterval: 250 });
  const status = useAudioPlayerStatus(player);
  const wantPlay = useRef(true);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    if (!audioModeSet) {
      audioModeSet = true;
      setAudioModeAsync({ playsInSilentMode: true }).catch(() => {});
    }
  }, []);

  // toca assim que carregar; sem carregar em 20 s, mostra o erro e oferece abrir pelo celular
  useEffect(() => {
    if (status.isLoaded && wantPlay.current) {
      wantPlay.current = false;
      player.play();
    }
  }, [status.isLoaded, player]);
  useEffect(() => {
    if (status.isLoaded) return undefined;
    const t = setTimeout(() => setFailed(true), 20000);
    return () => clearTimeout(t);
  }, [status.isLoaded]);
  useEffect(() => {
    if (status.didJustFinish) {
      player.pause();
      player.seekTo(0);
    }
  }, [status.didJustFinish, player]);

  if (failed && !status.isLoaded) {
    return <AudioFailed m={m} />;
  }
  const total = status.duration || 0;
  const progress = total > 0 ? Math.min(1, status.currentTime / total) : 0;
  const label = !status.isLoaded || status.isBuffering
    ? 'Carregando…'
    : `${duration(status.playing || status.currentTime > 0 ? status.currentTime : total)} / ${duration(total)}`;
  return (
    <AudioShell
      m={m}
      playing={status.playing}
      loading={!status.isLoaded}
      progress={progress}
      label={label}
      onToggle={() => (status.playing ? player.pause() : player.play())}
      onSeek={total > 0 ? (ratio) => player.seekTo(ratio * total) : undefined}
    />
  );
}

function AudioShell({ m, playing, loading, progress, label, onToggle, onSeek }) {
  const [width, setWidth] = useState(0);
  return (
    <View style={styles.audio}>
      <Pressable
        onPress={onToggle}
        style={styles.play}
        accessibilityRole="button"
        accessibilityLabel={playing ? 'Pausar áudio' : 'Ouvir áudio'}
        hitSlop={8}
      >
        {loading ? <ActivityIndicator color="#FFFFFF" size="small" /> : <Ionicons name={playing ? 'pause' : 'play'} size={20} color="#FFFFFF" />}
      </Pressable>
      <View style={styles.audioBody}>
        <Pressable
          onLayout={(e) => setWidth(e.nativeEvent.layout.width)}
          onPress={(e) => onSeek && width > 0 && onSeek(Math.max(0, Math.min(1, e.nativeEvent.locationX / width)))}
          style={styles.track}
          accessibilityLabel="Posição do áudio"
          accessibilityValue={{ min: 0, max: 100, now: Math.round(progress * 100) }}
        >
          <View style={styles.trackBar}>
            <View style={[styles.trackFill, { width: `${progress * 100}%` }]} />
          </View>
        </Pressable>
        <Text style={styles.audioLabel}>{label}{m.media_size ? ` · ${fileSize(m.media_size)}` : ''}</Text>
      </View>
    </View>
  );
}

function AudioFailed({ m }) {
  const [busy, setBusy] = useState(false);
  return (
    <Pressable style={styles.audio} onPress={() => !busy && openOrWarn(m, setBusy)} accessibilityRole="button" accessibilityLabel="Abrir o áudio em outro app">
      <View style={[styles.play, { backgroundColor: colors.late }]}>
        {busy ? <ActivityIndicator color="#FFFFFF" size="small" /> : <Ionicons name="alert" size={20} color="#FFFFFF" />}
      </View>
      <View style={styles.audioBody}>
        <Text style={styles.fileName}>Não consegui tocar aqui</Text>
        <Text style={styles.fileMeta}>Tocar para abrir em outro app</Text>
      </View>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  file: { flexDirection: 'row', alignItems: 'center', gap: 10, backgroundColor: '#FFFFFF', borderRadius: 10, padding: 10, width: 250 },
  fileText: { flex: 1, gap: 2 },
  fileName: { fontSize: 14, fontWeight: '600', color: colors.text },
  fileMeta: { fontSize: 12, color: colors.muted },
  audio: { flexDirection: 'row', alignItems: 'center', gap: 10, width: 240, paddingVertical: 2 },
  play: { width: 38, height: 38, borderRadius: 19, backgroundColor: colors.primary, alignItems: 'center', justifyContent: 'center' },
  audioBody: { flex: 1, gap: 6 },
  track: { height: 18, justifyContent: 'center' },
  trackBar: { height: 4, borderRadius: 2, backgroundColor: colors.primaryLine, overflow: 'hidden' },
  trackFill: { height: 4, backgroundColor: colors.primary },
  audioLabel: { fontSize: 12, color: colors.muted },
});
