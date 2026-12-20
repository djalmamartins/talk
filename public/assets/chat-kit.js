// Connect Talk — peças da conversa iguais às do WhatsApp (1.13.0), usadas no Atendimento e nos Grupos:
//   - menu da mensagem (reações rápidas + Responder, Responder em particular, Encaminhar, Copiar, Editar, Apagar);
//   - gravador de áudio com onda ao vivo, tempo, lixeira, pausar e enviar;
//   - balão de áudio com foto, play, onda e duração;
//   - janela de encaminhar e o painel de emojis.
// Tudo com modais e menus do próprio Talk (nunca alert/confirm do navegador).
import { esc } from './esc.js';
export const mmss = (s) => `${Math.floor(s / 60)}:${String(Math.floor(s % 60)).padStart(2, '0')}`;

const ICON = {
  reply: '<path d="M10 9V5l-7 7 7 7v-4.1c5 0 8.5 1.6 11 5.1-1-5-4-10-11-11z"/>',
  private: '<circle cx="9" cy="7" r="3.2"/><path d="M3 20c0-3.3 2.7-6 6-6 1.2 0 2.3.3 3.2.9"/><path d="M16 13l-3 3 3 3M13 16h5a3 3 0 013 3"/>',
  forward: '<path d="M14 9V5l7 7-7 7v-4.1c-5 0-8.5 1.6-11 5.1 1-5 4-10 11-11z"/>',
  copy: '<rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V6a2 2 0 00-2-2H6a2 2 0 00-2 2v8a2 2 0 002 2h2"/>',
  edit: '<path d="M4 20h4L19 9l-4-4L4 16v4z"/><path d="M13.5 6.5l4 4"/>',
  star: '<path d="M12 3.5l2.6 5.3 5.9.9-4.3 4.1 1 5.8-5.2-2.7-5.2 2.7 1-5.8-4.3-4.1 5.9-.9z"/>',
  delete: '<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v6M14 11v6"/>',
  more: '<circle cx="12" cy="12" r="9"/><path d="M8 12h.01M12 12h.01M16 12h.01"/>',
  trash: '<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v6M14 11v6"/>',
  pause: '<rect x="7" y="5" width="3.5" height="14" rx="1" fill="currentColor" stroke="none"/><rect x="13.5" y="5" width="3.5" height="14" rx="1" fill="currentColor" stroke="none"/>',
  mic: '<rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5 11a7 7 0 0014 0M12 18v3"/>',
  play: '<path d="M7 4.5v15l13-7.5z" fill="currentColor" stroke="none"/>',
  send: '<path d="M3 20l18-8L3 4l2.5 8L3 20z" fill="currentColor" stroke="none"/>',
  smile: '<circle cx="12" cy="12" r="9"/><path d="M8 14s1.5 2 4 2 4-2 4-2"/><path d="M9 9.5h.01M15 9.5h.01"/>',
};
export const icon = (name) => `<svg viewBox="0 0 24 24" aria-hidden="true" class="ck-ico">${ICON[name] || ''}</svg>`;

// ------------------------------------------------------------ tiques de envio, entrega e leitura (1.25.0)
// Como no WhatsApp: relógio enquanto envia, ✓ cinza enviada, ✓✓ cinza entregue no celular do cliente, ✓✓ azul lida.
const ACK = {
  pending: ['Enviando', '<svg viewBox="0 0 16 16" class="ck-tick"><circle cx="8" cy="8" r="5.6" fill="none" stroke="currentColor" stroke-width="1.4"/><path d="M8 5v3.2l2 1.3" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round"/></svg>'],
  sent: ['Enviada', '<svg viewBox="0 0 16 11" class="ck-tick"><path d="M1.5 5.8l3.3 3.2L11.3 1.6" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>'],
  delivered: ['Entregue', '<svg viewBox="0 0 18 11" class="ck-tick ck-tick2"><path d="M1 5.8l3.3 3.2L10.8 1.6M7.6 8.6l.5.4L14.6 1.6" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>'],
  failed: ['Não enviada', '<svg viewBox="0 0 16 16" class="ck-tick"><circle cx="8" cy="8" r="6.5" fill="currentColor"/><path d="M8 4.5v4.2M8 11.2v.1" stroke="#fff" stroke-width="1.8" stroke-linecap="round"/></svg>'],
};
ACK.read = ['Lida', ACK.delivered[1]];
/** HTML do tique de uma mensagem enviada (ack = pending | sent | delivered | read | failed). */
export function ackHtml(ack) {
  const a = ACK[ack];
  if (!a) return '';
  return `<span class="ck-ack ack-${ack}" title="${a[0]}" aria-label="${a[0]}" role="img">${a[1]}${ack === 'failed' ? ' não enviada' : ''}</span>`;
}

// ------------------------------------------------------------ emojis
export const EMOJIS = {
  'Mais usados': '😊 🙂 😉 😄 😁 😅 😂 🥰 😍 🙏 👍 👏 🙌 💪 👋 🤝 ✅ ✔️ ❤️ 💚 💙 ⭐ 🎉 ✨',
  'Rostos': '😀 😃 😆 🤗 🤩 😎 🤔 🫡 😌 😇 🥲 😢 😭 😔 😕 🙁 😮 😯 😬 😴 🤒 🤧 😷 🙃',
  'Gestos': '👌 ✌️ 🤞 👊 ✋ 🖐️ 👆 👇 👉 👈 🫶 🙋 🤷 🙆 🙅 💁',
  'Condomínio': '🏢 🏠 🔑 🚪 🛗 🚗 🅿️ 📦 📬 🔧 🔨 🧰 🪛 💡 🔌 💧 🚿 🚰 🔥 🧯 🧹 🗑️ 🌳 🐶',
  'Atendimento': '📞 📱 💬 📧 📄 📋 📎 🧾 💰 💳 🏦 📅 ⏰ ⏳ 📍 ⚠️ ❗ ❓ 🚫 ⛔ 🆗 🆕 ☑️ ➡️',
};
export const emojiGrid = () => Object.entries(EMOJIS).map(([k, v]) => `<h5>${esc(k)}</h5><div>${v.split(' ').map((e) => `<button type="button" data-emoji="${e}" title="${e}">${e}</button>`).join('')}</div>`).join('');

export function insertAtCursor(ta, text) {
  const a = ta.selectionStart ?? ta.value.length; const b = ta.selectionEnd ?? a;
  ta.value = ta.value.slice(0, a) + text + ta.value.slice(b);
  ta.selectionStart = ta.selectionEnd = a + text.length;
  ta.dispatchEvent(new Event('input', { bubbles: true }));
}

/**
 * Painel de emojis ligado a um botão e a um campo (seletores, porque a conversa é redesenhada a cada atualização).
 * onOpen: chamado ao abrir (ex.: fechar as mensagens rápidas).
 */
export function bindEmojiPicker(btnSel, pickSel, fieldSel, onOpen) {
  const show = (open) => {
    const pick = document.querySelector(pickSel); const btn = document.querySelector(btnSel);
    if (!pick) return;
    if (open && !pick.innerHTML) pick.innerHTML = emojiGrid();
    pick.hidden = !open; btn?.setAttribute('aria-expanded', String(open));
    if (open) onOpen?.();
  };
  document.addEventListener('mousedown', (e) => {
    const pick = document.querySelector(pickSel);
    const em = e.target.closest?.(`${pickSel} [data-emoji]`);
    if (em) { e.preventDefault(); insertAtCursor(document.querySelector(fieldSel), em.dataset.emoji); document.querySelector(fieldSel).focus(); return; }
    if (e.target.closest?.(btnSel)) { e.preventDefault(); show(pick?.hidden); document.querySelector(fieldSel)?.focus(); return; }
    if (pick && !pick.hidden && !e.target.closest(pickSel)) show(false);
  });
  document.addEventListener('keydown', (e) => { const pick = document.querySelector(pickSel); if (e.key === 'Escape' && pick && !pick.hidden) show(false); });
  return show;
}

// ------------------------------------------------------------ menu da mensagem
export const QUICK_REACTIONS = ['👍', '❤️', '😂', '😮', '😢', '🙏'];
let menuEl = null;
export function closeMsgMenu() { menuEl?.remove(); menuEl = null; }
/**
 * Abre o menu da mensagem perto do balão.
 * @param {HTMLElement} anchor balão
 * @param {{react?:boolean, current?:string|null, items:Array<{id:string,label:string,icon:string,danger?:boolean}>, onPick:(id:string, emoji?:string)=>void}} o
 */
export function openMsgMenu(anchor, o) {
  closeMsgMenu();
  const m = document.createElement('div');
  m.className = 'ck-menu';
  m.setAttribute('role', 'menu');
  m.innerHTML = `${o.react ? `<div class="ck-react" role="group" aria-label="Reagir">${QUICK_REACTIONS.map((e) => `<button type="button" data-react="${e}" class="${o.current === e ? 'on' : ''}" title="${o.current === e ? 'Tirar a reação' : 'Reagir com ' + e}">${e}</button>`).join('')}<button type="button" class="ck-react-more" data-react-more aria-label="Outros emojis">+</button></div><div class="ck-react-all" hidden>${emojiGrid()}</div>` : ''}
    <ul>${o.items.map((it) => `<li><button type="button" role="menuitem" data-item="${it.id}" class="${it.danger ? 'danger' : ''}">${icon(it.icon)}<span>${esc(it.label)}</span></button></li>`).join('')}</ul>`;
  document.body.append(m);
  menuEl = m;
  const r = anchor.getBoundingClientRect();
  const w = m.offsetWidth; const h = m.offsetHeight;
  const left = Math.max(8, Math.min(window.innerWidth - w - 8, anchor.classList.contains('out') ? r.right - w : r.left));
  const below = r.bottom + 6 + h < window.innerHeight;
  m.style.left = `${left}px`;
  m.style.top = `${below ? r.bottom + 6 : Math.max(8, r.top - h - 6)}px`;
  m.addEventListener('click', (e) => {
    const re = e.target.closest('[data-react]');
    if (re) { closeMsgMenu(); o.onPick('react', re.dataset.react === o.current ? '' : re.dataset.react); return; }
    if (e.target.closest('[data-react-more]')) { m.querySelector('.ck-react-all').hidden = false; return; }
    const any = e.target.closest('.ck-react-all [data-emoji]');
    if (any) { closeMsgMenu(); o.onPick('react', any.dataset.emoji); return; }
    const it = e.target.closest('[data-item]');
    if (it) { closeMsgMenu(); o.onPick(it.dataset.item); }
  });
  (m.querySelector('[data-item]') || m.querySelector('button'))?.focus({ preventScroll: true });
}
document.addEventListener('mousedown', (e) => { if (menuEl && !e.target.closest('.ck-menu')) closeMsgMenu(); });
document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeMsgMenu(); });
window.addEventListener('resize', closeMsgMenu);
document.addEventListener('scroll', closeMsgMenu, true);

/** Botão que abre o menu (aparece ao passar o mouse; no celular e no tablet fica sempre visível). */
export const menuButton = () => `<button type="button" class="ck-more" data-msg-menu aria-label="Mais opções da mensagem" title="Opções">${'<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 10l5 5 5-5"/></svg>'}</button>`;

/** Reações embaixo do balão: {emoji: quantas} e a nossa. */
export function reactionsHtml(counts, ours) {
  const all = { ...(counts || {}) };
  if (ours) all[ours] = (all[ours] || 0) + 1;
  const keys = Object.keys(all);
  if (!keys.length) return '';
  const total = keys.reduce((a, k) => a + all[k], 0);
  return `<span class="ck-reactions" title="${esc(keys.map((k) => `${k} ${all[k]}`).join('  '))}${ours ? ' · a Connect reagiu com ' + ours : ''}">${keys.slice(0, 4).join('')}${total > 1 ? `<small>${total}</small>` : ''}</span>`;
}

/** Copia para a área de transferência (com reserva para navegador antigo ou http). */
export async function copyText(text) {
  try { await navigator.clipboard.writeText(text); return true; } catch { /* sem permissão: reserva abaixo */ }
  const ta = document.createElement('textarea'); ta.value = text; ta.style.position = 'fixed'; ta.style.opacity = '0';
  document.body.append(ta); ta.select();
  let ok = false; try { ok = document.execCommand('copy'); } catch { ok = false; }
  ta.remove();
  return ok;
}

let toastTimer;
/** Aviso curto no rodapé ("Copiado"), sem botão. */
export function flash(text) {
  let el = document.querySelector('.ck-flash');
  if (!el) { el = document.createElement('div'); el.className = 'ck-flash'; el.setAttribute('role', 'status'); document.body.append(el); }
  el.textContent = text; el.classList.add('on');
  clearTimeout(toastTimer); toastTimer = setTimeout(() => el.classList.remove('on'), 1800);
}

// ------------------------------------------------------------ encaminhar
/**
 * Janela de encaminhar: conversas que a pessoa pode responder e grupos, até 5. Devolve [{kind, id}] ou null.
 * @param {(path:string)=>Promise<any>} api
 * @param {(kind:string,id:number,at:string|null,name:string)=>string} avatarFor
 */
export function forwardDialog(api, avatarFor, preview) {
  const d = document.createElement('dialog');
  d.className = 'tk-modal ck-fw';
  d.setAttribute('aria-label', 'Encaminhar mensagem');
  d.innerHTML = `<form method="dialog">
    <h3>Encaminhar mensagem</h3>
    ${preview ? `<p class="ck-fw-prev">${esc(preview)}</p>` : ''}
    <input type="search" class="ck-fw-q" placeholder="Buscar conversa ou grupo" aria-label="Buscar conversa ou grupo">
    <div class="ck-fw-list" role="group" aria-label="Para quem encaminhar"><p class="meta">Carregando…</p></div>
    <p class="meta ck-fw-hint">Até 5 por vez. Conversas: só as que você pode responder agora.</p>
    <menu><button value="cancel" formnovalidate>Cancelar</button><button value="ok" class="primary" disabled>Encaminhar</button></menu>
  </form>`;
  document.body.append(d);
  const chosen = new Map();
  const ok = d.querySelector('button.primary');
  const paint = (r) => {
    const row = (kind, x, sub) => `<label class="ck-fw-row">${avatarFor(kind, x.contact_id ?? x.id, x.photo_at, x.name)}<span><b>${esc(x.name)}</b><small>${esc(sub)}</small></span>
      <input type="checkbox" data-k="${kind}:${x.id}" ${chosen.has(`${kind}:${x.id}`) ? 'checked' : ''}></label>`;
    const conv = r.conversations.map((c) => row('conversa', c, `${c.protocol} · ${c.status === 'pending' ? 'na fila' : 'em atendimento'}`)).join('');
    const grp = r.groups.map((g) => row('grupo', g, 'Grupo')).join('');
    d.querySelector('.ck-fw-list').innerHTML = (conv ? `<h5>Conversas</h5>${conv}` : '') + (grp ? `<h5>Grupos</h5>${grp}` : '') || '<p class="meta">Nada encontrado.</p>';
  };
  let t;
  const load = (q = '') => api(`/api/forward-targets?q=${encodeURIComponent(q)}`).then(paint).catch((err) => { d.querySelector('.ck-fw-list').innerHTML = `<p class="meta">${esc(err.message)}</p>`; });
  d.querySelector('.ck-fw-q').addEventListener('input', (e) => { clearTimeout(t); t = setTimeout(() => load(e.target.value.trim()), 250); });
  d.querySelector('.ck-fw-q').addEventListener('keydown', (e) => { if (e.key === 'Enter') e.preventDefault(); });
  d.addEventListener('change', (e) => {
    const k = e.target.dataset?.k; if (!k) return;
    if (e.target.checked) {
      if (chosen.size >= 5) { e.target.checked = false; return; }
      chosen.set(k, true);
    } else chosen.delete(k);
    ok.disabled = chosen.size === 0;
    ok.textContent = chosen.size > 1 ? `Encaminhar para ${chosen.size}` : 'Encaminhar';
  });
  load();
  return new Promise((resolve) => {
    d.addEventListener('close', () => {
      const res = d.returnValue === 'ok' && chosen.size ? [...chosen.keys()].map((k) => { const [kind, id] = k.split(':'); return { kind, id: Number(id) }; }) : null;
      d.remove(); resolve(res);
    }, { once: true });
    d.showModal();
    d.querySelector('.ck-fw-q').focus();
  });
}

// ------------------------------------------------------------ gravador (onda ao vivo, tempo, lixeira, pausar, enviar)
const REC_MAX_S = 10 * 60;
const recMime = () => ['audio/ogg;codecs=opus', 'audio/webm;codecs=opus', 'audio/mp4', 'audio/webm'].find((t) => window.MediaRecorder?.isTypeSupported?.(t)) || '';
export const recExt = (m) => (m.includes('ogg') ? 'ogg' : m.includes('mp4') ? 'm4a' : 'webm');

/**
 * Gravador de nota de voz. bar: onde desenhar; onSend(blob, mime) manda; onChange(on) avisa a tela (esconder o campo).
 * aviso: modal de erro do Talk.
 */
export class VoiceRecorder {
  constructor({ barSel, onSend, onChange, aviso }) {
    Object.assign(this, { barSel, onSend, onChange, aviso });
    this.on = false; this.sending = false;
  }

  /** Lugar do desenho (a conversa é redesenhada a cada atualização, então procura de novo). */
  get bar() { return document.querySelector(this.barSel); }

  /** Depois de redesenhar a conversa: desenha de novo no lugar novo. */
  attach() { if (this.on) { this.onChange?.(true); this.paint(); } }

  async start() {
    if (this.on) return;
    if (!window.isSecureContext) return this.aviso('Para gravar áudio, abra o Talk pelo endereço com https://. O navegador só libera o microfone em conexão segura.', { titulo: 'Microfone indisponível', erro: true });
    if (!navigator.mediaDevices?.getUserMedia || !window.MediaRecorder) return this.aviso('Este navegador não grava áudio. Use o Chrome, o Edge, o Firefox ou o Safari atualizados.', { titulo: 'Microfone indisponível', erro: true });
    let stream;
    try {
      stream = await navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true } });
    } catch (err) {
      const msg = err?.name === 'NotFoundError' ? 'Nenhum microfone encontrado neste aparelho.'
        : err?.name === 'NotAllowedError' ? 'O navegador não deixou usar o microfone. Libere o microfone para este site (no cadeado ao lado do endereço) e tente de novo.'
          : 'Não consegui abrir o microfone. Feche outros programas que estejam usando o microfone e tente de novo.';
      return this.aviso(msg, { titulo: 'Microfone', erro: true });
    }
    const mime = recMime();
    let recorder;
    try { recorder = new MediaRecorder(stream, mime ? { mimeType: mime, audioBitsPerSecond: 64000 } : undefined); } catch {
      stream.getTracks().forEach((t) => t.stop());
      return this.aviso('Este navegador não conseguiu gravar áudio.', { erro: true });
    }
    Object.assign(this, { on: true, sending: false, recorder, stream, chunks: [], mime: recorder.mimeType || mime || 'audio/webm', levels: [], elapsed: 0, since: Date.now(), preview: null });
    this.done = new Promise((resolve) => {
      recorder.ondataavailable = (e) => { if (e.data?.size) this.chunks.push(e.data); };
      recorder.onstop = () => { this.stream?.getTracks().forEach((t) => t.stop()); resolve(this.chunks.length ? new Blob(this.chunks, { type: this.mime }) : null); };
    });
    // onda ao vivo: nível do microfone a cada ~80 ms
    try {
      const Ctx = window.AudioContext || window.webkitAudioContext;
      this.ctx = new Ctx();
      const src = this.ctx.createMediaStreamSource(stream);
      this.analyser = this.ctx.createAnalyser(); this.analyser.fftSize = 512;
      src.connect(this.analyser);
      this.buf = new Uint8Array(this.analyser.fftSize);
    } catch { this.analyser = null; }
    recorder.start(1000);
    this.tick = setInterval(() => this.sample(), 80);
    this.onChange?.(true);
    this.paint();
  }

  get seconds() { return this.elapsed + (this.recorder?.state === 'recording' ? (Date.now() - this.since) / 1000 : 0); }

  sample() {
    if (!this.on) return;
    if (this.recorder.state === 'recording') {
      let level = 0.08;
      if (this.analyser) {
        this.analyser.getByteTimeDomainData(this.buf);
        let sum = 0; for (const v of this.buf) { const x = (v - 128) / 128; sum += x * x; }
        level = Math.min(1, Math.sqrt(sum / this.buf.length) * 4);
      }
      this.levels.push(level);
      if (this.levels.length > 400) this.levels.shift();
      if (this.seconds >= REC_MAX_S) { this.pause(); this.aviso('O áudio chegou a 10 minutos: a gravação parou. Envie ou descarte.', { titulo: 'Áudio' }); }
    }
    const t = this.bar?.querySelector('.vr-time'); if (t) t.textContent = mmss(this.seconds);
    this.drawWave();
  }

  drawWave() {
    const c = this.bar?.querySelector('.vr-wave'); if (!c) return;
    const dpr = window.devicePixelRatio || 1; const w = c.clientWidth; const h = c.clientHeight;
    if (c.width !== w * dpr) { c.width = w * dpr; c.height = h * dpr; }
    const g = c.getContext('2d'); g.setTransform(dpr, 0, 0, dpr, 0, 0); g.clearRect(0, 0, w, h);
    const step = 4; const n = Math.floor(w / step); const lv = this.levels.slice(-n);
    g.fillStyle = getComputedStyle(c).color || '#555';
    lv.forEach((v, i) => { const bh = Math.max(2, v * (h - 2)); g.fillRect(w - (lv.length - i) * step, (h - bh) / 2, 2, bh); });
  }

  pause() {
    if (this.recorder?.state !== 'recording') return;
    this.elapsed += (Date.now() - this.since) / 1000;
    this.recorder.pause();
    try { this.recorder.requestData(); } catch { /* alguns navegadores não deixam */ }
    this.paint();
  }

  resume() {
    if (this.recorder?.state !== 'paused') return;
    this.stopPreview();
    this.since = Date.now(); this.recorder.resume(); this.paint();
  }

  /** Pausado: ouvir o que gravou até agora. */
  togglePreview() {
    if (this.preview && !this.preview.paused) { this.stopPreview(); return; }
    const blob = new Blob(this.chunks, { type: this.mime });
    if (!blob.size) return;
    this.stopPreview();
    this.previewUrl = URL.createObjectURL(blob);
    this.preview = new Audio(this.previewUrl);
    this.preview.onended = () => this.paint();
    this.preview.play().catch(() => {});
    this.paint();
  }

  stopPreview() {
    if (this.preview) { this.preview.pause(); this.preview = null; }
    if (this.previewUrl) { URL.revokeObjectURL(this.previewUrl); this.previewUrl = null; }
  }

  cleanup() {
    clearInterval(this.tick);
    this.stopPreview();
    this.stream?.getTracks().forEach((t) => t.stop());
    try { this.ctx?.close(); } catch { /* já fechou */ }
    Object.assign(this, { on: false, sending: false, recorder: null, stream: null, chunks: [], ctx: null, analyser: null });
    this.onChange?.(false);
    this.paint();
  }

  cancel() {
    if (!this.on) return;
    if (this.recorder && this.recorder.state !== 'inactive') { this.recorder.onstop = null; try { this.recorder.stop(); } catch { /* já parou */ } }
    this.cleanup();
  }

  async send() {
    if (!this.on || this.sending) return;
    this.sending = true; this.paint();
    if (this.recorder.state !== 'inactive') this.recorder.stop();
    const blob = await this.done;
    if (!blob || blob.size < 500) { this.cleanup(); return this.aviso('O áudio ficou vazio. Grave de novo.', { erro: true }); }
    if (blob.size > 16 * 1024 * 1024) { this.cleanup(); return this.aviso('Áudio maior que 16 MB. Grave um áudio mais curto.', { erro: true }); }
    const mime = this.mime;
    try { await this.onSend(blob, mime); this.cleanup(); } catch (err) {
      // não perde o áudio: mostra o erro e deixa tentar de novo
      this.sending = false;
      this.done = Promise.resolve(blob);
      this.paint();
      this.aviso(err.message || 'Não consegui enviar o áudio.', { erro: true });
    }
  }

  paint() {
    const bar = this.bar; if (!bar) return;
    bar.hidden = !this.on;
    if (!this.on) { bar.innerHTML = ''; return; }
    const paused = this.recorder?.state !== 'recording';
    const playing = this.preview && !this.preview.paused;
    bar.innerHTML = `<button type="button" class="vr-btn vr-trash" data-vr="cancel" title="Descartar o áudio" aria-label="Descartar o áudio" ${this.sending ? 'disabled' : ''}>${icon('trash')}</button>
      <div class="vr-pill${paused ? ' is-paused' : ''}">
        ${paused && !this.sending ? `<button type="button" class="vr-btn vr-listen" data-vr="listen" aria-label="${playing ? 'Parar' : 'Ouvir o que gravou'}" title="${playing ? 'Parar' : 'Ouvir'}">${playing ? icon('pause') : icon('play')}</button>` : '<span class="vr-dot" aria-hidden="true"></span>'}
        <b class="vr-time" aria-live="off">${mmss(this.seconds)}</b>
        <canvas class="vr-wave" aria-hidden="true"></canvas>
      </div>
      ${this.sending ? '<span class="vr-sending">Enviando…</span>' : paused
    ? `<button type="button" class="vr-btn vr-resume" data-vr="resume" title="Continuar gravando" aria-label="Continuar gravando">${icon('mic')}</button>`
    : `<button type="button" class="vr-btn vr-pause" data-vr="pause" title="Pausar" aria-label="Pausar">${icon('pause')}</button>`}
      <button type="button" class="vr-btn vr-send" data-vr="send" title="Enviar o áudio (Enter)" aria-label="Enviar o áudio" ${this.sending ? 'disabled' : ''}>${icon('send')}</button>`;
    this.drawWave();
  }

  /** Cliques nos botões do gravador (ligar uma vez por tela). */
  handle(e) {
    const b = e.target.closest?.('[data-vr]'); if (!b || !this.bar?.contains(b)) return false;
    ({ cancel: () => this.cancel(), pause: () => this.pause(), resume: () => this.resume(), send: () => this.send(), listen: () => this.togglePreview() })[b.dataset.vr]?.();
    return true;
  }
}

// ------------------------------------------------------------ balão de áudio (foto, play, onda e duração)
const BARS = 36;
const waves = new Map(); // url -> {peaks, duration}
const seeded = (url) => { let h = 0; for (const ch of url) h = (h * 31 + ch.charCodeAt(0)) | 0; return Array.from({ length: BARS }, (_, i) => { h = (h * 1103515245 + 12345) | 0; return 0.25 + (((h >>> 8) % 1000) / 1000) * 0.6 * (0.6 + 0.4 * Math.sin(i / 3)); }); };
const playable = (mime) => !!document.createElement('audio').canPlayType(mime || 'audio/ogg');

/** HTML do balão. url: /media/…; avatar: HTML do avatar (foto ou iniciais). */
export function voiceBubble(url, mime, avatar) {
  const w = waves.get(url);
  const peaks = w?.peaks || seeded(url);
  return `<div class="vb" data-src="${esc(url)}" data-mime="${esc(mime || '')}">
    <span class="vb-av">${avatar}<i class="vb-mic">${icon('mic')}</i></span>
    <button type="button" class="vb-play" aria-label="Ouvir o áudio">${icon('play')}</button>
    <div class="vb-main"><div class="vb-track" role="slider" aria-label="Posição do áudio" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" tabindex="0">
      ${peaks.map((p) => `<i style="--h:${Math.round(p * 100)}%"></i>`).join('')}<span class="vb-knob"></span></div>
      <small class="vb-time">${w?.duration ? mmss(w.duration) : '…'}</small></div>
  </div>`;
}

let player = null; let playerEl = null;
function srcFor(el) { const u = el.dataset.src; return playable(el.dataset.mime) ? u : `${u}${u.includes('?') ? '&' : '?'}como=m4a`; }
function paintProgress(el, cur, dur) {
  const pct = dur ? Math.min(100, (cur / dur) * 100) : 0;
  const bars = el.querySelectorAll('.vb-track i');
  const lit = Math.round((pct / 100) * bars.length);
  bars.forEach((b, i) => b.classList.toggle('on', i < lit));
  el.querySelector('.vb-knob').style.left = `${pct}%`;
  el.querySelector('.vb-track').setAttribute('aria-valuenow', String(Math.round(pct)));
  el.querySelector('.vb-time').textContent = mmss(cur > 0 ? cur : (dur || 0));
}
function stopPlayer() {
  if (!player) return;
  player.pause();
  if (playerEl?.isConnected) { playerEl.classList.remove('is-playing'); playerEl.querySelector('.vb-play').innerHTML = icon('play'); }
}
async function measure(el) {
  const url = el.dataset.src;
  if (waves.has(url)) return applyWave(el, waves.get(url));
  waves.set(url, null);
  try {
    const buf = await (await fetch(srcFor(el), { credentials: 'same-origin' })).arrayBuffer();
    const Ctx = window.OfflineAudioContext || window.webkitOfflineAudioContext;
    const audio = await new Ctx(1, 1, 44100).decodeAudioData(buf);
    const data = audio.getChannelData(0); const size = Math.floor(data.length / BARS) || 1;
    const peaks = Array.from({ length: BARS }, (_, i) => { let m = 0; for (let j = i * size; j < (i + 1) * size && j < data.length; j++) m = Math.max(m, Math.abs(data[j])); return m; });
    const max = Math.max(...peaks, 0.01);
    const w = { peaks: peaks.map((p) => Math.max(0.12, p / max)), duration: audio.duration };
    waves.set(url, w);
    document.querySelectorAll(`.vb[data-src="${CSS.escape(url)}"]`).forEach((x) => applyWave(x, w));
  } catch {
    // não decodificou (ex.: Ogg no Safari): fica a onda desenhada e a duração vem do próprio áudio
    const a = new Audio(); a.preload = 'metadata'; a.src = srcFor(el);
    a.onloadedmetadata = () => { if (Number.isFinite(a.duration)) { const w = { peaks: seeded(url), duration: a.duration }; waves.set(url, w); document.querySelectorAll(`.vb[data-src="${CSS.escape(url)}"]`).forEach((x) => applyWave(x, w)); } };
  }
}
function applyWave(el, w) {
  if (!w) return;
  el.querySelectorAll('.vb-track i').forEach((b, i) => b.style.setProperty('--h', `${Math.round((w.peaks[i] ?? 0.3) * 100)}%`));
  if (!el.classList.contains('is-playing')) el.querySelector('.vb-time').textContent = mmss(w.duration || 0);
}
const seen = 'IntersectionObserver' in window ? new IntersectionObserver((es) => es.forEach((e) => { if (e.isIntersecting) { seen.unobserve(e.target); measure(e.target); } }), { rootMargin: '200px' }) : null;
/** Depois de desenhar a conversa: mede a onda e a duração dos áudios que aparecem. */
export function wireVoice(root) {
  root.querySelectorAll('.vb').forEach((el) => {
    if (player && playerEl && el.dataset.src === playerEl.dataset.src && !player.paused) { playerEl = el; el.classList.add('is-playing'); el.querySelector('.vb-play').innerHTML = icon('pause'); }
    if (seen) seen.observe(el); else measure(el);
  });
}
document.addEventListener('click', (e) => {
  const btn = e.target.closest?.('.vb-play'); const track = e.target.closest?.('.vb-track');
  const el = (btn || track)?.closest('.vb'); if (!el) return;
  e.preventDefault();
  const same = playerEl && playerEl.dataset.src === el.dataset.src;
  if (track) {
    const r = track.getBoundingClientRect(); const pct = Math.min(1, Math.max(0, (e.clientX - r.left) / r.width));
    if (same && player?.duration) { player.currentTime = pct * player.duration; return; }
    if (!btn) return;
  }
  if (same && player && !player.paused) { stopPlayer(); return; }
  stopPlayer();
  if (!same || !player) {
    player = new Audio(srcFor(el));
    player.addEventListener('timeupdate', () => { if (playerEl?.isConnected) paintProgress(playerEl, player.currentTime, player.duration || waves.get(playerEl.dataset.src)?.duration); });
    player.addEventListener('ended', () => { if (playerEl?.isConnected) { paintProgress(playerEl, 0, waves.get(playerEl.dataset.src)?.duration); } stopPlayer(); });
  }
  playerEl = el;
  el.classList.add('is-playing'); el.querySelector('.vb-play').innerHTML = icon('pause');
  player.play().catch(() => stopPlayer());
});

// ------------------------------------------------------------ barra de envio igual à do WhatsApp
// [+] [campo com o emoji dentro] [microfone verde que vira enviar quando há texto]. Enter envia, Shift+Enter quebra linha.
const PLUS = {
  file: ['Arquivo', '<path d="M3 7a2 2 0 012-2h4l2 2h8a2 2 0 012 2v8a2 2 0 01-2 2H5a2 2 0 01-2-2z" fill="currentColor" stroke="none"/>', '#1f7ae0'],
  media: ['Fotos e vídeos', '<rect x="3" y="4" width="18" height="16" rx="3" fill="currentColor" stroke="none"/><circle cx="9" cy="10" r="2" fill="#fff" stroke="none"/><path d="M5 18l5-5 3 3 3-3 3 3" stroke="#fff"/>', '#1d6fd6'],
  poll: ['Enquete', '<rect x="4" y="5" width="13" height="3" rx="1.5" fill="currentColor" stroke="none"/><rect x="4" y="10.5" width="16" height="3" rx="1.5" fill="currentColor" stroke="none"/><rect x="4" y="16" width="9" height="3" rx="1.5" fill="currentColor" stroke="none"/>', '#f2a51a'],
  contact: ['Contato', '<circle cx="12" cy="12" r="9" fill="currentColor" stroke="none"/><circle cx="12" cy="10" r="3" fill="#fff" stroke="none"/><path d="M6.8 17.5c1.2-2 3-3 5.2-3s4 1 5.2 3" stroke="#fff" fill="none"/>', '#e8553e'],
};
/**
 * HTML da barra. p: prefixo dos ids ('' no atendimento, 'gp-' nos grupos). Ids: {p}composer, {p}reply, {p}emoji-btn,
 * {p}emoji-pick, {p}rec-bar, {p}attach-chip, {p}attach-input, {p}media-input, {p}send-btn, {p}plus-menu, {p}replying.
 */
export function composerHtml({ p = '', placeholder = 'Digite uma mensagem', poll = false, extra = '' } = {}) {
  const items = ['file', 'media', ...(poll ? ['poll'] : []), 'contact'];
  return `<form class="composer ck-composer" id="${p}composer" autocomplete="off">
    <div class="ck-plus-wrap">
      <button type="button" class="ck-plus" id="${p}plus-btn" data-plus aria-label="Anexar" aria-haspopup="true" aria-expanded="false" title="Anexar"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg></button>
      <div class="ck-plus-menu" id="${p}plus-menu" role="menu" hidden>${items.map((k) => `<button type="button" role="menuitem" data-plus-item="${k}"><span class="ck-plus-ico" style="color:${PLUS[k][2]}"><svg viewBox="0 0 24 24" aria-hidden="true">${PLUS[k][1]}</svg></span>${PLUS[k][0]}</button>`).join('')}</div>
      <input type="file" id="${p}attach-input" hidden accept="application/pdf,.doc,.docx,.xls,.xlsx,.txt,.csv,audio/*,image/jpeg,image/png,image/webp,video/mp4,video/3gpp">
      <input type="file" id="${p}media-input" hidden accept="image/jpeg,image/png,image/webp,video/mp4,video/3gpp">
    </div>
    <div class="reply-wrap">
      <div id="${p}replying" class="ck-replying" hidden></div>
      <div id="${p}rec-bar" class="vr-bar" role="group" aria-label="Gravando áudio" hidden></div>
      <div id="${p}emoji-pick" class="emoji-pick" role="dialog" aria-label="Emojis" hidden></div>
      <div id="${p}attach-chip" class="attach-chip" hidden></div>
      ${extra}
      <div class="ck-field"><textarea id="${p}reply" rows="1" maxlength="4000" placeholder="${esc(placeholder)}" aria-label="Mensagem"></textarea>
        <button type="button" class="ck-emoji" id="${p}emoji-btn" title="Emojis" aria-label="Emojis" aria-expanded="false"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M8 14s1.5 2 4 2 4-2 4-2"/><path d="M9 9.5h.01M15 9.5h.01"/></svg></button></div>
    </div>
    <button type="submit" class="ck-send is-mic" id="${p}send-btn" aria-label="Gravar áudio" title="Gravar áudio">${icon('mic')}</button>
  </form>`;
}
/** Microfone quando o campo está vazio; enviar quando há texto ou arquivo. Também cresce o campo até 6 linhas. */
export function syncComposer(p = '', hasAttach = false) {
  const ta = document.getElementById(`${p}reply`); const btn = document.getElementById(`${p}send-btn`);
  if (!ta || !btn) return;
  // uma linha: altura fixa do CSS (o Safari soma uns pixels no scrollHeight e o rostinho saía do centro);
  // mais linhas: cresce até 6 e o rostinho desce junto com o texto, como no WhatsApp
  ta.style.height = '';
  const multi = ta.value.includes('\n') || ta.scrollHeight > ta.clientHeight + 4;
  ta.style.height = multi ? `${Math.min(ta.scrollHeight, 140)}px` : '';
  ta.closest('.ck-field')?.classList.toggle('multi', multi);
  const send = hasAttach || ta.value.trim() !== '';
  if (btn.classList.contains('is-mic') === !send) return;
  btn.classList.toggle('is-mic', !send);
  btn.innerHTML = icon(send ? 'send' : 'mic');
  btn.setAttribute('aria-label', send ? 'Enviar' : 'Gravar áudio'); btn.title = send ? 'Enviar (Enter)' : 'Gravar áudio';
}
/** Abre e fecha o menu do "+"; onItem(k) recebe file, media, poll ou contact. */
export function bindPlusMenu(p, onItem) {
  const close = () => { const m = document.getElementById(`${p}plus-menu`); if (m) m.hidden = true; document.getElementById(`${p}plus-btn`)?.setAttribute('aria-expanded', 'false'); };
  document.addEventListener('click', (e) => {
    const btn = e.target.closest?.(`#${CSS.escape(p)}plus-btn`);
    const menu = document.getElementById(`${p}plus-menu`);
    if (btn && menu) { menu.hidden = !menu.hidden; btn.setAttribute('aria-expanded', String(!menu.hidden)); if (!menu.hidden) menu.querySelector('button')?.focus(); return; }
    const it = e.target.closest?.(`#${CSS.escape(p)}plus-menu [data-plus-item]`);
    if (it) { close(); onItem(it.dataset.plusItem); return; }
    if (menu && !menu.hidden && !e.target.closest(`#${CSS.escape(p)}plus-menu`)) close();
  });
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape') close(); });
}

/** Janela "Contato": nome e telefone (busca nos contatos do Talk). Devolve {name, phone} ou null. */
export function contactDialog(api) {
  const d = document.createElement('dialog');
  d.className = 'tk-modal ck-ct';
  d.setAttribute('aria-label', 'Enviar contato');
  d.innerHTML = `<form method="dialog">
    <h3>Enviar contato</h3>
    <label>Buscar nos contatos do Talk<input type="search" class="ck-ct-q" placeholder="Nome ou telefone"></label>
    <ul class="ck-ct-list" role="listbox" aria-label="Contatos"></ul>
    <label>Nome<input class="ck-ct-name" maxlength="80" required></label>
    <label>Telefone com DDD<input class="ck-ct-phone" inputmode="tel" maxlength="20" required placeholder="(31) 99999-0000"></label>
    <menu><button value="cancel" formnovalidate>Cancelar</button><button value="ok" class="primary">Enviar contato</button></menu>
  </form>`;
  document.body.append(d);
  let t;
  d.querySelector('.ck-ct-q').addEventListener('input', (e) => {
    clearTimeout(t);
    const q = e.target.value.trim();
    t = setTimeout(async () => {
      if (q.length < 2) { d.querySelector('.ck-ct-list').innerHTML = ''; return; }
      try {
        const r = await api(`/api/contacts?q=${encodeURIComponent(q)}&per_page=6`);
        d.querySelector('.ck-ct-list').innerHTML = (r.items || []).slice(0, 6).map((c) => `<li><button type="button" data-n="${esc(c.name || '')}" data-p="${esc(c.phone)}"><b>${esc(c.name || 'Sem nome')}</b> <small>${esc(c.phone)}</small></button></li>`).join('');
      } catch { /* sem busca: digita à mão */ }
    }, 250);
  });
  d.querySelector('.ck-ct-q').addEventListener('keydown', (e) => { if (e.key === 'Enter') e.preventDefault(); });
  d.querySelector('.ck-ct-list').addEventListener('click', (e) => {
    const b = e.target.closest('[data-p]'); if (!b) return;
    d.querySelector('.ck-ct-name').value = b.dataset.n; d.querySelector('.ck-ct-phone').value = b.dataset.p;
    d.querySelector('.ck-ct-name').focus();
  });
  return new Promise((resolve) => {
    d.addEventListener('close', () => {
      const ok = d.returnValue === 'ok';
      const v = { name: d.querySelector('.ck-ct-name').value.trim(), phone: d.querySelector('.ck-ct-phone').value.trim() };
      d.remove(); resolve(ok ? v : null);
    }, { once: true });
    d.showModal(); d.querySelector('.ck-ct-q').focus();
  });
}

/**
 * Localização recebida (1.20.1), como no WhatsApp: cartão com o pino, o nome do lugar e o link do mapa.
 * O texto guardado é "lat,lng" e, na linha de baixo, nome e endereço (InboundMessage::locationBody).
 */
export function locationHtml(body) {
  const [first, ...rest] = String(body || '').split('\n');
  const [lat, lng] = first.split(',').map(Number);
  if (!Number.isFinite(lat) || !Number.isFinite(lng) || first.trim() === '') return `<span class="gp-type">📍 Localização</span>${body ? `<br>${esc(body)}` : ''}`;
  const href = `https://www.google.com/maps?q=${lat},${lng}`;
  return `<a class="ck-loc" href="${href}" target="_blank" rel="noopener noreferrer" title="Abrir no mapa"><span class="ck-loc-pin" aria-hidden="true">📍</span>`
    + `<span><b>${esc(rest.join(' ').trim() || 'Localização')}</b><small>${lat.toFixed(5)}, ${lng.toFixed(5)} · Abrir no mapa</small></span></a>`;
}

/** Figurinha: imagem webp sem legenda (o WhatsApp manda as fotos em JPEG). Aparece sem balão, como no celular. */
export const isSticker = (type, mime, body) => type === 'image' && mime === 'image/webp' && !body;

