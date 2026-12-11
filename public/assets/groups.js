import { aviso, confirmar } from './dialog.js';
// Connect Talk — Grupos (1.11.0). Grupo nunca abre atendimento nem entra na fila: aqui a equipe acompanha,
// responde no grupo e vê em destaque (verde) quando alguém marca a Connect. Enquete só existe aqui.
const csrf = document.querySelector('meta[name=csrf]').content;
const $ = (s, el = document) => el.querySelector(s);
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const params = new URLSearchParams(location.search);
const state = { q: '', marks: params.get('marcacoes') === '1', current: params.get('g') ? Number(params.get('g')) : null, replyTo: null, msgs: [], canSend: true };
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
      <span class="avatar sm" aria-hidden="true">${esc((g.name || '?').trim().slice(0, 1).toUpperCase())}</span>
      <span class="gp-item-main"><b>${esc(g.name)}</b><small>${esc(g.preview || '')}</small></span>
      <span class="gp-item-side"><time>${esc(when(g.last_message_at))}</time>
        ${g.mentions ? `<em class="gp-mark" title="Marcaram a Connect">@ ${g.mentions}</em>` : g.unread ? `<em class="gp-unread">${g.unread}</em>` : ''}</span>
    </button></li>`).join('')
    || `<li class="meta gp-none">${state.marks ? 'Nenhuma marcação sem resposta.' : 'Nenhum grupo ainda. Os grupos aparecem aqui quando alguém escreve neles.'}</li>`;
  const marks = r.items.reduce((a, g) => a + g.mentions, 0);
  const badge = $('#badge-groups'); if (badge && !state.q) { badge.dataset.live = '1'; badge.textContent = marks > 99 ? '99+' : (marks || ''); }
}

function bubble(m) {
  const body = m.type === 'text' || m.type === 'contact' || m.type === 'poll' ? esc(m.body || '')
    : `<span class="gp-type">${TYPE[m.type] || 'Mensagem'}</span>${m.body ? `<br>${esc(m.body)}` : ''}${m.type !== 'location' ? '<small class="meta gp-phone-only">Veja no celular da Connect.</small>' : ''}`;
  const who = m.direction === 'in'
    ? `<b class="gp-who">${esc(m.sender || 'Participante')}${m.sender_phone && m.sender !== m.sender_phone ? ` <small>${esc(fmtPhone(m.sender_phone))}</small>` : ''}</b>` : `<b class="gp-who">${esc(m.sender || 'Connect')}</b>`;
  const quote = m.reply_to ? `<blockquote class="gp-quote"><b>${esc(m.reply_to.sender || 'Connect')}</b>${esc((m.reply_to.body || '').slice(0, 140))}</blockquote>` : '';
  const flag = m.mention ? `<span class="gp-flag${m.handled ? ' done' : ''}">${m.handled ? 'Marcou a Connect · respondido' : 'Marcou a Connect'}</span>` : '';
  const st = m.direction === 'out' ? (m.status === 'failed' ? ` · <span class="gp-fail" title="${esc(m.error || '')}">não enviada</span>` : m.status === 'sending' ? ' · enviando' : '') : '';
  return `<div class="msg ${m.direction}${m.mention ? ' gp-mention' : ''}${m.mention && !m.handled ? ' open' : ''}" data-id="${m.id}">
    ${flag}${who}${quote}<div class="gp-body${m.type === 'poll' ? ' gp-poll-body' : ''}">${body}</div>
    <time>${esc(hhmm(m.created_at))}${st}</time>
    ${m.direction === 'in' && state.canSend ? `<button type="button" class="link gp-reply" data-reply="${m.id}">Responder</button>` : ''}
  </div>`;
}

async function openGroup(id) {
  state.current = id; state.replyTo = null;
  history.replaceState(null, '', `/grupos?g=${id}${state.marks ? '&marcacoes=1' : ''}`);
  document.querySelectorAll('.gp-item').forEach((b) => b.classList.toggle('sel', Number(b.dataset.id) === id));
  $('#groups').classList.add('has-chat');
  const r = await api(`/api/groups/${id}/messages`);
  state.msgs = r.items; state.canSend = r.group.can_send;
  const pending = r.items.filter((m) => m.mention && !m.handled).length;
  $('#gp-chat').innerHTML = `
    <header class="gp-head">
      <button type="button" class="link gp-back" aria-label="Voltar para a lista">‹</button>
      <div><b>${esc(r.group.name)}</b><small class="meta">Grupo · não abre atendimento</small></div>
      <div class="gp-actions">
        ${pending ? `<button type="button" id="gp-handled" title="Dar as marcações por vistas sem responder">Já vi (${pending})</button>` : ''}
        ${state.canSend ? '<button type="button" id="gp-poll">📊 Enquete</button>' : ''}
      </div>
    </header>
    <div class="msgs gp-msgs" id="gp-msgs">${r.items.map(bubble).join('') || '<p class="meta" style="margin:auto">Sem mensagens ainda.</p>'}</div>
    ${state.canSend ? `<form class="composer gp-composer" id="gp-form">
      <div class="gp-replying" id="gp-replying" hidden></div>
      <textarea id="gp-text" rows="1" maxlength="4000" placeholder="Responder no grupo (todos veem)" aria-label="Mensagem para o grupo"></textarea>
      <button class="primary" type="submit">Enviar</button>
    </form>` : '<p class="meta gp-off">O número deste grupo está desativado ou não envia para grupos.</p>'}`;
  const box = $('#gp-msgs'); box.scrollTop = box.scrollHeight;
  loadList().catch(() => {});
}

function setReply(id) {
  const m = state.msgs.find((x) => x.id === id);
  state.replyTo = m ? id : null;
  const el = $('#gp-replying'); if (!el) return;
  el.hidden = !m;
  el.innerHTML = m ? `Respondendo a <b>${esc(m.sender || 'Participante')}</b>: ${esc((m.body || TYPE[m.type] || '').slice(0, 80))} <button type="button" class="link" id="gp-unreply" aria-label="Não citar">✕</button>` : '';
  $('#gp-text')?.focus();
}

async function send(e) {
  e.preventDefault();
  const ta = $('#gp-text'); const text = ta.value.trim(); if (!text) return;
  const btn = $('#gp-form button[type=submit]'); btn.disabled = true;
  try {
    await api(`/api/groups/${state.current}/reply`, { method: 'POST', body: { text, reply_to: state.replyTo } });
    ta.value = ''; await openGroup(state.current);
  } catch (err) { aviso(err.message, { erro: true }); await openGroup(state.current).catch(() => {}); }
  finally { btn.disabled = false; }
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
  optRow(); optRow(); dlg.showModal(); $('#poll-q').focus();
}
dlg.addEventListener('close', async () => {
  if (dlg.returnValue !== 'ok') return;
  const question = $('#poll-q').value.trim();
  const options = [...$('#poll-opts').querySelectorAll('input')].map((i) => i.value.trim()).filter(Boolean);
  try {
    await api(`/api/groups/${state.current}/poll`, { method: 'POST', body: { question, options, multiple: $('#poll-multi').checked } });
    await openGroup(state.current);
  } catch (err) { aviso(err.message, { erro: true }); }
});

// ---- eventos
$('#gp-items').addEventListener('click', (e) => { const b = e.target.closest('[data-id]'); if (b) openGroup(Number(b.dataset.id)).catch((err) => aviso(err.message, { erro: true })); });
$('#gp-chat').addEventListener('click', async (e) => {
  if (e.target.closest('.gp-back')) { $('#groups').classList.remove('has-chat'); return; }
  const r = e.target.closest('[data-reply]'); if (r) { setReply(Number(r.dataset.reply)); return; }
  if (e.target.closest('#gp-unreply')) { setReply(null); return; }
  if (e.target.closest('#gp-poll')) { openPoll(); return; }
  if (e.target.closest('#gp-handled')) {
    if (!(await confirmar('As marcações deste grupo ficam como vistas, sem mandar resposta no grupo.', { titulo: 'Dar por visto?', ok: 'Já vi' }))) return;
    try { await api(`/api/groups/${state.current}/handled`, { method: 'POST' }); await openGroup(state.current); window.talkCheck?.(); }
    catch (err) { aviso(err.message, { erro: true }); }
  }
});
$('#gp-chat').addEventListener('submit', (e) => { if (e.target.id === 'gp-form') send(e); });
$('#gp-chat').addEventListener('keydown', (e) => { if (e.target.id === 'gp-text' && e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); $('#gp-form').requestSubmit(); } });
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
      const typing = document.activeElement?.id === 'gp-text';
      if (d.group_id === state.current && !typing) openGroup(state.current).catch(() => {});
      else if (d.group_id === state.current) { api(`/api/groups/${state.current}/messages`).then((r) => { state.msgs = r.items; const box = $('#gp-msgs'); const end = box.scrollHeight - box.scrollTop - box.clientHeight < 40; box.innerHTML = r.items.map(bubble).join(''); if (end) box.scrollTop = box.scrollHeight; }).catch(() => {}); loadList().catch(() => {}); }
      else loadList().catch(() => {});
      if (d.mention) window.talkCheck?.();
    }, 400);
  });
}
loadList().then(() => { if (state.current) openGroup(state.current).catch(() => {}); }).catch((err) => { $('#gp-items').innerHTML = `<li class="meta">${esc(err.message)}</li>`; });
connect();
