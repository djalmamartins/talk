// Datas e textos curtos das listas, como no app de mensagens: "10:41", "Ontem", "domingo", "20/11/2026".
const DAYS = ['domingo', 'segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado'];

/** "2026-11-27 10:41:00" (horário do servidor) → Date local. */
export function parseDb(value) {
  if (!value) return null;
  const d = new Date(String(value).replace(' ', 'T'));
  return Number.isNaN(d.getTime()) ? null : d;
}

export function listTime(value, now = new Date()) {
  const d = parseDb(value);
  if (!d) return '';
  const day = (x) => new Date(x.getFullYear(), x.getMonth(), x.getDate()).getTime();
  const diff = Math.round((day(now) - day(d)) / 86400000);
  if (diff <= 0) return `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}`;
  if (diff === 1) return 'Ontem';
  if (diff < 7) return DAYS[d.getDay()];
  return `${String(d.getDate()).padStart(2, '0')}/${String(d.getMonth() + 1).padStart(2, '0')}/${d.getFullYear()}`;
}

export function clock(value) {
  const d = parseDb(value);
  return d ? `${String(d.getHours()).padStart(2, '0')}:${String(d.getMinutes()).padStart(2, '0')}` : '';
}

/** Espera na fila: "agora", "4 min", "1 h 05". */
export function waitLabel(seconds) {
  const s = Math.max(0, Number(seconds) || 0);
  if (s < 60) return 'agora';
  const m = Math.floor(s / 60);
  if (m < 60) return `${m} min`;
  return `${Math.floor(m / 60)} h ${String(m % 60).padStart(2, '0')}`;
}

export function initials(name, phone) {
  const n = String(name || '').trim();
  if (!n) return String(phone || '').slice(-2) || '?';
  const parts = n.split(/\s+/);
  return ((parts[0]?.[0] || '') + (parts.length > 1 ? parts[parts.length - 1][0] : '')).toUpperCase();
}

export function displayName(name, phone) {
  const n = String(name || '').trim();
  if (n) return n;
  const p = String(phone || '');
  return p ? `+${p}` : 'Cliente';
}

/** Tira a marcação do WhatsApp (*negrito*, _itálico_, ~riscado~) para a prévia da lista. */
export function plain(text) {
  return String(text || '').replace(/[*_~]([^*_~\n]+)[*_~]/g, '$1').replace(/\s+/g, ' ').trim();
}

/** Duração de áudio em m:ss (0:07, 1:32). */
export function duration(seconds) {
  const s = Math.max(0, Math.floor(Number(seconds) || 0));
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}

/** Tamanho do arquivo para o cartão (85 KB, 1,2 MB). */
export function fileSize(bytes) {
  const b = Number(bytes) || 0;
  if (b <= 0) return '';
  if (b < 1024 * 1024) return `${Math.max(1, Math.round(b / 1024))} KB`;
  return `${(b / 1024 / 1024).toFixed(1).replace('.', ',')} MB`;
}

// o iPhone não toca Ogg/Opus (áudio do WhatsApp), WebM nem AMR: o Talk entrega uma cópia em M4A (?como=m4a)
const IOS_NEEDS_M4A = ['audio/ogg', 'audio/webm', 'audio/amr'];

export function needsM4a(mime, os) {
  return os === 'ios' && IOS_NEEDS_M4A.includes(String(mime || '').toLowerCase());
}

/** Nome seguro para o arquivo no cache: id da mensagem + nome limpo (o visualizador mostra esse nome). */
export function cacheName(m) {
  const base = String(m.media_name || `arquivo-${m.id}`)
    .normalize('NFC')
    .replace(/[\u0000-\u001f\u007f/\\:*?"<>|]+/g, '_')
    .replace(/^\.+/, '')
    .slice(0, 100);
  return `${m.group ? 'g' : ''}${m.id}-${base || 'arquivo'}`;
}

/** Setores em que a pessoa pode começar conversa: todos para o supervisor; senão os dela (atendente ou gerente). */
export function mySectors(me) {
  const all = me?.sectors || [];
  if (me?.user?.supervisor) return all;
  const mine = new Set([...(me?.user?.agent_sectors || []), ...(me?.user?.manager_sectors || [])].map(Number));
  return all.filter((s) => mine.has(Number(s.id)));
}

/** Linha do ERP no contato: "Residencial Jardins · Bloco A 101" (vazio se não foi identificado). */
export function erpLine(snapshot) {
  let d = snapshot;
  if (typeof d === 'string') {
    try {
      d = JSON.parse(d);
    } catch {
      return '';
    }
  }
  if (!d || typeof d !== 'object') return '';
  return [d.condominio, d.unidade].filter(Boolean).join(' · ');
}

/** Telefone com DDD para digitar uma conversa nova: só números, de 10 a 13 dígitos. */
export function phoneDigits(text) {
  const d = String(text || '').replace(/\D+/g, '');
  return d.length >= 10 && d.length <= 13 ? d : null;
}

/** Localização que o WhatsApp manda ("lat,lng" e, na linha de baixo, o nome e o endereço). null se não for válida. */
export function locationParts(body) {
  const [first, ...rest] = String(body || '').split('\n');
  if (first.trim() === '') return null;
  const [lat, lng] = first.split(',').map(Number);
  if (!Number.isFinite(lat) || !Number.isFinite(lng)) return null;
  return {
    lat,
    lng,
    place: rest.join(' ').trim() || 'Localização',
    coords: `${lat.toFixed(5)}, ${lng.toFixed(5)}`,
    url: `https://www.google.com/maps?q=${lat},${lng}`,
  };
}

/** Figurinha: imagem webp sem legenda (o WhatsApp manda as fotos em JPEG). Aparece sem balão, como no celular. */
export const isSticker = (type, mime, body) => type === 'image' && mime === 'image/webp' && !body;

/**
 * Negrito do WhatsApp (*texto*) em pedaços para o <Text>: [{ text, bold }]. Só o negrito, que é o que a assinatura
 * (*Nome:*) e as respostas rápidas usam; o resto aparece como veio.
 */
export function waBold(text) {
  const out = [];
  const re = /(^|[\s(])\*([^*\n]+)\*(?=$|[\s.,;:!?)])/g;
  const s = String(text ?? '');
  let last = 0;
  let m;
  while ((m = re.exec(s))) {
    const start = m.index + m[1].length;
    if (start > last) out.push({ text: s.slice(last, start), bold: false });
    out.push({ text: m[2], bold: true });
    last = re.lastIndex;
  }
  if (last < s.length) out.push({ text: s.slice(last), bold: false });
  return out;
}

/** "@5531988887777" vira "@Nome" quando o número é de alguém conhecido no grupo (names: telefone => nome). */
export function mentionNames(text, names) {
  return String(text ?? '').replace(/@(\d{10,15})\b/g, (all, phone) => (names[phone] ? `@${names[phone]}` : all));
}

/** Prévia de uma mensagem citada: localização vira "📍 lugar". */
export function quotePreview(body) {
  const loc = locationParts(body);
  return loc ? `📍 ${loc.place}` : String(body ?? '');
}
