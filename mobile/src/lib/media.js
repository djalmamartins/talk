// Arquivos das conversas no celular: baixa com o token do aparelho para a pasta de cache do app (some ao Sair) e abre
// no visualizador do sistema (Quick Look no iPhone, app padrão no Android).
import { Platform } from 'react-native';
import { Directory, File, Paths } from 'expo-file-system';
import * as Sharing from 'expo-sharing';
import { session } from './api';
import { cacheName, needsM4a as needsM4aFor } from './format';

const needsM4a = (mime) => needsM4aFor(mime, Platform.OS);

function headers() {
  return { Authorization: `Bearer ${session().token}` };
}

// m.group: arquivo de grupo (/media/grupo/{id}); senão, da conversa (/media/{id})
const path = (m) => `${session().server}/media/${m.group ? 'grupo/' : ''}${m.id}`;

/** Endereço do áudio para o tocador (com a cópia M4A no iPhone quando precisa). */
export function audioSource(m) {
  return { uri: `${path(m)}${needsM4a(m.media_mime) ? '?como=m4a' : ''}`, headers: headers() };
}

function folder() {
  const dir = new Directory(Paths.cache, 'talk-media');
  dir.create({ intermediates: true, idempotent: true });
  return dir;
}

async function download(m) {
  const file = new File(folder(), cacheName(m));
  if (file.exists && file.size > 0) return file;
  try {
    return await File.downloadFileAsync(path(m), file, { headers: headers(), idempotent: true });
  } catch (e) {
    if (file.exists) file.delete();
    const status = /\b(401|403|404)\b/.exec(String(e?.message || ''))?.[1];
    throw new Error(
      status === '401' ? 'Entre de novo no app.' : status ? 'Arquivo indisponível ou sem acesso.' : 'Não consegui baixar o arquivo. Confira a conexão.'
    );
  }
}

/** Baixa e abre o arquivo; sem visualizador para o tipo, oferece "Abrir com…" (compartilhar). */
export async function openMedia(m) {
  const file = await download(m);
  const mimeType = m.media_mime || undefined;
  if (await File.canPreview(file, { mimeType }).catch(() => false)) {
    await File.preview(file, { title: m.media_name || undefined, mimeType });
    return;
  }
  if (await Sharing.isAvailableAsync()) {
    await Sharing.shareAsync(file.uri, { mimeType, dialogTitle: m.media_name || 'Abrir arquivo' });
    return;
  }
  throw new Error('Este celular não tem um app para abrir este arquivo.');
}

/** Apaga os arquivos baixados (ao Sair). */
export function clearMediaCache() {
  try {
    const dir = new Directory(Paths.cache, 'talk-media');
    if (dir.exists) dir.delete();
  } catch {
    // cache: o sistema também limpa sozinho
  }
}
