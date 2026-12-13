import { aviso, confirmar, perguntar } from './dialog.js';
import { avatar, photoUrl } from './avatar.js';
import { bindEmojiPicker, bindPlusMenu, closeMsgMenu, composerHtml, contactDialog, copyText, flash, forwardDialog, icon, menuButton, openMsgMenu, locationHtml, isSticker,
  reactionsHtml, recExt, syncComposer, voiceBubble, VoiceRecorder, wireVoice } from './chat-kit.js';
// Connect Talk — Grupos (1.12.0). Grupo nunca abre atendimento nem entra na fila: aqui a equipe acompanha,
// responde no grupo e vê em destaque (verde) quando alguém marca a Connect. Enquete só existe aqui.
const csrf = document.querySelector('meta[name=csrf]').content;
const $ = (s, el = document) => el.querySelector(s);
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const params = new URLSearchParams(location.search);
const state = { group: null, assemblies: [], q: '', marks: params.get('marcacoes') === '1', current: params.get('g') ? Number(params.get('g')) : null, replyTo: null, msgs: [], canSend: true };
const fmtPhone = (p) => { const m = String(p ?? '').match(/^55(\d{2})(\d{4,5})(\d{4})$/); return m ? `(${m[1]}) ${m[2]}-${m[3]}` : (p || ''); };
const time = (d) => (d ? new Date(d.replace(' ', 'T')) : null);
const hhmm = (d) => (d ? time(d).toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' }) : '');
const when = (d) => {
  if (!d) return '';
  const t = time(d); const today = new Date();
  return t.toDateString() === today.toDateString() ? hhmm(d) : t.toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit' });
};
// ícones de traço, iguais aos do resto do Talk (Djalma, 12/12: "lupa só em ícone")
const ICO = {
  search: '<circle cx="11" cy="11" r="6"/><path d="M20 20l-4.5-4.5"/>',
  more: '<circle cx="5" cy="12" r="1.2"/><circle cx="12" cy="12" r="1.2"/><circle cx="19" cy="12" r="1.2"/>',
  info: '<circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/>',
  invite: '<path d="M4 6h16v12H4z"/><path d="M4 7l8 6 8-6"/>',
  poll: '<path d="M6 20V10M12 20V4M18 20v-7"/>',
  media: '<rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="9" cy="10" r="1.6"/><path d="M21 16l-5-5-8 8"/>',
  condo: '<path d="M4 20V6l8-3v17M12 9h8v11M7 8h2M7 12h2M7 16h2M15 13h2M15 17h2M2 20h20"/>',
  close: '<path d="M6 6l12 12M18 6L6 18"/>',
};
const ico = (n) => `<svg class="ico" viewBox="0 0 24 24" aria-hidden="true">${ICO[n]}</svg>`;
const TYPE = { image: '📷 Foto', audio: '🎤 Áudio', video: '🎬 Vídeo', document: '📄 Arquivo', location: '📍 Localização', other: 'Mensagem' };

async function api(path, opts = {}) {
  const res = await fetch(path, { method: opts.method || 'GET', headers: { 'Content-Type': 'application/json', 'X-CSRF': csrf }, body: opts.body ? JSON.stringify(opts.body) : undefined });
  const data = await res.json().catch(() => ({}));
  if (res.status === 401) location.href = '/login';
  if (!res.ok) throw new Error(data.error || 'Erro');
  return data;
}

async function loadList() {
  const qs = new URLSearchParams({ q: state.q, marcacoes: state.marks ? '1' : '' });
  const r = await api(`/api/groups?${qs}`);
  $('#gp-items').innerHTML = r.items.map((g) => `
    <li><button type="button" data-id="${g.id}" class="gp-item${g.id === state.current ? ' sel' : ''}${g.mentions ? ' has-mention' : ''}">
      ${avatar((g.name || '?').trim().slice(0, 1).toUpperCase(), photoUrl('grupo', g.id, g.photo_at))}
      <span class="gp-item-main"><b>${esc(g.name)}</b><small>${esc(g.preview || '')}</small></span>
      <span class="gp-item-side"><time>${esc(when(g.last_message_at))}</time>
        ${g.mentions ? `<em class="gp-mark" title="Marcaram a Connect">@ ${g.mentions}</em>` : g.unread ? `<em class="gp-unread">${g.unread}</em>` : ''}</span>
    </button></li>`).join('')
    || `<li class="meta gp-none">${state.marks ? 'Nenhuma marcação sem resposta.' : 'Nenhum grupo ainda. Os grupos aparecem aqui quando alguém escreve neles.'}</li>`;
  const marks = r.items.reduce((a, g) => a + g.mentions, 0);
  const badge = $('#badge-groups'); if (badge && !state.q) { badge.dataset.live = '1'; badge.textContent = marks > 99 ? '99+' : (marks || ''); }
}

const ERP_ST = { pending: 'enviando ao ERP', synced: 'guardada no ERP', failed: 'não foi ao ERP', none: '' };
// enquete no jeito do WhatsApp (pedido do Djalma em 12/12/2026): opção, rostinhos de quem votou, total e barra
const initials = (n) => { const w = String(n || '?').replace(/[^\p{L}\p{N} ]/gu, '').trim().split(/\s+/); return ((w[0]?.[0] || '?') + (w.length > 1 ? w[w.length - 1][0] : '')).toUpperCase(); };
const hue = (n) => [...String(n || '')].reduce((a, c) => (a * 31 + c.codePointAt(0)) % 360, 7);
const faces = (list) => list.map((n) => `<span class="pl-face" style="--h:${hue(n)}" title="${esc(n)}">${esc(initials(n))}</span>`).join('');
function pollBody(p) {
  const total = Math.max(1, p.voters);
  return `<b class="pl-q">${esc(p.question)}</b>
    <small class="pl-hint">${p.multiple ? 'Selecione uma ou mais opções' : 'Selecione uma opção'}</small>
    <ul class="pl-opts">${p.tally.map((t) => `<li>
      <span class="pl-radio${p.multiple ? ' sq' : ''}" aria-hidden="true"></span>
      <span class="pl-name">${esc(t.option)}</span>
      <span class="pl-who">${faces(t.faces || [])}<b>${t.votes}</b></span>
      <i class="pl-bar" style="--w:${Math.round((t.votes / total) * 100)}%"></i></li>`).join('')}</ul>
    ${p.erp ? `<small class="gp-erp-tag st-${esc(p.erp.status)}" title="${esc(p.erp.error || '')}">ERP: ${esc(p.erp.assembly || '')}${p.erp.item ? ' · ' + esc(p.erp.item) : ''} · ${ERP_ST[p.erp.status] || ''}</small>` : ''}
    <button type="button" class="pl-show gp-result-btn" data-poll="${p.id}">Mostrar votos${p.voters ? ` (${p.voters})` : ''}</button>`;
}

const kb = (n) => (n > 1048576 ? `${(n / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(n / 1024))} KB`);
function mediaHtml(m) {
  const md = m.media;
  if (!md) return '';
  if (md.state === 'pending') return '<div class="media-off">⏳ Baixando arquivo…</div>';
  if (md.state === 'failed') return '<div class="media-off">⚠ Arquivo indisponível no WhatsApp. Veja no celular da Connect.</div>';
  const url = md.url;
  if (isSticker(m.type, md.mime, m.body)) return `<img class="media-sticker" src="${url}" alt="Figurinha" loading="lazy">`;
  if (m.type === 'image') return `<a href="${url}" target="_blank" rel="noopener"><img class="media-img" src="${url}" alt="${esc(md.name || 'imagem')}" loading="lazy"></a>`;
  if (m.type === 'video') return `<video class="media-video" controls preload="metadata" src="${url}"></video>`;
  if (m.type === 'audio') {
    const av = m.direction === 'in' ? avatar(initials(m.sender || '?'), memberPhoto(m)) : avatar(initials(m.sender || 'Connect'), memberPhoto(m));
    return voiceBubble(url, md.mime, av);
  }
  const ext = (md.name || '').split('.').pop().toUpperCase().slice(0, 4) || 'ARQ';
  return `<a class="media-doc" href="${url}" target="_blank" rel="noopener"><span>${esc(ext)}</span><b>${esc(md.name || 'arquivo')}</b><small>${md.size ? kb(md.size) : ''}</small></a>`;
}

// foto de quem escreveu no grupo (1.18.2); sem foto, as iniciais
const memberPhoto = (m) => (m.sender_photo ? photoUrl('membro', m.sender_photo.id, m.sender_photo.at) : '');
const bubbles = (items, unread = 0) => {
  // "Mensagens não lidas: N" antes da primeira das N mensagens recebidas que ainda não tinham sido vistas
  let cut = -1;
  if (unread > 0) { let n = 0; for (let i = items.length - 1; i >= 0; i--) { if (items[i].direction === 'in' && ++n === unread) { cut = i; break; } } }
  return items.map((m, i) => (i === cut ? `<div class="gp-unread-sep" role="separator"><span>Mensagens não lidas: ${unread}</span></div>` : '') + bubble(m, items[i - 1], items[i + 1])).join('');
};
const sameRun = (a, b) => !!a && !!b && a.direction === b.direction && a.direction !== 'system' && a.sender_key === b.sender_key && !b.mention;
function bubble(m, prev, next) {
  // como no WhatsApp: nome no primeiro balão da sequência, foto embaixo, ao lado do último
  const firstOfRun = !sameRun(prev, m);
  const lastOfRun = m.direction === 'in' && !sameRun(m, next);
  const media = mediaHtml(m);
  const isVoice = media.startsWith('<div class="vb"');
  const body = m.deleted ? `<span class="ck-deleted">🚫 ${m.direction === 'out' ? 'A Connect apagou esta mensagem' : 'Mensagem apagada'}</span>`
    : m.type === 'poll' && m.poll ? pollBody(m.poll) : m.type === 'text' || m.type === 'contact' || m.type === 'poll' ? mentionsHtml(esc(m.body || ''))
      : media ? `${media}${m.body && m.type !== 'document' && !isVoice ? `<div>${esc(m.body)}</div>` : ''}`
        : m.type === 'location' ? locationHtml(m.body)
        : `<span class="gp-type">${TYPE[m.type] || 'Mensagem'}</span>${m.body ? `<br>${esc(m.body)}` : ''}<small class="meta gp-phone-only">Veja no celular da Connect.</small>`;
  const who = m.direction === 'in'
    ? `<b class="gp-who" style="--h:${hue(m.sender_key || m.sender)}">${esc(m.sender || 'Participante')}${m.sender_phone && m.sender !== m.sender_phone ? ` <small>${esc(fmtPhone(m.sender_phone))}</small>` : ''}</b>` : `<b class="gp-who">${esc(m.sender || 'Connect')}</b>`;
  const quote = m.reply_to ? `<blockquote class="gp-quote ck-quote" data-goto="${m.reply_to.id}"><b>${esc(m.reply_to.sender || 'Connect')}</b>${m.reply_to.body === null ? '<i>Mensagem apagada</i>' : esc((m.reply_to.body || '').slice(0, 140))}</blockquote>` : '';
  const flag = m.mention ? `<span class="gp-flag${m.handled ? ' done' : ''}">${m.handled ? 'Marcou a Connect · respondido' : 'Marcou a Connect'}</span>` : '';
  const st = m.direction === 'out' ? (m.status === 'failed' ? ` · <span class="gp-fail" title="${esc(m.error || '')}">não enviada</span>` : m.status === 'sending' ? ' · enviando' : '') : '';
  const compact = !m.deleted && (m.type === 'text' || m.type === 'contact') && !m.reply_to && !m.forwarded && (m.body || '').length < 400;
  return `<div class="msg ${m.direction}${firstOfRun ? '' : ' cont'}${compact ? ' compact' : ''}${m.mention ? ' gp-mention' : ''}${m.mention && !m.handled ? ' open' : ''}${media ? ' has-media' : ''}${isVoice ? ' is-voice' : ''}${media.startsWith('<img class="media-sticker') ? ' is-sticker' : ''}${m.deleted ? ' is-deleted' : ''}" data-id="${m.id}">
    ${lastOfRun ? `<span class="gp-av">${avatar(initials(m.sender || '?'), memberPhoto(m))}</span>` : ''}${m.deleted ? '' : menuButton()}${flag}${firstOfRun ? who : ''}${m.forwarded ? '<span class="ck-fwd">↪ Encaminhada</span>' : ''}${quote}<div class="gp-body${m.type === 'poll' ? ' gp-poll-body' : ''}">${body}</div>
    <time>${m.edited ? '<span class="ck-edited">editada</span> ' : ''}${esc(hhmm(m.created_at))}${st}</time>${m.deleted ? '' : `<span class="gp-hover">
      <button type="button" data-hv="forward" title="Encaminhar" aria-label="Encaminhar">${icon('forward')}</button>
      ${state.canSend && (m.direction === 'in' || m.status === 'sent') ? `<button type="button" data-hv="react" title="Reagir" aria-label="Reagir">${icon('smile')}</button>` : ''}</span>`}${m.deleted ? '' : reactionsHtml(m.reactions, m.reaction_out)}
  </div>`;
}

// cabeçalho como no WhatsApp: embaixo do nome, os membros ("Connect, Ana, Bruno…"); antes de chegar, "Grupo"
const details = {};
function subtitle() {
  const d = details[state.current];
  if (!d?.members) return state.group?.condominium ? `Grupo · ${state.group.condominium.name}` : 'Grupo · toque para ver os dados';
  const names = d.members.map((m) => (m.me ? 'Você' : (m.name || fmtPhone(m.phone) || null))).filter(Boolean);
  return names.slice(0, 12).join(', ') + (names.length > 12 ? '…' : '');
}
async function loadDetails(id, force = false) {
  if (details[id] && !force) return details[id];
  details[id] = await api(`/api/groups/${id}/details`);
  if (state.current === id) { const el = $('#gp-sub'); if (el) el.textContent = subtitle(); }
  return details[id];
}

async function openGroup(id) {
  if (state.current !== id) { state.attach = null; }
  state.current = id; state.replyTo = null;
  history.replaceState(null, '', `/grupos?g=${id}${state.marks ? '&marcacoes=1' : ''}`);
  document.querySelectorAll('.gp-item').forEach((b) => b.classList.toggle('sel', Number(b.dataset.id) === id));
  $('#groups').classList.add('has-chat');
  const r = await api(`/api/groups/${id}/messages`);
  state.msgs = r.items; state.canSend = r.group.can_send; state.group = r.group; state.me = r.me || state.me;
  if (voice.on && state.voiceGroup !== id) voice.cancel();
  closeMsgMenu();
  const pending = r.items.filter((m) => m.mention && !m.handled).length;
  $('#gp-chat').innerHTML = `
    <header class="gp-head">
      <button type="button" class="link gp-back" aria-label="Voltar para a lista">‹</button>
      <button type="button" class="gp-who-btn" id="gp-info-open" title="Dados do grupo">
        ${avatar((r.group.name || '?').trim().slice(0, 1).toUpperCase(), photoUrl('grupo', r.group.id, r.group.photo_at))}
        <span><b>${esc(r.group.name)}</b><small class="meta gp-sub" id="gp-sub">${esc(subtitle())}</small></span>
      </button>
      <div class="gp-actions">
        ${pending ? `<button type="button" id="gp-handled" title="Dar as marcações por vistas sem responder">Já vi (${pending})</button>` : ''}
        <button type="button" class="gp-icon" id="gp-find" title="Pesquisar no grupo" aria-label="Pesquisar no grupo">${ico('search')}</button>
        <button type="button" class="gp-icon" id="gp-more" aria-haspopup="menu" aria-expanded="false" aria-label="Mais opções" title="Mais opções">${ico('more')}</button>
        <div class="gp-menu" id="gp-menu" role="menu" hidden>
          <button type="button" role="menuitem" data-act="info">${ico('info')}Dados do grupo</button>
          <button type="button" role="menuitem" data-act="find">${ico('search')}Pesquisar</button>
          ${state.canSend ? '<button type="button" role="menuitem" data-act="invite">' + ico('invite') + 'Enviar convite</button><button type="button" role="menuitem" data-act="poll">' + ico('poll') + 'Nova enquete</button>' : ''}
          <button type="button" role="menuitem" data-act="media">${ico('media')}Mídia, links e docs</button>
          ${r.group.erp_on ? `<hr><button type="button" role="menuitem" data-act="condo">${ico('condo')}${r.group.condominium ? 'Condomínio: ' + esc(r.group.condominium.name) : 'Escolher o condomínio'}</button>` : ''}
          <hr><button type="button" role="menuitem" data-act="close">${ico('close')}Fechar conversa</button>
        </div>
      </div>
    </header>
    <div class="gp-findbar" id="gp-findbar" hidden>
      <input type="search" id="gp-find-q" placeholder="Pesquisar mensagens neste grupo" aria-label="Pesquisar mensagens neste grupo">
      <button type="button" class="link" id="gp-find-close" aria-label="Fechar pesquisa">✕</button>
      <ul class="gp-found" id="gp-found" hidden></ul>
    </div>
    <div class="msgs gp-msgs" id="gp-msgs">${bubbles(r.items, r.group.unread_before || 0) || '<p class="meta" style="margin:auto">Sem mensagens ainda.</p>'}</div>
    ${state.canSend ? composerHtml({ p: 'gp-', placeholder: 'Digite uma mensagem', poll: true, extra: '<ul id="gp-mention-pick" class="quick-pick mention-pick" role="listbox" aria-label="Marcar alguém" hidden></ul>' }) : '<p class="meta gp-off">O número deste grupo está desativado ou não envia para grupos.</p>'}`;
  const box = $('#gp-msgs'); box.scrollTop = box.scrollHeight;
  wireVoice(box);
  if (voice.on) voice.attach();
  if (state.attach) pickAttach(state.attach, true);
  paintReplying();
  syncComposer('gp-', !!state.attach);
  loadList().catch(() => {});
  loadDetails(id).catch(() => {});
}

function setReply(id) { state.replyTo = state.msgs.some((x) => x.id === id) ? id : null; paintReplying(); $('#gp-reply')?.focus(); }
function paintReplying() {
  const el = $('#gp-replying'); if (!el) return;
  const m = state.msgs.find((x) => x.id === state.replyTo);
  if (!m) { state.replyTo = null; el.hidden = true; el.innerHTML = ''; return; }
  el.hidden = false;
  el.innerHTML = `<div><b>${esc(m.direction === 'out' ? 'Você' : (m.sender || 'Participante'))}</b><span>${esc((m.body || TYPE[m.type] || '').slice(0, 120))}</span></div><button type="button" id="gp-unreply" aria-label="Não responder a esta mensagem" title="Cancelar">✕</button>`;
}

async function send(e) {
  e.preventDefault();
  if (voice.on) { voice.send(); return; }
  const ta = $('#gp-reply'); const text = ta.value.trim();
  if (state.attach) { sendAttach(text); return; }
  if (!text) { state.voiceGroup = state.current; voice.start(); return; } // campo vazio: o botão é o microfone
  const btn = $('#gp-send-btn'); btn.disabled = true;
  try {
    const { text: out, mentions } = applyMentions(text);
    await api(`/api/groups/${state.current}/reply`, { method: 'POST', body: { text: out, reply_to: state.replyTo, mentions } });
    ta.value = ''; state.replyTo = null; mention.map = {}; await openGroup(state.current);
  } catch (err) { aviso(err.message, { erro: true }); await openGroup(state.current).catch(() => {}); }
  finally { if ($('#gp-send-btn')) $('#gp-send-btn').disabled = false; }
}

// ---- arquivo, foto e vídeo (o "+"), áudio gravado e contato
const MAX_FILE = 16 * 1024 * 1024;
function pickAttach(file, noFocus = false) {
  if (!file) return;
  if (file.size > MAX_FILE) { aviso('Arquivo maior que 16 MB.', { erro: true }); return; }
  state.attach = file;
  const chip = $('#gp-attach-chip'); if (!chip) return;
  chip.innerHTML = `📎 <b>${esc(file.name)}</b> <small>${kb(file.size)}</small> <button type="button" id="gp-attach-clear" title="Remover">✕</button>`;
  chip.hidden = false;
  $('#gp-reply').placeholder = file.type.startsWith('audio/') ? 'Áudio não leva legenda. Enter envia.' : 'Legenda (opcional). Enter envia o arquivo.';
  syncComposer('gp-', true);
  if (!noFocus) $('#gp-reply').focus();
}
function clearAttach() {
  state.attach = null;
  const chip = $('#gp-attach-chip'); if (chip) { chip.hidden = true; chip.innerHTML = ''; }
  ['#gp-attach-input', '#gp-media-input'].forEach((s2) => { if ($(s2)) $(s2).value = ''; });
  if ($('#gp-reply')) { $('#gp-reply').placeholder = 'Digite uma mensagem'; syncComposer('gp-', false); }
}
async function upload(fd, gid) {
  const res = await fetch(`/api/groups/${gid}/attach`, { method: 'POST', headers: { 'X-CSRF': csrf }, body: fd });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(data.error || (res.status === 413 ? 'Arquivo grande demais.' : 'Erro ao enviar o arquivo.'));
}
async function sendAttach(caption) {
  const fd = new FormData(); fd.append('file', state.attach); if (caption) fd.append('caption', caption);
  const btn = $('#gp-send-btn'); btn.disabled = true;
  try { await upload(fd, state.current); clearAttach(); $('#gp-reply').value = ''; await openGroup(state.current); }
  catch (err) { aviso(err.message, { erro: true }); btn.disabled = false; }
}
const voice = new VoiceRecorder({
  barSel: '#gp-rec-bar',
  aviso,
  onChange: (on) => { $('#gp-composer')?.classList.toggle('is-rec', on); if (on && state.attach) clearAttach(); },
  onSend: async (blob, mime) => {
    const gid = state.voiceGroup || state.current;
    const fd = new FormData(); fd.append('file', blob, `audio.${recExt(mime)}`); fd.append('voice', '1');
    await upload(fd, gid);
    if (state.current === gid) setTimeout(() => openGroup(gid).catch(() => {}), 0);
  },
});
document.addEventListener('click', (e) => { if (e.target.closest?.('#gp-rec-bar')) voice.handle(e); });
document.addEventListener('keydown', (e) => {
  if (!voice.on || !$('#gp-composer')) return;
  if (e.key === 'Escape') { e.preventDefault(); voice.cancel(); }
  else if (e.key === 'Enter' && !e.target.closest?.('button')) { e.preventDefault(); voice.send(); }
});
bindEmojiPicker('#gp-emoji-btn', '#gp-emoji-pick', '#gp-reply');
bindPlusMenu('gp-', async (k) => {
  if (k === 'file') $('#gp-attach-input')?.click();
  else if (k === 'media') $('#gp-media-input')?.click();
  else if (k === 'poll') openPoll();
  else if (k === 'contact') {
    const c = await contactDialog(api); if (!c) return;
    try { await api(`/api/groups/${state.current}/contact`, { method: 'POST', body: c }); await openGroup(state.current); }
    catch (err) { aviso(err.message, { erro: true }); }
  }
});
document.addEventListener('change', (e) => { if (e.target.id === 'gp-attach-input' || e.target.id === 'gp-media-input') pickAttach(e.target.files[0]); });
document.addEventListener('input', (e) => { if (e.target.id === 'gp-reply') syncComposer('gp-', !!state.attach); });
document.addEventListener('paste', (e) => {
  if (e.target.id !== 'gp-reply') return;
  const f = [...(e.clipboardData?.files || [])][0];
  if (f) { e.preventDefault(); pickAttach(f); }
});

// ---- @menção (1.21.0): "@" no campo abre a lista de membros; no envio vira "@telefone" e o WhatsApp mostra o nome
const mention = { map: {}, items: [], sel: 0 };
const mentionable = () => (details[state.current]?.members || []).filter((m) => !m.me && m.phone);
function mentionQuery() {
  const ta = $('#gp-reply'); if (!ta) return null;
  const m = ta.value.slice(0, ta.selectionStart).match(/(^|\s)@([^\s@]{0,30})$/);
  return m ? m[2] : null;
}
const fold = (t) => String(t || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
async function paintMention() {
  const ul = $('#gp-mention-pick'); if (!ul) return;
  const q = mentionQuery();
  if (q === null) { ul.hidden = true; return; }
  if (!details[state.current]) {
    ul.hidden = false; ul.innerHTML = '<li class="meta">Carregando membros…</li>';
    await loadDetails(state.current).catch(() => {});
    if (mentionQuery() === null) { ul.hidden = true; return; }
  }
  const f = fold(q); const digits = q.replace(/\D/g, '');
  mention.items = mentionable().filter((m) => !f || fold(m.name).includes(f) || (digits && m.phone.includes(digits))).slice(0, 8);
  mention.sel = Math.min(mention.sel, Math.max(0, mention.items.length - 1));
  ul.innerHTML = mention.items.map((m, i) => `<li role="option" data-mention="${i}"${i === mention.sel ? ' class="sel" aria-selected="true"' : ''}><b>${esc(m.name || fmtPhone(m.phone))}</b><span>${esc(fmtPhone(m.phone))}${m.admin ? ' · admin' : ''}</span></li>`).join('')
    || `<li class="meta">${details[state.current]?.members ? 'Ninguém com esse nome no grupo.' : 'Não deu para ler os membros agora.'}</li>`;
  ul.hidden = false;
}
function pickMention(i) {
  const m = mention.items[i]; const ta = $('#gp-reply'); if (!m || !ta) return;
  const label = (m.name || fmtPhone(m.phone)).replace(/\s+/g, ' ').trim();
  const before = ta.value.slice(0, ta.selectionStart).replace(/@([^\s@]{0,30})$/, `@${label} `);
  ta.value = before + ta.value.slice(ta.selectionStart);
  ta.selectionStart = ta.selectionEnd = before.length;
  mention.map[label] = m.phone; mention.sel = 0;
  $('#gp-mention-pick').hidden = true; ta.focus(); syncComposer('gp-', !!state.attach);
}
// troca "@Nome" pelo "@telefone" que o WhatsApp entende e devolve quem foi marcado
function applyMentions(text) {
  const mentions = [];
  let out = text;
  for (const [label, phone] of Object.entries(mention.map).sort((a, b) => b[0].length - a[0].length)) {
    if (out.includes('@' + label)) { out = out.split('@' + label).join('@' + phone); mentions.push(phone); }
  }
  return { text: out, mentions };
}
document.addEventListener('input', (e) => { if (e.target.id === 'gp-reply') paintMention(); });
document.addEventListener('click', (e) => {
  const li = e.target.closest('#gp-mention-pick [data-mention]');
  if (li) { pickMention(Number(li.dataset.mention)); return; }
  if (!e.target.closest('#gp-mention-pick') && e.target.id !== 'gp-reply' && $('#gp-mention-pick')) $('#gp-mention-pick').hidden = true;
});
document.addEventListener('keydown', (e) => {
  const ul = $('#gp-mention-pick');
  if (e.target.id !== 'gp-reply' || !ul || ul.hidden || !mention.items.length) return;
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); mention.sel = (mention.sel + (e.key === 'ArrowDown' ? 1 : -1) + mention.items.length) % mention.items.length; paintMention(); }
  else if ((e.key === 'Enter' && !e.shiftKey) || e.key === 'Tab') { e.preventDefault(); e.stopImmediatePropagation(); pickMention(mention.sel); }
  else if (e.key === 'Escape') { e.preventDefault(); ul.hidden = true; }
}, true);
// "@5531…" no texto (nossas mensagens e as dos membros) aparece com o nome, como no WhatsApp
function mentionsHtml(html) {
  const members = details[state.current]?.members || [];
  return html.replace(/@(\d{10,15})\b/g, (all, phone) => {
    const m = members.find((x) => x.phone === phone);
    return `<span class="gp-at">@${esc(m ? (m.me ? 'Connect' : m.name || fmtPhone(phone)) : fmtPhone(phone))}</span>`;
  });
}

// ---- menu da mensagem, igual ao do WhatsApp
const EDIT_MS = 15 * 60 * 1000; const REVOKE_MS = 48 * 3600 * 1000;
const ageOf = (m) => Date.now() - time(m.created_at).getTime();
function showMenu(el) {
  const m = state.msgs.find((x) => x.id === Number(el.dataset.id)); if (!m || m.deleted) return;
  const sent = m.direction === 'in' || m.status === 'sent';
  const mine = m.direction === 'out' && state.me && m.user_id === state.me.id;
  const items = [];
  if (state.canSend && sent) items.push({ id: 'reply', label: 'Responder', icon: 'reply' });
  if (m.direction === 'in' && m.sender_phone) items.push({ id: 'private', label: 'Responder em particular', icon: 'private' });
  items.push({ id: 'forward', label: 'Encaminhar', icon: 'forward' });
  if (m.body && m.type !== 'poll') items.push({ id: 'copy', label: 'Copiar', icon: 'copy' });
  if (state.canSend && mine && m.type === 'text' && sent && ageOf(m) < EDIT_MS) items.push({ id: 'edit', label: 'Editar', icon: 'edit' });
  if (state.canSend && m.direction === 'out' && sent && (mine || state.me?.supervisor) && ageOf(m) < REVOKE_MS) items.push({ id: 'delete', label: 'Apagar para todos', icon: 'delete', danger: true });
  openMsgMenu(el, { react: state.canSend && sent, current: m.reaction_out, items, onPick: (a, emoji) => menuAction(m, a, emoji) });
}
async function menuAction(m, a, emoji) {
  try {
    if (a === 'react') { await api(`/api/groups/messages/${m.id}/react`, { method: 'POST', body: { emoji } }); await openGroup(state.current); return; }
    if (a === 'reply') { setReply(m.id); return; }
    if (a === 'copy') { if (await copyText(m.body || '')) flash('Mensagem copiada'); return; }
    if (a === 'private') { await privateReply(m); return; }
    if (a === 'forward') {
      const to = await forwardDialog(api, (k, i, at, n) => avatar(k === 'conversa' ? initials(n) : (n || '?').trim().slice(0, 1).toUpperCase(), photoUrl(k === 'conversa' ? 'contato' : 'grupo', i, at)), (m.body || m.media?.name || '').slice(0, 120));
      if (!to) return;
      const r = await api(`/api/groups/messages/${m.id}/forward`, { method: 'POST', body: { to } });
      flash(r.sent > 1 ? `Encaminhada para ${r.sent}` : 'Mensagem encaminhada'); await openGroup(state.current); return;
    }
    if (a === 'edit') {
      const text = await perguntar('Editar mensagem', { valor: m.body || '', multilinha: true, max: 4000, texto: 'Todos do grupo veem "editada".' });
      if (text === null || !text.trim() || text.trim() === m.body) return;
      await api(`/api/groups/messages/${m.id}/edit`, { method: 'POST', body: { text } }); await openGroup(state.current); return;
    }
    if (a === 'delete') {
      if (!(await confirmar('A mensagem some para todos do grupo.', { titulo: 'Apagar para todos?', ok: 'Apagar para todos', perigo: true }))) return;
      await api(`/api/groups/messages/${m.id}/delete`, { method: 'POST' }); await openGroup(state.current);
    }
  } catch (err) { aviso(err.message, { erro: true }); }
}
// Responder em particular: abre (ou continua) a conversa com a pessoa no atendimento, citando o que ela escreveu no grupo
async function privateReply(m) {
  const t = await api(`/api/groups/messages/${m.id}/private`);
  if (!t.sectors.length) { aviso('Você não está em nenhum setor para atender.', { erro: true }); return; }
  const d = document.createElement('dialog');
  d.className = 'tk-modal ck-private';
  d.setAttribute('aria-label', 'Responder em particular');
  d.innerHTML = `<form method="dialog">
    <h3>Responder em particular</h3>
    <p class="tk-modal-text">Para <b>${esc(t.name || fmtPhone(t.phone))}</b> ${esc(fmtPhone(t.phone))}, no WhatsApp dele, fora do grupo. Abre um atendimento.</p>
    <blockquote class="ck-quote"><b>${esc(t.name || 'Participante')} no grupo</b>${esc(t.quote)}</blockquote>
    ${t.sectors.length > 1 ? `<label>Setor<select class="ck-pv-sector">${t.sectors.map((x) => `<option value="${x.id}">${esc(x.name)}</option>`).join('')}</select></label>` : ''}
    <label class="tk-modal-field"><textarea rows="4" maxlength="3000" required placeholder="Escreva a mensagem"></textarea></label>
    <menu><button value="cancel" formnovalidate>Cancelar</button><button value="ok" class="primary">Enviar</button></menu></form>`;
  document.body.append(d);
  const res = await new Promise((resolve) => {
    d.addEventListener('close', () => { const v = d.returnValue === 'ok' ? { text: d.querySelector('textarea').value.trim(), sector: Number(d.querySelector('.ck-pv-sector')?.value || t.sectors[0].id) } : null; d.remove(); resolve(v); }, { once: true });
    d.showModal(); d.querySelector('textarea').focus();
  });
  if (!res || !res.text) return;
  const body = `> ${t.quote.replace(/\n/g, '\n> ')}\n\n${res.text}`;
  const r = await api('/api/conversations/start', { method: 'POST', body: { phone: t.phone, name: t.name || '', sector_id: res.sector, body } });
  if (r.existing) await api(`/api/conversations/${r.conversation_id}/reply`, { method: 'POST', body: { text: body } });
  if (await confirmar('Mensagem enviada no particular. Quer abrir a conversa no atendimento?', { titulo: 'Enviado', ok: 'Abrir a conversa', cancelar: 'Ficar no grupo' })) location.href = `/?c=${r.conversation_id}`;
}

// ---- enquete (modal interno do Talk)
const dlg = $('#poll-dialog');
function optRow(v = '') {
  const n = $('#poll-opts').children.length + 1;
  const row = document.createElement('label');
  row.className = 'gp-opt';
  row.innerHTML = `Opção ${n}<span><input maxlength="100" value="${esc(v)}"><button type="button" class="link" aria-label="Tirar opção">✕</button></span>`;
  row.querySelector('button').addEventListener('click', () => { if ($('#poll-opts').children.length > 2) row.remove(); });
  $('#poll-opts').append(row);
}
$('#poll-add').addEventListener('click', () => { if ($('#poll-opts').children.length < 12) optRow(); });
function openPoll() {
  $('#poll-q').value = ''; $('#poll-opts').innerHTML = ''; $('#poll-multi').checked = false; $('#poll-error').hidden = true;
  $('#poll-erp').hidden = !state.group?.erp_on; $('#poll-erp-on').checked = false; $('#poll-erp-box').hidden = true;
  optRow(); optRow(); dlg.showModal(); $('#poll-q').focus();
}
function fillItems() {
  const a = state.assemblies.find((x) => String(x.id) === $('#poll-assembly').value);
  $('#poll-item').innerHTML = '<option value="">Sem item: a assembleia toda</option>' + (a?.items || []).map((i) => `<option value="${i.id}">${i.position}. ${esc(i.title)}</option>`).join('');
}
const ASM_ST = { draft: 'rascunho', convened: 'convocada', open: 'em andamento' };
$('#poll-erp-on').addEventListener('change', async (e) => {
  const box = $('#poll-erp-box'); const msg = $('#poll-erp-msg');
  box.hidden = !e.target.checked; if (!e.target.checked) return;
  msg.hidden = true; $('#poll-assembly').innerHTML = '<option value="">Carregando…</option>';
  if (!state.group?.condominium) { msg.hidden = false; msg.textContent = 'Escolha primeiro o condomínio deste grupo (no topo da conversa).'; $('#poll-assembly').innerHTML = ''; return; }
  try {
    state.assemblies = (await api(`/api/groups/${state.current}/assemblies`)).items;
    if (!state.assemblies.length) { msg.hidden = false; msg.textContent = 'Nenhuma assembleia em rascunho, convocada ou em andamento neste condomínio. Crie no ERP em Assembleia Virtual.'; }
    $('#poll-assembly').innerHTML = state.assemblies.map((a) => `<option value="${a.id}">${esc(a.title)} · ${new Date(a.first_call_at.replace(' ', 'T')).toLocaleDateString('pt-BR')} (${ASM_ST[a.status] || a.status})</option>`).join('');
    fillItems();
  } catch (err) { msg.hidden = false; msg.textContent = err.message; $('#poll-assembly').innerHTML = ''; }
});
$('#poll-assembly').addEventListener('change', fillItems);
dlg.addEventListener('close', async () => {
  if (dlg.returnValue !== 'ok') return;
  const question = $('#poll-q').value.trim();
  const options = [...$('#poll-opts').querySelectorAll('input')].map((i) => i.value.trim()).filter(Boolean);
  try {
    const erp = $('#poll-erp-on').checked && $('#poll-assembly').value ? { assembly_id: Number($('#poll-assembly').value), item_id: $('#poll-item').value ? Number($('#poll-item').value) : null } : {};
    if ($('#poll-erp-on').checked && !erp.assembly_id) { aviso('Escolha a assembleia ou desmarque "Guardar os votos no ERP".', { erro: true }); return; }
    await api(`/api/groups/${state.current}/poll`, { method: 'POST', body: { question, options, multiple: $('#poll-multi').checked, ...erp } });
    await openGroup(state.current);
  } catch (err) { aviso(err.message, { erro: true }); }
});

// ---- resultado da enquete (modal interno): placar, quem votou em quê e quem do grupo ainda não votou
const rdlg = $('#poll-result');
const stamp = (d) => { const t = time(d); return t.toDateString() === new Date().toDateString() ? hhmm(d) : `${when(d)} ${hhmm(d)}`; };
const person = (x) => `<b>${esc(x.name || fmtPhone(x.phone) || 'Sem nome')}</b>${x.name && x.phone ? ` <small class="meta">${esc(fmtPhone(x.phone))}</small>` : ''}`;
function resultHtml(r) {
  const max = Math.max(1, ...r.tally.map((t) => t.votes));
  const pend = r.pending;
  return `<h3>📊 ${esc(r.question)}</h3>
    <p class="meta">${esc(r.group)} · enviada ${esc(new Date(r.sent_at.replace(' ', 'T')).toLocaleString('pt-BR', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }))}${r.created_by ? ' por ' + esc(r.created_by) : ''}${r.multiple ? ' · várias escolhas' : ''}</p>
    ${r.erp ? `<p class="gp-erp-tag st-${esc(r.erp.status)}">ERP: ${esc(r.erp.assembly || '')}${r.erp.item ? ' · ' + esc(r.erp.item) : ''} · ${ERP_ST[r.erp.status] || ''}${r.erp.error ? ' (' + esc(r.erp.error) + ')' : ''}</p>` : ''}
    <div class="pr-sum">
      <span><b>${r.voters}</b> votaram</span>
      ${pend ? `<span><b>${pend.length}</b> não votaram</span><span><b>${r.members}</b> no grupo</span>` : ''}
    </div>
    <ul class="gp-tally pr-tally">${r.tally.map((t) => `<li><span>${esc(t.option)}</span><i style="--w:${Math.round((t.votes / max) * 100)}%"></i><b>${t.votes} <small class="meta">· ${t.percent}%</small></b></li>`).join('')}</ul>
    <div class="pr-tabs" role="tablist">
      <button type="button" role="tab" class="sel" data-tab="voted" aria-selected="true">Votaram (${r.voters})</button>
      <button type="button" role="tab" data-tab="pending" aria-selected="false">Não votaram${pend ? ` (${pend.length})` : ''}</button>
    </div>
    <div class="pr-list" data-list="voted">${r.voters ? r.tally.map((t) => {
      const who = r.voted.filter((v) => v.options.includes(t.option));
      return `<section class="pr-opt"><h4>${esc(t.option)} <small class="meta">${t.votes} voto${t.votes === 1 ? '' : 's'}</small></h4>
        <ul>${who.map((v) => `<li>${faces([v.name || fmtPhone(v.phone)])}${person(v)}${v.changed ? '<small class="meta" title="Mudou o voto; vale o último">mudou o voto</small>' : ''}<time class="meta">${esc(stamp(v.voted_at))}</time></li>`).join('') || '<li class="meta">Ninguém escolheu.</li>'}</ul></section>`;
    }).join('') : '<p class="meta">Ninguém votou ainda.</p>'}</div>
    <ul class="pr-list" data-list="pending" hidden>${pend ? (pend.map((x) => `<li>${faces([x.name || fmtPhone(x.phone) || '?'])}${person(x)}${x.admin ? '<small class="meta">admin do grupo</small>' : ''}</li>`).join('') || '<li class="meta">Todo mundo do grupo já votou.</li>')
      : `<li class="meta">${esc(r.members_error || 'Lista de membros indisponível.')}</li>`}</ul>
    <p class="meta pr-note">Vale o último voto de cada pessoa. No WhatsApp, todos do grupo veem os votos.</p>
    <menu><button type="button" id="pr-reload">Atualizar</button><button value="ok" class="primary">Fechar</button></menu>`;
}
async function openResult(id) {
  rdlg.dataset.poll = id;
  const f = $('form', rdlg);
  if (!rdlg.open) { f.innerHTML = '<p class="meta">Carregando…</p>'; rdlg.showModal(); }
  try {
    const tab = $('.pr-tabs .sel', rdlg)?.dataset.tab || 'voted';
    f.innerHTML = resultHtml(await api(`/api/group-polls/${id}`));
    showTab(tab);
  } catch (err) { rdlg.close(); aviso(err.message, { erro: true }); }
}
function showTab(tab) {
  rdlg.querySelectorAll('.pr-tabs [data-tab]').forEach((b) => { const on = b.dataset.tab === tab; b.classList.toggle('sel', on); b.setAttribute('aria-selected', on ? 'true' : 'false'); });
  rdlg.querySelectorAll('.pr-list').forEach((l) => { l.hidden = l.dataset.list !== tab; });
}
rdlg.addEventListener('click', (e) => {
  const t = e.target.closest('[data-tab]'); if (t) { showTab(t.dataset.tab); return; }
  if (e.target.closest('#pr-reload')) openResult(rdlg.dataset.poll);
});

// ---- convite para entrar no grupo (12/12/2026): escolhe um contato (cadastro do ERP) ou digita o número; a pessoa
// recebe no privado o link do grupo e entra se quiser. Só com a Connect administradora do grupo.
const idlg = $('#invite-dialog');
const inv = { contact: null, phone: '', edited: false, group: '', timer: null };
const firstName = (n) => String(n || '').trim().split(/\s+/)[0] || '';
const inviteText = (name) => `Olá${firstName(name) ? ' ' + firstName(name) : ''}! Aqui é da Connect Condomínios. Você está convidado(a) para entrar no grupo *${inv.group}* no WhatsApp. Para entrar, é só tocar no link abaixo e depois em "Entrar no grupo".`;
const onlyDigits = (s) => String(s || '').replace(/\D+/g, '');
const INV_ST = { sent: 'enviado', failed: 'não saiu' };
function invHistory(list) {
  $('#inv-history').hidden = !list.length;
  $('#inv-list').innerHTML = list.map((i) => `<li><b>${esc(i.name || fmtPhone(i.phone))}</b>${i.name ? ` <small class="meta">${esc(fmtPhone(i.phone))}</small>` : ''}
    <small class="meta"> · ${esc(stamp(i.created_at))}${i.by ? ' · ' + esc(i.by) : ''}</small> <span class="inv-st st-${esc(i.status)}" title="${esc(i.error || '')}">${INV_ST[i.status] || ''}</span></li>`).join('');
}
function invChoose(c) {
  inv.contact = c; inv.phone = c ? c.phone : onlyDigits($('#inv-q').value);
  const el = $('#inv-chosen');
  el.hidden = !c;
  el.innerHTML = c ? `Vai para <b>${esc(c.name || 'Sem nome')}</b> · ${esc(fmtPhone(c.phone))} <button type="button" class="link" id="inv-clear" aria-label="Trocar">trocar</button>` : '';
  $('#inv-results').hidden = true;
  if (!inv.edited) $('#inv-text').value = inviteText(c?.name);
}
async function invSearch() {
  const q = $('#inv-q').value.trim(); const ul = $('#inv-results');
  inv.contact = null; inv.phone = onlyDigits(q); $('#inv-chosen').hidden = true;
  if (!inv.edited) $('#inv-text').value = inviteText(null);
  if (q.length < 2) { ul.hidden = true; return; }
  try {
    const r = await api(`/api/contacts?${new URLSearchParams({ q })}`);
    const items = r.items.filter((c) => c.phone).slice(0, 8);
    const typed = onlyDigits(q).length >= 10 ? `<li><button type="button" role="option" data-typed="1">Enviar para o número digitado <b>${esc(fmtPhone(onlyDigits(q).length <= 11 ? '55' + onlyDigits(q) : onlyDigits(q)))}</b></button></li>` : '';
    ul.innerHTML = items.map((c, i) => {
      const d = (() => { try { return JSON.parse(c.erp_snapshot || 'null') || {}; } catch { return {}; } })();
      return `<li><button type="button" role="option" data-i="${i}"><b>${esc(c.name || 'Sem nome')}</b> <small class="meta">${esc(fmtPhone(c.phone))}${d.condominio ? ' · ' + esc(d.condominio) + (d.unidade ? ' ' + esc(d.unidade) : '') : ''}</small></button></li>`;
    }).join('') + typed || '<li class="meta">Nenhum contato. Digite o número com DDD.</li>';
    ul.hidden = false; ul.items = items;
  } catch (err) { ul.hidden = false; ul.innerHTML = `<li class="meta">${esc(err.message)}</li>`; }
}
async function openInvite() {
  inv.contact = null; inv.phone = ''; inv.edited = false; inv.group = state.group?.name || 'do condomínio';
  $('#inv-group').textContent = inv.group; $('#inv-q').value = ''; $('#inv-results').hidden = true; $('#inv-chosen').hidden = true;
  $('#inv-error').hidden = true; $('#inv-block').hidden = true; $('#inv-body').hidden = false; $('#inv-send').disabled = true; $('#inv-send').hidden = false; $('#invite-dialog button[value=cancel]').textContent = 'Cancelar';
  $('#inv-text').value = inviteText(null); invHistory([]);
  idlg.showModal(); $('#inv-q').focus();
  try {
    const r = await api(`/api/groups/${state.current}/invite`);
    invHistory(r.invites);
    if (!r.can_invite) { $('#inv-block').hidden = false; $('#inv-block').textContent = r.reason; $('#inv-body').hidden = true; $('#inv-send').hidden = true; $('#invite-dialog button[value=cancel]').textContent = 'Fechar'; return; }
    $('#inv-send').disabled = false;
    loadSuggestions();
  } catch (err) { $('#inv-block').hidden = false; $('#inv-block').textContent = err.message; $('#inv-body').hidden = true; $('#inv-send').hidden = true; }
}
// cadastros novos do ERP sem convite (decisão do Djalma em 12/12: o Talk sugere, a equipe confirma com um clique)
const REL = { owner: 'proprietário', tenant: 'inquilino', resident: 'morador', financial: 'responsável financeiro' };
async function loadSuggestions() {
  const box = $('#inv-sug'); box.hidden = false; box.innerHTML = '<p class="meta">Procurando cadastros novos no ERP…</p>';
  try {
    const r = await api(`/api/groups/${state.current}/suggestions`);
    if (!r.available) { box.innerHTML = `<p class="meta">${esc(r.reason || '')}</p>`; return; }
    const done = r.done.length ? `<details class="inv-done"><summary>${r.done.length} já no grupo ou já convidado${r.done.length === 1 ? '' : 's'}</summary><ul>${r.done.map((p) => `<li><b>${esc(p.name)}</b> <small class="meta">${esc(fmtPhone(p.phone))} · ${p.status === 'member' ? 'já está no grupo' : 'convidado ' + esc(stamp(p.invited_at))}</small></li>`).join('')}</ul></details>` : '';
    box.innerHTML = `<h4>Cadastrados no ERP nos últimos ${r.days} dias</h4>
      ${r.pending.length ? `<ul class="inv-sug-list">${r.pending.map((p, i) => `<li>
        <span class="gi-m"><b>${esc(p.name)}</b><small class="meta">${esc(fmtPhone(p.phone))}${p.unit ? ' · ' + esc(p.unit) : ''}${REL[p.relationship] ? ' · ' + REL[p.relationship] : ''}</small></span>
        <button type="button" class="primary sm" data-sug="${i}">Convidar</button></li>`).join('')}</ul>` : '<p class="meta">Ninguém novo sem convite. 🎉</p>'}
      ${done}`;
    box.items = r.pending;
  } catch (err) { box.innerHTML = `<p class="meta">${esc(err.message)}</p>`; }
}
$('#inv-sug').addEventListener('click', async (e) => {
  const b = e.target.closest('[data-sug]'); if (!b) return;
  const p = $('#inv-sug').items[Number(b.dataset.sug)]; if (!p) return;
  b.disabled = true; b.textContent = 'Enviando…'; $('#inv-error').hidden = true;
  try {
    const text = inv.edited ? $('#inv-text').value : inviteText(p.name);
    const r = await api(`/api/groups/${state.current}/invite`, { method: 'POST', body: { phone: p.phone, name: p.name, text } });
    invHistory(r.invites);
    await loadSuggestions();
  } catch (err) { $('#inv-error').hidden = false; $('#inv-error').textContent = `${p.name}: ${err.message}`; b.disabled = false; b.textContent = 'Convidar'; }
});
$('#inv-q').addEventListener('input', () => { clearTimeout(inv.timer); inv.timer = setTimeout(invSearch, 250); });
$('#inv-text').addEventListener('input', () => { inv.edited = true; });
$('#inv-results').addEventListener('click', (e) => {
  const b = e.target.closest('button'); if (!b) return;
  if (b.dataset.typed) { invChoose(null); $('#inv-chosen').hidden = false; $('#inv-chosen').innerHTML = `Vai para o número <b>${esc(fmtPhone(onlyDigits($('#inv-q').value).length <= 11 ? '55' + onlyDigits($('#inv-q').value) : onlyDigits($('#inv-q').value)))}</b>`; return; }
  invChoose($('#inv-results').items[Number(b.dataset.i)]);
});
$('#inv-chosen').addEventListener('click', (e) => { if (e.target.closest('#inv-clear')) { invChoose(null); $('#inv-q').value = ''; $('#inv-q').focus(); } });
// Enter na busca escolhe o primeiro da lista (e não fecha o modal, que é o padrão do formulário)
$('#inv-q').addEventListener('keydown', (e) => {
  if (e.key !== 'Enter') return;
  e.preventDefault();
  const first = $('#inv-results').hidden ? null : $('#inv-results button'); if (first) first.click();
});
$('#inv-send').addEventListener('click', async () => {
  const err = $('#inv-error'); err.hidden = true;
  const phone = inv.contact ? null : onlyDigits($('#inv-q').value);
  if (!inv.contact && (!phone || phone.length < 10)) { err.hidden = false; err.textContent = 'Escolha um contato da lista ou digite o número com DDD.'; return; }
  const btn = $('#inv-send'); btn.disabled = true; btn.textContent = 'Enviando…';
  try {
    const r = await api(`/api/groups/${state.current}/invite`, { method: 'POST', body: { contact_id: inv.contact?.id ?? null, phone, text: $('#inv-text').value } });
    idlg.close();
    aviso(`Convite enviado para ${r.name || fmtPhone(r.phone)}. Quando a pessoa tocar no link, ela entra no grupo.`, { titulo: 'Convite enviado' });
  } catch (e2) { err.hidden = false; err.textContent = e2.message; }
  finally { btn.disabled = false; btn.textContent = 'Enviar convite'; }
});

// ---- menu ⋯, pesquisar, Dados do grupo e Mídia (como no WhatsApp; Ligar/Vídeo ficam de fora)
function toggleMenu(open) {
  const m = $('#gp-menu'); const b = $('#gp-more'); if (!m) return;
  const on = open ?? m.hidden; m.hidden = !on; b.setAttribute('aria-expanded', on ? 'true' : 'false');
  if (on) m.querySelector('button')?.focus();
}
document.addEventListener('click', (e) => { if (!e.target.closest('#gp-menu, #gp-more')) toggleMenu(false); });
document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && $('#gp-menu') && !$('#gp-menu').hidden) { toggleMenu(false); $('#gp-more').focus(); } });
function menuAct(a) {
  if (a === 'info') openInfo();
  else if (a === 'find') openFind();
  else if (a === 'invite') openInvite();
  else if (a === 'poll') openPoll();
  else if (a === 'media') openMedia();
  else if (a === 'condo') openCondo();
  else if (a === 'close') { state.current = null; history.replaceState(null, '', '/grupos'); $('#groups').classList.remove('has-chat'); $('#gp-chat').innerHTML = '<div class="gp-empty"><p class="meta">Escolha um grupo para ver a conversa.</p></div>'; loadList().catch(() => {}); }
}
let findTimer;
function openFind() { $('#gp-findbar').hidden = false; $('#gp-find-q').focus(); }
function closeFind() { $('#gp-findbar').hidden = true; $('#gp-find-q').value = ''; $('#gp-found').hidden = true; document.querySelectorAll('.msg.gp-hit').forEach((m) => m.classList.remove('gp-hit')); }
async function runFind() {
  const q = $('#gp-find-q').value.trim(); const ul = $('#gp-found');
  if (q.length < 2) { ul.hidden = true; return; }
  try {
    const r = await api(`/api/groups/${state.current}/search?${new URLSearchParams({ q })}`);
    const mark = (t) => esc(t).replace(new RegExp(q.replace(/[.*+?^${}()|[\]\\]/g, '\\$&').replace(/[&<>"']/g, (c) => esc(c)), 'gi'), (x) => `<mark>${x}</mark>`);
    ul.innerHTML = r.items.map((m) => `<li><button type="button" data-found="${m.id}"><small class="meta">${esc(m.sender || '')} · ${esc(stamp(m.created_at))}</small>${mark((m.body || '').slice(0, 160))}</button></li>`).join('')
      || '<li class="meta">Nenhuma mensagem com esse texto.</li>';
    ul.hidden = false;
  } catch (err) { ul.hidden = false; ul.innerHTML = `<li class="meta">${esc(err.message)}</li>`; }
}
function jumpTo(id) {
  const el = document.querySelector(`#gp-msgs .msg[data-id="${id}"]`);
  $('#gp-found').hidden = true;
  if (!el) { aviso('Essa mensagem é mais antiga do que as que estão na tela. Ela continua no histórico do grupo no celular da Connect.'); return; }
  document.querySelectorAll('.msg.gp-hit').forEach((m) => m.classList.remove('gp-hit'));
  el.classList.add('gp-hit'); el.scrollIntoView({ block: 'center', behavior: 'smooth' });
}
$('#gp-chat').addEventListener('input', (e) => { if (e.target.id === 'gp-find-q') { clearTimeout(findTimer); findTimer = setTimeout(runFind, 250); } });

const gdlg = $('#info-dialog');
const ago = (d) => (d ? new Date(d.replace(' ', 'T')).toLocaleDateString('pt-BR', { day: '2-digit', month: 'long', year: 'numeric' }) : '');
function infoHtml(d) {
  const n = d.size ?? d.members?.length;
  const admin = d.connect_admin;
  const canInvite = state.canSend;
  return `<button value="cancel" class="gi-x" aria-label="Fechar">✕</button>
    <div class="gi-top">
      ${avatar((d.name || '?').trim().slice(0, 1).toUpperCase(), photoUrl('grupo', d.id, d.photo_at), 'xl')}
      <h3>${esc(d.name)}</h3>
      <p class="meta">Grupo${n != null ? ` · <b class="gi-n">${n} membro${n === 1 ? '' : 's'}</b>` : ''}${d.condominium ? ` · ${esc(d.condominium.name)}` : ''}</p>
      ${d.description ? `<p class="gi-desc">${esc(d.description)}</p>` : '<p class="meta">Sem descrição do grupo.</p>'}
    </div>
    <div class="gi-btns">
      ${canInvite ? '<button type="button" data-gi="invite">' + ico('invite') + 'Convidar</button>' : ''}
      <button type="button" data-gi="find">${ico('search')}Pesquisar</button>
      ${canInvite ? '<button type="button" data-gi="poll">' + ico('poll') + 'Enquete</button>' : ''}
    </div>
    ${d.error ? `<p class="inv-block">${esc(d.error)}</p>` : admin === false ? '<p class="inv-block">A Connect não é administradora deste grupo: dá para acompanhar e responder, mas o convite só sai quando um administrador tornar a Connect admin.</p>' : ''}
    <section class="gi-card"><h4>Mídia</h4>
      <button type="button" class="gi-row" data-gi="media"><span class="gi-lbl">${ico('media')}Mídia, links e docs</span><span class="meta">${d.media.media + d.media.links + d.media.docs} ›</span></button>
    </section>
    ${d.members ? `<section class="gi-card"><h4>${d.members.length} membro${d.members.length === 1 ? '' : 's'}</h4>
      ${canInvite ? '<button type="button" class="gi-row gi-add" data-gi="invite"><span class="gi-plus" aria-hidden="true">+</span><span>Convidar por link no WhatsApp</span></button>' : ''}
      <ul class="gi-members">${d.members.map((m) => `<li>
        ${avatar(initials(m.name || m.phone || '?'), m.contact_id ? photoUrl('contato', m.contact_id, m.photo_at) : '', 'sm')}
        <span class="gi-m"><b>${esc(m.name || fmtPhone(m.phone) || 'Sem nome no WhatsApp')}</b>
          <small class="meta">${m.name && m.phone && !m.me ? esc(fmtPhone(m.phone)) : ''}${m.erp ? `${m.phone && !m.me ? ' · ' : ''}${esc(m.erp)}` : (!m.me && m.contact_id === null && m.phone ? `${m.phone ? ' · ' : ''}sem cadastro no ERP` : '')}</small></span>
        ${m.admin ? '<em class="gi-admin">Admin do grupo</em>' : ''}</li>`).join('')}</ul></section>` : ''}
    ${d.created_at ? `<p class="meta gi-foot">Grupo criado em ${esc(ago(d.created_at))}. Aqui não abre atendimento nem entra na fila.</p>` : ''}`;
}
async function openInfo() {
  const f = $('form', gdlg);
  if (!details[state.current]) f.innerHTML = '<p class="meta">Carregando…</p>';
  else f.innerHTML = infoHtml(details[state.current]);
  if (!gdlg.open) gdlg.showModal();
  try { f.innerHTML = infoHtml(await loadDetails(state.current, true)); }
  catch (err) { gdlg.close(); aviso(err.message, { erro: true }); }
}
gdlg.addEventListener('click', (e) => {
  const b = e.target.closest('[data-gi]'); if (!b) return;
  gdlg.close();
  ({ invite: openInvite, find: openFind, poll: openPoll, media: openMedia })[b.dataset.gi]?.();
});

const mdlg = $('#media-dialog');
async function openMedia() {
  const f = $('form', mdlg);
  f.innerHTML = '<p class="meta">Carregando…</p>'; mdlg.showModal();
  try {
    const r = await api(`/api/groups/${state.current}/media`);
    const row = (x, inner) => `<li><small class="meta">${esc(x.sender || '')} · ${esc(stamp(x.created_at))}</small>${inner}</li>`;
    f.innerHTML = `<h3>Mídia, links e docs</h3>
      <div class="pr-tabs" role="tablist">
        <button type="button" role="tab" class="sel" data-mt="media" aria-selected="true">Mídia (${r.media.length})</button>
        <button type="button" role="tab" data-mt="links" aria-selected="false">Links (${r.links.length})</button>
        <button type="button" role="tab" data-mt="docs" aria-selected="false">Docs (${r.docs.length})</button>
      </div>
      <ul class="pr-list md-list" data-ml="media">${r.media.map((x) => row(x, `<span>${TYPE[x.type] || 'Mídia'}${x.body ? ': ' + esc(x.body.slice(0, 120)) : ''}</span>`)).join('') || '<li class="meta">Nenhuma foto, vídeo ou áudio ainda.</li>'}</ul>
      <ul class="pr-list md-list" data-ml="links" hidden>${r.links.map((x) => row(x, `<a href="${esc(x.url)}" target="_blank" rel="noopener noreferrer">${esc(x.url)}</a>`)).join('') || '<li class="meta">Nenhum link ainda.</li>'}</ul>
      <ul class="pr-list md-list" data-ml="docs" hidden>${r.docs.map((x) => row(x, `<span>📄 ${esc(x.body || 'Arquivo')}</span>`)).join('') || '<li class="meta">Nenhum arquivo ainda.</li>'}</ul>
      <p class="meta pr-note">As fotos, vídeos e arquivos dos grupos ficam no celular da Connect; aqui aparece quem mandou e quando.</p>
      <menu><button value="ok" class="primary">Fechar</button></menu>`;
  } catch (err) { mdlg.close(); aviso(err.message, { erro: true }); }
}
mdlg.addEventListener('click', (e) => {
  const t = e.target.closest('[data-mt]'); if (!t) return;
  mdlg.querySelectorAll('[data-mt]').forEach((b) => { const on = b === t; b.classList.toggle('sel', on); b.setAttribute('aria-selected', on ? 'true' : 'false'); });
  mdlg.querySelectorAll('[data-ml]').forEach((l) => { l.hidden = l.dataset.ml !== t.dataset.mt; });
});

// ---- condomínio do grupo (modal interno)
const cdlg = $('#condo-dialog');
async function openCondo() {
  const sel = $('#condo-select');
  sel.innerHTML = '<option value="">Carregando…</option>'; cdlg.showModal();
  try {
    const r = await api('/api/erp/condominios');
    sel.innerHTML = '<option value="">Nenhum</option>' + r.items.map((c) => `<option value="${c.id}"${state.group?.condominium?.id === c.id ? ' selected' : ''}>${esc(c.name)}</option>`).join('');
  } catch (err) { cdlg.close(); aviso(err.message, { erro: true }); }
}
cdlg.addEventListener('close', async () => {
  if (cdlg.returnValue !== 'ok') return;
  const sel = $('#condo-select');
  try { await api(`/api/groups/${state.current}/condominium`, { method: 'POST', body: { id: sel.value ? Number(sel.value) : null, name: sel.selectedOptions[0]?.textContent || '' } }); await openGroup(state.current); }
  catch (err) { aviso(err.message, { erro: true }); }
});

// ---- eventos
$('#gp-items').addEventListener('click', (e) => { const b = e.target.closest('[data-id]'); if (b) openGroup(Number(b.dataset.id)).catch((err) => aviso(err.message, { erro: true })); });
$('#gp-chat').addEventListener('click', async (e) => {
  if (e.target.closest('.gp-back')) { $('#groups').classList.remove('has-chat'); return; }
  const mb = e.target.closest('[data-msg-menu]'); if (mb) { showMenu(mb.closest('.msg')); return; }
  const hv = e.target.closest('[data-hv]');
  if (hv) { const el = hv.closest('.msg'); const m = state.msgs.find((x) => x.id === Number(el.dataset.id)); if (hv.dataset.hv === 'react') showMenu(el); else if (m) menuAction(m, 'forward'); return; }
  if (e.target.closest('#gp-unreply')) { setReply(null); return; }
  if (e.target.closest('#gp-attach-clear')) { clearAttach(); return; }
  const q = e.target.closest('.ck-quote[data-goto]');
  if (q) { const t = $(`#gp-msgs .msg[data-id="${q.dataset.goto}"]`); if (t) { t.scrollIntoView({ block: 'center', behavior: 'smooth' }); t.classList.add('ck-flash-msg'); setTimeout(() => t.classList.remove('ck-flash-msg'), 1400); } return; }
  if (e.target.closest('#gp-poll')) { openPoll(); return; }
  if (e.target.closest('#gp-more')) { toggleMenu(); return; }
  const act = e.target.closest('[data-act]');
  if (act) { toggleMenu(false); menuAct(act.dataset.act); return; }
  if (e.target.closest('#gp-info-open')) { openInfo(); return; }
  if (e.target.closest('#gp-find')) { openFind(); return; }
  if (e.target.closest('#gp-find-close')) { closeFind(); return; }
  const f = e.target.closest('[data-found]'); if (f) { jumpTo(Number(f.dataset.found)); return; }
  const pr = e.target.closest('[data-poll]'); if (pr) { openResult(Number(pr.dataset.poll)); return; }
  if (e.target.closest('#gp-condo')) { openCondo(); return; }
  if (e.target.closest('#gp-handled')) {
    if (!(await confirmar('As marcações deste grupo ficam como vistas, sem mandar resposta no grupo.', { titulo: 'Dar por visto?', ok: 'Já vi' }))) return;
    try { await api(`/api/groups/${state.current}/handled`, { method: 'POST' }); await openGroup(state.current); window.talkCheck?.(); }
    catch (err) { aviso(err.message, { erro: true }); }
  }
});
$('#gp-chat').addEventListener('submit', (e) => { if (e.target.id === 'gp-composer') send(e); });
// Enter envia, Shift+Enter quebra a linha (como no WhatsApp)
$('#gp-chat').addEventListener('keydown', (e) => { if (e.target.id === 'gp-reply' && e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); if (e.target.value.trim() || state.attach) $('#gp-composer').requestSubmit(); } });
$('#gp-chat').addEventListener('contextmenu', (e) => {
  const el = e.target.closest('#gp-msgs .msg[data-id]');
  if (!el || e.target.closest('a,audio,video') || window.getSelection()?.toString()) return;
  e.preventDefault(); showMenu(el);
});
let qTimer;
$('#gp-q').addEventListener('input', (e) => { clearTimeout(qTimer); qTimer = setTimeout(() => { state.q = e.target.value; loadList().catch(() => {}); }, 250); });
$('#gp-marks').checked = state.marks;
$('#gp-marks').addEventListener('change', (e) => { state.marks = e.target.checked; loadList().catch(() => {}); });

// tempo real: mensagem nova em qualquer grupo atualiza a lista; no grupo aberto, a conversa
let timer;
function connect() {
  const es = new EventSource('/events');
  es.onopen = () => { const l = $('#live'); if (l) { l.dataset.sse = '1'; l.textContent = '● Online'; l.classList.add('on'); } };
  es.onerror = () => { const l = $('#live'); if (l) { l.dataset.sse = '1'; l.textContent = '● reconectando'; l.classList.remove('on'); } };
  es.addEventListener('group.message', (ev) => {
    let d = {}; try { d = JSON.parse(ev.data); } catch { /* evento sem dados */ }
    clearTimeout(timer);
    timer = setTimeout(() => {
      const typing = ['gp-reply', 'gp-text', 'gp-find-q'].includes(document.activeElement?.id) || voice.on || !!state.attach || !$('#gp-findbar')?.hidden;
      if (d.group_id === state.current && !typing) openGroup(state.current).catch(() => {});
      else if (d.group_id === state.current) { api(`/api/groups/${state.current}/messages`).then((r) => { state.msgs = r.items; const box = $('#gp-msgs'); const end = box.scrollHeight - box.scrollTop - box.clientHeight < 40; box.innerHTML = bubbles(r.items); wireVoice(box); if (end) box.scrollTop = box.scrollHeight; }).catch(() => {}); loadList().catch(() => {}); }
      else loadList().catch(() => {});
      if (d.poll_id && rdlg.open && Number(rdlg.dataset.poll) === d.poll_id) openResult(d.poll_id);
      if (d.mention) window.talkCheck?.();
    }, 400);
  });
}
loadList().then(() => { if (state.current) openGroup(state.current).catch(() => {}); }).catch((err) => { $('#gp-items').innerHTML = `<li class="meta">${esc(err.message)}</li>`; });
connect();
