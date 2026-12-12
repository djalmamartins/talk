import { aviso, confirmar, perguntar } from './dialog.js';
import { avatar, photoUrl } from './avatar.js';
import { bindEmojiPicker, bindPlusMenu, closeMsgMenu, composerHtml, contactDialog, copyText, flash, forwardDialog, menuButton, openMsgMenu,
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
  if (m.type === 'image') return `<a href="${url}" target="_blank" rel="noopener"><img class="media-img" src="${url}" alt="${esc(md.name || 'imagem')}" loading="lazy"></a>`;
  if (m.type === 'video') return `<video class="media-video" controls preload="metadata" src="${url}"></video>`;
  if (m.type === 'audio') {
    const av = m.direction === 'in' ? avatar(initials(m.sender || '?'), '') : avatar(initials(m.sender || 'Connect'), '');
    return voiceBubble(url, md.mime, av);
  }
  const ext = (md.name || '').split('.').pop().toUpperCase().slice(0, 4) || 'ARQ';
  return `<a class="media-doc" href="${url}" target="_blank" rel="noopener"><span>${esc(ext)}</span><b>${esc(md.name || 'arquivo')}</b><small>${md.size ? kb(md.size) : ''}</small></a>`;
}

function bubble(m) {
  const media = mediaHtml(m);
  const isVoice = media.startsWith('<div class="vb"');
  const body = m.deleted ? `<span class="ck-deleted">🚫 ${m.direction === 'out' ? 'A Connect apagou esta mensagem' : 'Mensagem apagada'}</span>`
    : m.type === 'poll' && m.poll ? pollBody(m.poll) : m.type === 'text' || m.type === 'contact' || m.type === 'poll' ? esc(m.body || '')
      : media ? `${media}${m.body && m.type !== 'document' && !isVoice ? `<div>${esc(m.body)}</div>` : ''}`
        : `<span class="gp-type">${TYPE[m.type] || 'Mensagem'}</span>${m.body ? `<br>${esc(m.body)}` : ''}${m.type !== 'location' ? '<small class="meta gp-phone-only">Veja no celular da Connect.</small>' : ''}`;
  const who = m.direction === 'in'
    ? `<b class="gp-who">${esc(m.sender || 'Participante')}${m.sender_phone && m.sender !== m.sender_phone ? ` <small>${esc(fmtPhone(m.sender_phone))}</small>` : ''}</b>` : `<b class="gp-who">${esc(m.sender || 'Connect')}</b>`;
  const quote = m.reply_to ? `<blockquote class="gp-quote ck-quote" data-goto="${m.reply_to.id}"><b>${esc(m.reply_to.sender || 'Connect')}</b>${m.reply_to.body === null ? '<i>Mensagem apagada</i>' : esc((m.reply_to.body || '').slice(0, 140))}</blockquote>` : '';
  const flag = m.mention ? `<span class="gp-flag${m.handled ? ' done' : ''}">${m.handled ? 'Marcou a Connect · respondido' : 'Marcou a Connect'}</span>` : '';
  const st = m.direction === 'out' ? (m.status === 'failed' ? ` · <span class="gp-fail" title="${esc(m.error || '')}">não enviada</span>` : m.status === 'sending' ? ' · enviando' : '') : '';
  return `<div class="msg ${m.direction}${m.mention ? ' gp-mention' : ''}${m.mention && !m.handled ? ' open' : ''}${media ? ' has-media' : ''}${isVoice ? ' is-voice' : ''}${m.deleted ? ' is-deleted' : ''}" data-id="${m.id}">
    ${m.deleted ? '' : menuButton()}${flag}${who}${m.forwarded ? '<span class="ck-fwd">↪ Encaminhada</span>' : ''}${quote}<div class="gp-body${m.type === 'poll' ? ' gp-poll-body' : ''}">${body}</div>
    <time>${m.edited ? '<span class="ck-edited">editada</span> ' : ''}${esc(hhmm(m.created_at))}${st}</time>${m.deleted ? '' : reactionsHtml(m.reactions, m.reaction_out)}
  </div>`;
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
      ${avatar((r.group.name || '?').trim().slice(0, 1).toUpperCase(), photoUrl('grupo', r.group.id, r.group.photo_at))}
      <div><b>${esc(r.group.name)}</b><small class="meta">Grupo · não abre atendimento${r.group.erp_on ? ` · <button type="button" class="link" id="gp-condo">${r.group.condominium ? '🏢 ' + esc(r.group.condominium.name) : 'Escolher o condomínio'}</button>` : ''}</small></div>
      <div class="gp-actions">
        ${pending ? `<button type="button" id="gp-handled" title="Dar as marcações por vistas sem responder">Já vi (${pending})</button>` : ''}
        
      </div>
    </header>
    <div class="msgs gp-msgs" id="gp-msgs">${r.items.map(bubble).join('') || '<p class="meta" style="margin:auto">Sem mensagens ainda.</p>'}</div>
    ${state.canSend ? composerHtml({ p: 'gp-', placeholder: 'Digite uma mensagem', poll: true }) : '<p class="meta gp-off">O número deste grupo está desativado ou não envia para grupos.</p>'}`;
  const box = $('#gp-msgs'); box.scrollTop = box.scrollHeight;
  wireVoice(box);
  if (voice.on) voice.attach();
  if (state.attach) pickAttach(state.attach, true);
  paintReplying();
  syncComposer('gp-', !!state.attach);
  loadList().catch(() => {});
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
    await api(`/api/groups/${state.current}/reply`, { method: 'POST', body: { text, reply_to: state.replyTo } });
    ta.value = ''; state.replyTo = null; await openGroup(state.current);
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
  if (e.target.closest('#gp-unreply')) { setReply(null); return; }
  if (e.target.closest('#gp-attach-clear')) { clearAttach(); return; }
  const q = e.target.closest('.ck-quote[data-goto]');
  if (q) { const t = $(`#gp-msgs .msg[data-id="${q.dataset.goto}"]`); if (t) { t.scrollIntoView({ block: 'center', behavior: 'smooth' }); t.classList.add('ck-flash-msg'); setTimeout(() => t.classList.remove('ck-flash-msg'), 1400); } return; }
  if (e.target.closest('#gp-poll')) { openPoll(); return; }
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
      const typing = document.activeElement?.id === 'gp-reply' || voice.on || !!state.attach;
      if (d.group_id === state.current && !typing) openGroup(state.current).catch(() => {});
      else if (d.group_id === state.current) { api(`/api/groups/${state.current}/messages`).then((r) => { state.msgs = r.items; const box = $('#gp-msgs'); const end = box.scrollHeight - box.scrollTop - box.clientHeight < 40; box.innerHTML = r.items.map(bubble).join(''); wireVoice(box); if (end) box.scrollTop = box.scrollHeight; }).catch(() => {}); loadList().catch(() => {}); }
      else loadList().catch(() => {});
      if (d.poll_id && rdlg.open && Number(rdlg.dataset.poll) === d.poll_id) openResult(d.poll_id);
      if (d.mention) window.talkCheck?.();
    }, 400);
  });
}
loadList().then(() => { if (state.current) openGroup(state.current).catch(() => {}); }).catch((err) => { $('#gp-items').innerHTML = `<li class="meta">${esc(err.message)}</li>`; });
connect();
