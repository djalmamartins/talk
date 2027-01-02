import { aviso, confirmar, perguntar } from './dialog.js';
import { avatar, initials, photoUrl } from './avatar.js';
import { bindEmojiPicker, bindPlusMenu, closeMsgMenu, composerHtml, contactDialog, copyText, flash, forwardDialog,
  ackHtml, menuButton, openMsgMenu, locationHtml, isSticker, reactionsHtml, recExt, syncComposer, voiceBubble, VoiceRecorder, wireVoice } from './chat-kit.js';
// Connect Talk — caixa de entrada (JS puro, sem build)
const csrf = document.querySelector('meta[name=csrf]').content;
const isLab = document.body.dataset.lab === '1';
const $ = (s, el = document) => el.querySelector(s);
import { esc } from './esc.js';
// protocolo como todos veem: os antigos tinham "SAC" na frente (até a 1.0)
const proto = (p) => String(p ?? '');
// número da conversa (TLK…) e, quando o atendente abriu o chamado, o número dele no SAC (SAC…), ligados
const protoHtml = (c) => `<b>${esc(proto(c.protocol))}</b>${c.helpdesk_protocol && c.helpdesk_protocol !== c.protocol ? ` · chamado <b>${esc(proto(c.helpdesk_protocol))}</b> no SAC` : (c.helpdesk_ticket_id ? ' · chamado no SAC' : '')}`;
const hhmm = (d) => (d ? new Date(d.replace(' ', 'T')).toLocaleString('pt-BR', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) : '');

const state = { tab: 'mine', sector: '', current: null, me: null, sectors: [], users: {}, search: '' };

async function api(path, opts = {}) {
  const res = await fetch(path, {
    method: opts.method || 'GET',
    headers: { 'Content-Type': 'application/json', 'X-CSRF': csrf },
    body: opts.body ? JSON.stringify(opts.body) : undefined,
  });
  const data = await res.json().catch(() => ({}));
  if (res.status === 401) location.href = `/login?volta=${encodeURIComponent(location.pathname + location.search)}`;
  if (!res.ok) { const e = new Error(data.error || 'Erro'); e.status = res.status; throw e; }
  return data;
}
const toast = (msg) => aviso(msg);
const statusLabel = { bot: 'no menu', pending: 'na fila', open: 'em atendimento', closed: 'encerrado' };
const stageLabel = { waiting_customer: 'aguardando cliente', waiting_internal: 'aguardando retorno interno' };
const statusText = (c) => (c.status === 'open' && stageLabel[c.stage]) || statusLabel[c.status];
// seletor de status da conversa: o valor atual junta status + situação (aguardando…)
function statusSelect(c) {
  const cur = c.status === 'open' && c.stage ? c.stage : c.status;
  const opts = c.status === 'closed'
    ? [['closed', 'Encerrado'], ['open', 'Reabrir (em atendimento)']]
    : [['pending', 'Na fila'], ['open', 'Em atendimento'], ['waiting_customer', 'Aguardando cliente'], ['waiting_internal', 'Aguardando retorno interno'], ['closed', 'Encerrado']];
  // a pílula mostra só o status atual; o select nativo fica transparente por cima (abre a lista do sistema, até no celular)
  const label = (opts.find(([v]) => v === cur) || opts[0])[1];
  return `<label class="st-pill st-${cur}" title="Mudar o status do atendimento"><i></i><span>${label}</span><svg class="ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 10l5 5 5-5"/></svg><select id="status-select" data-cur="${cur}" aria-label="Status do atendimento">${opts.map(([v, l]) => `<option value="${v}"${v === cur ? ' selected' : ''}>${l}</option>`).join('')}</select></label>`;
}
// ícones de traço do topo da conversa (mesmo desenho dos grupos)
const ICO = {
  more: '<circle cx="5" cy="12" r="1.2"/><circle cx="12" cy="12" r="1.2"/><circle cx="19" cy="12" r="1.2"/>',
  transfer: '<path d="M4 8h13l-3-3M20 16H7l3 3"/>',
  done: '<circle cx="12" cy="12" r="9"/><path d="M8 12.5l2.8 2.8L16 10"/>',
  note: '<path d="M5 4h10l4 4v12H5z"/><path d="M15 4v4h4M8 12h8M8 16h5"/>',
  clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
  boleto: '<path d="M4 5h16v14H4z"/><path d="M7 8v8M10 8v8M12 8v8M15 8v8M17 8v8"/>',
  ticket: '<path d="M4 7h16v3a2 2 0 000 4v3H4v-3a2 2 0 000-4z"/><path d="M14 7v10" stroke-dasharray="2 2"/>',
  copy: '<rect x="8" y="8" width="12" height="12" rx="2"/><path d="M16 8V6a2 2 0 00-2-2H6a2 2 0 00-2 2v8a2 2 0 002 2h2"/>',
  user: '<circle cx="12" cy="8" r="4"/><path d="M4 20c0-4 3.6-6 8-6s8 2 8 6"/>',
  back: '<path d="M15 5l-7 7 7 7"/>',
  search: '<circle cx="11" cy="11" r="6"/><path d="M20 20l-4.5-4.5"/>',
  pin: '<path d="M14.5 3.5l6 6-2 .8-3.6 3.6.4 4.1-1.4 1.4-3.6-3.6L5 21l-.5-.5 5.2-5.3-3.6-3.6 1.4-1.4 4.1.4 3.6-3.6z"/>',
  star: '<path d="M12 3.5l2.6 5.3 5.9.9-4.3 4.1 1 5.8-5.2-2.7-5.2 2.7 1-5.8-4.3-4.1 5.9-.9z"/>',
};
const ico = (n) => `<svg class="ico" viewBox="0 0 24 24" aria-hidden="true">${ICO[n]}</svg>`;
const sectorName = (id) => state.sectors.find((s) => s.id == id)?.name || '—';

// ------------------------------------------------------------ lista
async function loadList() {
  if (state.search) return runSearch();
  searchBar();
  const q = `&sector=${state.sector}&tag=${state.tagFilter || ''}`;
  // "Meus" mostra em cima quem espera na fila dos seus setores (supervisor: de todos), para ninguém ficar sem ver
  const [rows, waiting] = await Promise.all([api(`/api/conversations?tab=${state.tab}${q}`), state.tab === 'mine' ? api(`/api/conversations?tab=pending${q}`) : []]);
  const item = (c) => `
    <li data-id="${c.id}" class="with-av${state.current == c.id ? ' active' : ''}${c.status === 'pending' ? ' queued' : ''}">
      ${avatar(initials(c.contact_name || c.phone), photoUrl('contato', c.contact_id, c.contact_photo_at))}
      <span class="name">${esc(c.contact_name || c.phone)}</span>
      ${c.unread > 0 && c.status !== 'closed' ? `<span class="unread">${c.unread}</span>` : `<span class="meta">${Number(c.pinned) ? `<span class="pin-mark" title="Conversa fixada">${ico('pin')}</span>` : ''}${hhmm(c.last_message_at)}</span>`}
      <span class="meta"><span class="tag">${esc(c.sector_name || 'menu')}</span> ${esc(proto(c.protocol))}</span><span></span>
      <span class="last">${c.status === 'open' && c.stage ? `<span class="stage st-${c.stage}">${c.stage === 'waiting_customer' ? 'Aguardando cliente' : 'Aguardando retorno'}</span> ` : ''}${esc(waPlain(c.last_body))}</span>
      ${c.tag_ids ? `<span class="chips">${tagChips(c.tag_ids.split(',').map(Number))}</span>` : ''}
    </li>`;
  const queued = waiting.length ? `<li class="group">Na fila, esperando alguém atender (${waiting.length})</li>${waiting.map(item).join('')}<li class="group">Meus atendimentos</li>` : '';
  $('#conversations').innerHTML = queued + (rows.map(item).join('') || '<li class="meta">Nada por aqui.</li>');
}

function searchBar() {
  const bar = $('#search-on');
  bar.hidden = !state.search;
  bar.innerHTML = state.search ? `Resultados para <b>${esc(state.search)}</b> <button type="button" class="link" id="search-clear">Limpar busca</button>` : '';
}
async function runSearch() {
  searchBar();
  const rows = await api(`/api/search?q=${encodeURIComponent(state.search)}&contact=${encodeURIComponent(/\d{6,}|^\d{8}-/.test(state.search) ? state.search : '')}`);
  $('#conversations').innerHTML = rows.map((r) => `
    <li data-id="${r.conversation_id}" class="search-result">
      <span class="name">${esc(r.contact_name || r.phone)}</span><span class="meta">${hhmm(r.created_at)}</span>
      <span class="last"><span class="dir">${r.direction === 'in' ? '⬅ chegou' : '➡ saiu'}</span> ${esc(r.body)}</span>
    </li>`).join('') || '<li class="meta">Nenhuma mensagem encontrada.</li>';
}

// ------------------------------------------------------------ conversa
async function openConversation(id) {
  // atualização em tempo real da mesma conversa: guarda o rascunho e o arquivo escolhido
  const same = state.current == id && $('#reply');
  const draft = same ? { text: $('#reply').value, focus: document.activeElement === $('#reply'), pos: $('#reply').selectionStart } : null;
  if (!same) { state.attach = null; state.replyTo = null; state.older = []; state.olderEnd = false; voice.cancel(); closeMsgMenu(); }
  // 1.19.0: lendo mensagens antigas, a atualização em tempo real não pula para o fim; a busca aberta continua aberta
  const prevBox = same ? $('#msgs') : null;
  const keepScroll = prevBox && prevBox.scrollHeight - prevBox.scrollTop - prevBox.clientHeight > 80 ? prevBox.scrollTop : null;
  const find = same && $('#ch-findbar') && !$('#ch-findbar').hidden ? { q: $('#ch-find-q').value, focus: document.activeElement === $('#ch-find-q') } : null;
  state.current = id;
  document.querySelector('.layout').classList.add('has-chat');
  const { conversation: c, contact, messages, can_act, pinned } = await api(`/api/conversations/${id}`);
  state.pinned = !!pinned;
  const firstId = messages.length ? messages[0].id : Infinity;
  state.older = (state.older || []).filter((m) => m.id < firstId);
  if (!same) state.olderEnd = messages.length < 50;
  state.contact = contact; state.msgs = [...state.older, ...messages];
  state.canAct = can_act;
  state.conv = c;
  // topo em uma linha, como no WhatsApp (Djalma, 12/12): foto + nome e um subtítulo curto; protocolo e chamado viram
  // etiquetas; à direita o status (pílula), Encerrar, Transferir e o menu ⋯ com o resto
  const live = c.status !== 'closed' && c.status !== 'bot';
  // 2ª via só para quem tem cadastro no ERP e boleto que pode receber (proprietário ou responsável financeiro com o
  // telefone do cadastro): o item do menu entra depois que o ERP confirma; sem cadastro ou sem boleto, não aparece
  const chargesCheck = can_act && (c.status === 'open' || c.status === 'pending') && !!contact.erp_person_id;
  const mi = (act, ic, label, extra = '') => `<button type="button" role="menuitem" data-act="${act}"${extra}>${ico(ic)}${label}</button>`;
  const menu = [];
  // Transferir e Encerrar ficam à vista na tela larga; na estreita (celular, tablet com painel) vão para o menu
  if (can_act && live) menu.push(mi('transfer', 'transfer', 'Transferir', ' class="ch-narrow"'), mi('close', 'done', 'Encerrar', c.status === 'pending' ? '' : ' class="ch-narrow"'));
  if (can_act && c.status !== 'closed') menu.push(mi('note', 'note', 'Nota interna'));
  if (can_act && c.status !== 'bot') menu.push(mi('schedule', 'clock', 'Agendar mensagem'));
  if (chargesCheck) menu.push('<span id="charges-slot" hidden></span>');
  if (c.helpdesk_ticket_id && c.helpdesk_url) menu.push(`<a role="menuitem" href="${esc(c.helpdesk_url)}" target="_blank" rel="noopener">${ico('ticket')}Ver chamado no SAC</a>`);
  else if (can_act && c.status !== 'bot' && !c.helpdesk_ticket_id) menu.push(mi('ticket', 'ticket', 'Abrir chamado no SAC'));
  menu.push('<hr>', mi('pin', 'pin', state.pinned ? 'Desafixar conversa' : 'Fixar conversa'), mi('find', 'search', 'Pesquisar na conversa', ' class="ch-find-mi"'), mi('copy-proto', 'copy', 'Copiar protocolo'), mi('contact', 'user', 'Dados do contato'));
  const sub = [fmtPhone(contact.phone), sectorName(c.sector_id), c.assigned_user_id ? (state.users[c.assigned_user_id] || '#' + c.assigned_user_id).split(' (')[0] : ''].filter(Boolean).map(esc).join(' · ');
  const sacTag = c.helpdesk_protocol && c.helpdesk_protocol !== c.protocol ? proto(c.helpdesk_protocol) : (c.helpdesk_ticket_id ? 'SAC' : '');
  const tags = `<span class="ch-tags"><button type="button" class="ch-tag" data-act="copy-proto" title="Protocolo do atendimento (clique para copiar)">${esc(proto(c.protocol))}</button>${sacTag
    ? (c.helpdesk_url ? `<a class="ch-tag sac" href="${esc(c.helpdesk_url)}" target="_blank" rel="noopener" title="Chamado no SAC do Connect ERP (abrir)">${esc(sacTag)}</a>` : `<span class="ch-tag sac" title="Chamado no SAC do Connect ERP">${esc(sacTag)}</span>`) : ''}</span>`;
  const right = [];
  if (can_act && c.status !== 'bot') right.push(statusSelect(c));
  else right.push(`<span class="st-pill st-${c.status}"><i></i>${esc(statusText(c))}</span>`);
  if (can_act && c.status === 'pending') right.push('<button type="button" class="primary" data-act="accept">Aceitar</button>');
  else if (can_act && live) right.push('<button type="button" class="ch-close-btn ch-wide" data-act="close">Encerrar</button>');
  if (can_act && live) right.push(`<button type="button" class="gp-icon ch-wide" data-act="transfer" title="Transferir" aria-label="Transferir">${ico('transfer')}</button>`);
  right.push(`<button type="button" class="gp-icon ch-find-btn" data-act="find" title="Pesquisar na conversa" aria-label="Pesquisar na conversa">${ico('search')}</button>`);
  right.push(`<button type="button" class="gp-icon" id="ch-more" aria-haspopup="menu" aria-expanded="false" aria-label="Mais opções" title="Mais opções">${ico('more')}</button>
        <div class="gp-menu ch-menu" id="ch-menu" role="menu" hidden>${menu.join('')}</div>`);
  $('#chat').innerHTML = `
    <div class="chat-head ch-head">
      <button type="button" class="gp-icon ch-back" data-act="back" aria-label="Voltar para a lista">${ico('back')}</button>
      <button type="button" class="ch-who" data-act="contact" title="Dados do contato">
        ${avatar(initials(contact.name || contact.phone), photoUrl('contato', contact.id, contact.photo_at))}
        <span class="ch-who-txt"><b>${esc(contact.name || fmtPhone(contact.phone))}</b><small>${sub}</small></span>
      </button>
      ${tags}
      <div class="ch-actions">${right.join('')}</div>
    </div>
    <div class="gp-findbar" id="ch-findbar" hidden>
      <input type="search" id="ch-find-q" placeholder="Pesquisar mensagens nesta conversa" aria-label="Pesquisar mensagens nesta conversa" autocomplete="off">
      <button type="button" class="link" id="ch-find-close" aria-label="Fechar pesquisa">✕</button>
      <ul class="gp-found" id="ch-found" hidden></ul>
    </div>
    <div class="msgs" id="msgs">${state.olderEnd ? '' : '<div class="ck-older" id="ck-older">Role para cima para ver as mais antigas</div>'}${state.msgs.map(renderMsg).join('')}</div>
    ${can_act && (c.status === 'open' || c.status === 'pending')
      ? composerHtml({ placeholder: 'Digite uma mensagem', extra: '<ul id="quick-pick" class="quick-pick" hidden></ul>' })
      : `<div class="banner">${c.status === 'closed' ? 'Atendimento encerrado.' : c.status === 'bot' ? 'O cliente ainda está escolhendo o setor.' : 'Somente leitura.'}</div>`}`;
  const box = $('#msgs');
  box.scrollTop = keepScroll ?? box.scrollHeight;
  box.addEventListener('scroll', () => { if (box.scrollTop < 120) loadOlder(); }, { passive: true });
  if (find) { $('#ch-findbar').hidden = false; $('#ch-find-q').value = find.q; if (find.focus) $('#ch-find-q').focus(); }
  if (draft && $('#reply')) {
    $('#reply').value = draft.text;
    if (draft.focus) { $('#reply').focus(); $('#reply').selectionStart = $('#reply').selectionEnd = draft.pos; }
  }
  if (state.attach && $('#reply')) { const f = state.attach; pickAttach(f, draft ? !draft.focus : true); }
  if (voice.on) { if ($('#composer')) voice.attach(); else voice.cancel(); }
  wireVoice(box);
  paintReplying();
  syncComposer('', !!state.attach);
  renderContact(contact, c);
  if (chargesCheck) showChargesButton(c.id, contact.erp_person_id);
  state.ctx = { nome: contact.name || '', protocolo: proto(c.helpdesk_protocol || c.protocol), setor: sectorName(c.sector_id), atendente: (state.me.name || '').split(' (')[0] };
  state.readLater = (c.unread > 0 || Number(c.transfer_pending)) && can_act && document.hidden ? id : null;
  if ((c.unread > 0 || Number(c.transfer_pending)) && can_act && !document.hidden) api(`/api/conversations/${id}/read`, { method: 'POST' }).catch(() => {});
  document.querySelectorAll('#conversations li').forEach((li) => li.classList.toggle('active', li.dataset.id == id));
}

// formatação do WhatsApp (*negrito*, _itálico_, ~riscado~, ```monoespaçado```): mostra como o celular mostra
const WA_FMT = [['```', 'code'], ['*', 'b'], ['_', 'i'], ['~', 's']];
const reEsc = (t) => t.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
function waFormat(html) {
  return WA_FMT.reduce((out, [mk, tag]) => {
    const m = reEsc(mk);
    const re = new RegExp(`(^|[\\s(>"'])${m}(?=\\S)([^\\n]*?\\S)${m}(?=$|[\\s.,!?;:)<"'])`, 'g');
    return out.replace(re, `$1<${tag}>$2</${tag}>`);
  }, html);
}
const waPlain = (t) => String(t || '').replace(/(^|[\s(])(```|[*_~])(?=\S)([^\n]*?\S)\2(?=$|[\s.,!?;:)])/g, '$1$3');

function renderMsg(m) {
  const who = m.author_user_id ? `<b>${esc(state.users[m.author_user_id] || '')}</b><br>` : '';
  const ack = m.direction === 'out' ? ackHtml(m.ack) : '';
  if (m.type === 'call') {
    // ligação recusada (1.22.0): balão como o "Ligação perdida" do WhatsApp
    return `<div class="msg in is-call" data-id="${m.id}"><span class="ck-call">${esc(m.body)}</span><small class="meta">O cliente recebeu o aviso de que este número só atende por mensagem.</small><time>${hhmm(m.created_at)}</time></div>`;
  }
  if (m.type === 'jack') {
    return `<div class="sys-hint" title="Os termos que levaram à sugestão ficam no registro do supervisor">${esc(m.body)} · ${hhmm(m.created_at)}</div>`;
  }
  const time = `<time>${m.starred ? `<span class="ck-star" title="Favorita">${ico('star')}</span>` : ''}${m.edited ? '<span class="ck-edited">editada</span> ' : ''}${hhmm(m.created_at)} ${ack}</time>`;
  if (m.deleted) {
    return `<div class="msg ${m.direction} is-deleted" data-id="${m.id}"><span class="ck-deleted">🚫 ${m.direction === 'out' ? 'Você apagou esta mensagem' : 'O cliente apagou esta mensagem'}</span>${time}</div>`;
  }
  const label = m.direction === 'internal' ? (m.type === 'transfer' ? '🔀 ' : m.type === 'status' ? '🔁 ' : m.type === 'resolution' ? '✅ ' : '📝 ') : m.type === 'rating' ? '<span class="rating-tag">⭐ Avaliação</span> ' : m.type === 'sac_reply' ? '<span class="rating-tag" title="Resposta da equipe no SAC do Connect ERP, enviada ao cliente">🎫 SAC</span> ' : '';
  const media = renderMedia(m);
  const voice = media.startsWith('<div class="vb"');
  const text = voice || (media && m.type === 'document' && m.direction === 'in') ? '' : m.type === 'location' ? locationHtml(m.body) : waFormat(esc(m.body));
  const sticker = isSticker(m.type, m.media_mime, m.body) && media.startsWith('<img'); // documento recebido: o corpo é o nome
  const quote = m.reply_to ? `<blockquote class="ck-quote" data-goto="${m.reply_to.id}"><b>${m.reply_to.direction === 'out' ? 'Você' : esc(state.contact?.name || 'Cliente')}</b>${m.reply_to.body === null && m.reply_to.type === 'text' ? '<i>Mensagem apagada</i>' : esc(waPlain(m.reply_to.body || ({ image: '📷 Foto', audio: '🎤 Áudio', video: '🎬 Vídeo', document: '📄 Documento' }[m.reply_to.type] || '')).slice(0, 160))}</blockquote>` : '';
  const menu = m.direction !== 'internal' && m.type !== 'call_notice' ? menuButton() : ''; // aviso de ligação: a Evolution enviou, não dá para responder/apagar
  return `<div class="msg ${m.direction}${media ? ' has-media' : ''}${voice ? ' is-voice' : ''}${sticker ? ' is-sticker' : ''}" data-id="${m.id}">${menu}${m.forwarded ? '<span class="ck-fwd">↪ Encaminhada</span>' : ''}${m.direction === 'internal' ? who : ''}${quote}${label}${media}${text}${time}${reactionsHtml(m.reaction_in ? { [m.reaction_in]: 1 } : null, m.reaction_out)}</div>`;
}
const kb = (n) => (n > 1048576 ? `${(n / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(n / 1024))} KB`);
function renderMedia(m) {
  if (!m.media_path) return '';
  if (m.media_path.startsWith('failed:')) return '<div class="media-off">⚠ Arquivo indisponível no WhatsApp</div>';
  if (!m.media_path.startsWith('media/')) return '<div class="media-off">⏳ Baixando arquivo…</div>';
  const url = `/media/${m.id}`;
  if (isSticker(m.type, m.media_mime, m.body)) return `<img class="media-sticker" src="${url}" alt="Figurinha" loading="lazy">`;
  if (m.type === 'image') return `<a href="${url}" target="_blank" rel="noopener"><img class="media-img" src="${url}" alt="${esc(m.media_name || 'imagem')}" loading="lazy"></a>`;
  // Áudio de voz do WhatsApp é Ogg/Opus: o Safari (Mac e iPad) pode não tocar, então ele cai na cópia em M4A
  if (m.type === 'audio') {
    // balão de áudio igual ao do WhatsApp: foto de quem mandou, play, onda e duração
    const av = m.direction === 'in'
      ? avatar(initials(state.contact?.name || state.contact?.phone), photoUrl('contato', state.contact?.id, state.contact?.photo_at))
      : avatar(initials(state.users[m.author_user_id] || 'Connect'), '');
    return voiceBubble(url, m.media_mime, av);
  }
  if (m.type === 'video') return `<video class="media-video" controls preload="metadata" src="${url}"></video>`;
  const ext = (m.media_name || '').split('.').pop().toUpperCase().slice(0, 4) || 'ARQ';
  return `<a class="media-doc" href="${url}" target="_blank" rel="noopener"><span>${esc(ext)}</span><b>${esc(m.media_name || 'arquivo')}</b><small>${m.media_size ? kb(m.media_size) : ''}</small></a>`;
}

// ------------------------------------------------------------ painel do contato
const tagById = (id) => (state.tags || []).find((t) => t.id == id);
const tagChip = (t, extra = '') => `<span class="chip" style="--c:${esc(t.color)}"${extra}>${esc(t.name)}</span>`;
const tagChips = (ids) => ids.map(tagById).filter(Boolean).map((t) => tagChip(t)).join('');
const fmtPhone = (p) => { const m = String(p).match(/^55(\d{2})(\d{4,5})(\d{4})$/); return m ? `(${m[1]}) ${m[2]}-${m[3]}` : p; };
const relLabel = { owner: 'Proprietário', tenant: 'Inquilino', resident: 'Morador', financial: 'Responsável financeiro' };
const convStatus = { bot: 'Triagem', pending: 'Na fila', open: 'Em atendimento', closed: 'Encerrado' };

async function renderContact(contact, c) {
  let d = {};
  try { d = JSON.parse(contact.erp_snapshot || 'null') || {}; } catch {}
  const panel = await api(`/api/conversations/${c.id}/panel`).catch(() => null);
  if (state.current != c.id) return; // trocou de conversa enquanto carregava
  state.panel = { contact, conv: c, ...(panel || {}) };
  const info = [
    ['Telefone', fmtPhone(contact.phone)],
    ['Condomínio', d.condominio], ['Unidade', d.unidade], ['Vínculo', relLabel[d.vinculo] || d.vinculo], ['E-mail', d.email],
  ].filter(([, v]) => v);
  const tags = (panel?.tags || []).map((t) => tagChip(t)).join('');
  const notes = (panel?.notes || []).map((n) => `
    <li><p>${esc(n.body)}</p><small>${esc((n.user_name || '').split(' (')[0])} · ${hhmm(n.created_at)}
      ${n.user_id == state.me.id || canManageQuick() ? `<button type="button" class="link" data-delnote="${n.id}">apagar</button>` : ''}</small></li>`).join('');
  $('#contact-panel').innerHTML = `
    <div class="cp-head">${avatar(initials(contact.name), photoUrl('contato', contact.id, contact.photo_at), '')}
      <div><b>${esc(contact.name || 'Sem nome')}</b>
      ${contact.erp_person_id ? `<span class="badge-ok">${esc(relLabel[d.vinculo] || 'Cadastro no ERP')}</span>` : '<span class="badge-off">Não identificado no ERP</span>'}
      ${!contact.erp_person_id && state.canAct ? '<button type="button" class="link" id="erp-register" title="A pessoa se identificou: cadastre no Connect ERP">Cadastrar no ERP</button>' : ''}</div></div>
    <section><h4>Informações</h4><dl>${info.map(([k, v]) => `<dt>${esc(k)}</dt><dd>${esc(v)}</dd>`).join('')}
      <dt>Protocolo</dt><dd>${protoHtml(c)}${c.helpdesk_ticket_id && c.helpdesk_url ? ` <a href="${esc(c.helpdesk_url)}" target="_blank" rel="noopener">acompanhar</a>` : ''}</dd>
      ${panel?.sac ? `<dt>No SAC</dt><dd><span class="st st-sac">${esc(panel.sac.label || panel.sac.status)}</span>${panel.sac.last_reply_at ? ` <small class="meta">última resposta ${esc(hhmm(panel.sac.last_reply_at))}</small>` : ''}</dd>` : ''}</dl>
      <div class="cp-tags"><span class="dt">Etiquetas</span><div>${tags}<button type="button" class="chip-add" id="tag-edit" title="Etiquetas do contato">+</button></div></div>
      <div id="tag-picker" class="tag-picker" hidden></div></section>
    <section id="cp-starred-box" hidden><h4>Mensagens favoritas</h4><ul class="cp-starred" id="cp-starred"></ul></section>
    <section><h4>Protocolos desta pessoa</h4><div id="cp-hist-box">${histHtml(panel)}</div></section>
    <section><h4>Notas do contato</h4>
      <form id="cnote-form" class="cnote-form"><textarea id="cnote" rows="2" maxlength="1000" placeholder="Ex.: prefere contato depois das 18h"></textarea><button>Salvar</button></form>
      <ul class="cp-notes">${notes}</ul></section>`;
  if (state.pickerOpen === c.id) { $('#tag-picker').hidden = false; renderTagPicker(); }
  renderStarred();
}
// favoritas da pessoa nesta conversa (1.20.0): clique leva até a mensagem
async function renderStarred() {
  const conv = state.current;
  const r = await api(`/api/conversations/${conv}/starred`).catch(() => null);
  const box = $('#cp-starred-box');
  if (!box || conv !== state.current || !r) return;
  box.hidden = !r.messages.length;
  $('#cp-starred').innerHTML = r.messages.map((m) => `<li data-star-go="${m.id}" title="Ir até a mensagem"><span class="ck-star">${ico('star')}</span>
    <span>${esc(waPlain(m.body || ({ image: '📷 Foto', audio: '🎤 Áudio', video: '🎬 Vídeo', document: '📄 Documento' }[m.type] || '')).slice(0, 90))}</span><time>${hhmm(m.created_at)}</time></li>`).join('');
}
document.addEventListener('click', (e) => { const li = e.target.closest('[data-star-go]'); if (li) { document.querySelector('.layout').classList.remove('show-side'); jumpTo(Number(li.dataset.starGo)); } });
// protocolos da pessoa, do mais novo para o mais antigo, 5 por página (o atual aparece marcado)
function histHtml(h) {
  if (!h?.history?.length) return '<p class="meta">Primeiro atendimento desta pessoa.</p>';
  // uma linha por protocolo: número · data · situação; o assunto aparece ao passar o mouse
  const items = h.history.map((x) => `
    <li${x.current ? ' class="current" aria-current="true" title="Atendimento aberto agora"' : ` data-open="${x.id}" title="${esc(x.subject || '')}"`}>
      <b>${esc(proto(x.protocol))}</b><time>${hhmm(x.created_at).split(',')[0]}</time><small class="st st-${x.status}">${convStatus[x.status]}</small></li>`).join('');
  const pager = h.history_pages > 1 ? `<nav class="cp-pager" aria-label="Páginas de protocolos">
      <button type="button" data-hpage="${h.history_page - 1}" ${h.history_page <= 1 ? 'disabled' : ''} aria-label="Mais novos">‹</button>
      <span>${h.history_page} de ${h.history_pages} · ${h.history_total} protocolos</span>
      <button type="button" data-hpage="${h.history_page + 1}" ${h.history_page >= h.history_pages ? 'disabled' : ''} aria-label="Mais antigos">›</button></nav>` : '';
  return `<ul class="cp-hist cp-proto">${items}</ul>${pager}${h.history_hidden > 0 ? `<p class="meta">+${h.history_hidden} em outros setores</p>` : ''}`;
}
document.addEventListener('click', async (e) => {
  const b = e.target.closest('[data-hpage]');
  if (!b || b.disabled || !state.current) return;
  try {
    const r = await api(`/api/conversations/${state.current}/history?pagina=${b.dataset.hpage}`);
    Object.assign(state.panel, { history: r.items, history_page: r.page, history_pages: r.pages, history_total: r.total, history_hidden: r.hidden });
    $('#cp-hist-box').innerHTML = histHtml(state.panel);
  } catch (err) { toast(err.message); }
});
function renderTagPicker() {
  const mine = (state.panel.tags || []).map((t) => t.id);
  const all = state.tags || [];
  $('#tag-picker').innerHTML = (all.length ? all.map((t) => `<label><input type="checkbox" value="${t.id}" ${mine.includes(t.id) ? 'checked' : ''}> ${tagChip(t)}</label>`).join('')
    : '<p class="meta">Nenhuma etiqueta cadastrada.</p>')
    + (canManageQuick() ? '<button type="button" class="link" id="tags-manage">Gerenciar etiquetas</button>' : '');
}
document.addEventListener('click', async (e) => {
  if (e.target.id === 'tag-edit') {
    const p = $('#tag-picker'); p.hidden = !p.hidden;
    state.pickerOpen = p.hidden ? null : state.panel.conv.id;
    if (!p.hidden) renderTagPicker();
    return;
  }
  if (e.target.id === 'tags-manage') { openTagsDialog(); return; }
  const open = e.target.closest('[data-open]');
  if (open) { openConversation(open.dataset.open).catch((err) => toast(err.message)); return; }
  const del = e.target.dataset.delnote;
  if (del && await confirmar('Apagar esta nota?', { ok: 'Apagar', perigo: true })) {
    try { await api(`/api/conversations/${state.current}/contact-notes/${del}/delete`, { method: 'POST' }); renderContact(state.panel.contact, state.panel.conv); } catch (err) { toast(err.message); }
  }
});
document.addEventListener('change', async (e) => {
  if (!e.target.closest('#tag-picker')) return;
  const ids = [...document.querySelectorAll('#tag-picker input:checked')].map((i) => Number(i.value));
  try {
    state.panel.tags = await api(`/api/conversations/${state.current}/tags`, { method: 'POST', body: { tag_ids: ids } });
    const { contact, conv } = state.panel; await renderContact(contact, conv); loadList();
  } catch (err) { toast(err.message); e.target.checked = !e.target.checked; }
});
document.addEventListener('submit', async (e) => {
  if (e.target.id !== 'cnote-form') return;
  e.preventDefault();
  const body = $('#cnote').value.trim(); if (!body) return;
  try { await api(`/api/conversations/${state.current}/contactnotes`, { method: 'POST', body: { body } }); renderContact(state.panel.contact, state.panel.conv); }
  catch (err) { toast(err.message); }
});

// cadastro de etiquetas (supervisor e gerentes)
async function loadTags() {
  state.tags = (await api('/api/tags')).map((t) => ({ ...t, id: Number(t.id) }));
  const sel = $('#tag-filter');
  if (sel) sel.innerHTML = '<option value="">Todas as etiquetas</option>' + state.tags.map((t) => `<option value="${t.id}" ${state.tagFilter == t.id ? 'selected' : ''}>${esc(t.name)}</option>`).join('');
}
const TAG_COLORS = ['#12804A', '#C9A227', '#2F6FDE', '#C2410C', '#B42318', '#7A3EC8', '#0E7490', '#5F6B66'];
function renderTagsDialog() {
  $('#tags-list').innerHTML = (state.tags || []).map((t) => `<li>${tagChip(t)} <small>${t.contacts} contato(s)</small>
    <span><button type="button" data-tedit="${t.id}">Editar</button><button type="button" data-tdel="${t.id}">Excluir</button></span></li>`).join('')
    || '<li class="empty">Nenhuma etiqueta ainda.</li>';
}
async function openTagsDialog() { await loadTags(); renderTagsDialog(); tagForm(null); $('#tags-dialog').showModal(); }
function tagForm(t) {
  $('#tag-id').value = t?.id || ''; $('#tag-name').value = t?.name || '';
  const color = (t?.color || TAG_COLORS[0]).toUpperCase();
  const custom = !TAG_COLORS.includes(color);
  $('#tag-colors').innerHTML = TAG_COLORS.map((c) => `<label style="--c:${c}" title="${c}"><input type="radio" name="tag-color" value="${c}" ${c === color ? 'checked' : ''}><span></span></label>`).join('')
    + `<label class="custom${custom ? ' on' : ''}" style="--c:${custom ? color : 'transparent'}" title="Escolher outra cor"><input type="color" id="tag-custom" value="${custom ? color.toLowerCase() : '#12804a'}" aria-label="Escolher outra cor"><i></i></label>`
    + `<input class="tag-hex" id="tag-hex" value="${color}" maxlength="7" aria-label="Código da cor" title="Código da cor (ex.: #12804A)">`;
  tagPreview();
  $('#tag-save').textContent = t ? 'Salvar' : 'Criar etiqueta';
}
// cor da etiqueta: as sugeridas, o seletor livre ou o código (#RRGGBB)
function tagColor() {
  const custom = $('#tag-colors .custom');
  return custom.classList.contains('on') ? $('#tag-custom').value.toUpperCase() : document.querySelector('input[name=tag-color]:checked')?.value;
}
function setCustomColor(hex) {
  document.querySelectorAll('input[name=tag-color]').forEach((r) => { r.checked = r.value === hex; });
  const preset = TAG_COLORS.includes(hex);
  const custom = $('#tag-colors .custom');
  custom.classList.toggle('on', !preset);
  custom.style.setProperty('--c', preset ? 'transparent' : hex);
  if (!preset) $('#tag-custom').value = hex.toLowerCase();
  tagPreview();
}
function tagPreview() {
  const c = tagColor() || TAG_COLORS[0];
  if (document.activeElement !== $('#tag-hex')) $('#tag-hex').value = c;
  let p = $('#tag-preview');
  if (!p) { $('#tag-colors').insertAdjacentHTML('afterend', '<div class="tag-preview" id="tag-preview"></div>'); p = $('#tag-preview'); }
  p.innerHTML = `Prévia: ${tagChip({ name: $('#tag-name').value.trim() || 'Etiqueta', color: c })}`;
}
$('#tag-colors').addEventListener('input', (e) => {
  if (e.target.id === 'tag-custom') setCustomColor(e.target.value.toUpperCase());
  if (e.target.id === 'tag-hex') { const v = e.target.value.trim().toUpperCase(); if (/^#[0-9A-F]{6}$/.test(v)) setCustomColor(v); }
});
$('#tag-colors').addEventListener('change', (e) => { if (e.target.name === 'tag-color') setCustomColor(e.target.value); });
$('#tag-name').addEventListener('input', tagPreview);
$('#nav-tags')?.addEventListener('click', (e) => { e.preventDefault(); openTagsDialog(); });
$('#tags-close').addEventListener('click', () => $('#tags-dialog').close());
$('#tags-dialog').addEventListener('close', () => { if (state.panel) renderContact(state.panel.contact, state.panel.conv); loadList(); });
$('#tags-list').addEventListener('click', async (e) => {
  const ed = e.target.dataset.tedit; const del = e.target.dataset.tdel;
  if (ed) tagForm(state.tags.find((t) => t.id == ed));
  if (del && await confirmar('Excluir esta etiqueta? Ela sai de todos os contatos.', { ok: 'Excluir', perigo: true })) {
    try { await api(`/api/tags/${del}/delete`, { method: 'POST' }); await loadTags(); renderTagsDialog(); } catch (err) { toast(err.message); }
  }
});
$('#tag-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const id = $('#tag-id').value;
  try {
    await api(id ? `/api/tags/${id}` : '/api/tags', { method: 'POST', body: { name: $('#tag-name').value, color: tagColor() } });
    await loadTags(); renderTagsDialog(); tagForm(null);
  } catch (err) { toast(err.message); }
});
$('#tag-filter')?.addEventListener('change', (e) => { state.tagFilter = e.target.value; loadList(); });

// ------------------------------------------------------------ ações
document.addEventListener('click', async (e) => {
  const li = e.target.closest('#conversations li[data-id]');
  if (li) return openConversation(li.dataset.id);
  const tab = e.target.closest('#tabs button');
  if (tab) {
    document.querySelectorAll('#tabs button').forEach((b) => b.classList.toggle('active', b === tab));
    state.tab = tab.dataset.tab; state.search = ''; $('#search').value = '';
    return loadList();
  }
  if (e.target.classList?.contains('layout') && e.target.classList.contains('show-side')) { e.target.classList.remove('show-side'); return; }
  if (e.target.closest('#ch-more')) { chMenu(); return; }
  if (!e.target.closest('#ch-menu')) chMenu(false);
  const act = e.target.closest('[data-act]')?.dataset.act;
  if (act && e.target.closest('#ch-menu')) chMenu(false);
  if (act === 'back') { document.querySelector('.layout').classList.remove('has-chat', 'show-side'); return; }
  if (act === 'contact') { showSide(); return; }
  if (act === 'find') { openFind(); return; }
  if (act === 'pin') {
    try { const r = await api(`/api/conversations/${state.current}/pin`, { method: 'POST', body: { on: !state.pinned } }); state.pinned = r.pinned; flash(r.pinned ? 'Conversa fixada no topo' : 'Conversa desafixada'); loadList(); openConversation(state.current); }
    catch (err) { toast(err.message); }
    return;
  }
  if (act === 'copy-proto') { if (state.conv && await copyText(proto(state.conv.protocol))) flash('Protocolo copiado'); return; }
  if (act === 'schedule') { location.href = `/agendamentos?c=${state.current}&voltar=1`; return; }
  if (!act || !state.current) return;
  try {
    if (act === 'accept') await api(`/api/conversations/${state.current}/accept`, { method: 'POST' });
    if (act === 'note') {
      const note = await perguntar('Nota interna', { texto: 'O cliente não vê.', multilinha: true });
      if (note) await api(`/api/conversations/${state.current}/notes`, { method: 'POST', body: { note } });
    }
    if (act === 'transfer') {
      $('#transfer-sector').innerHTML = state.sectors.map((s) => `<option value="${s.id}">${esc(s.name)}</option>`).join('');
      $('#transfer-note').value = ''; $('#transfer-count').textContent = '0/500';
      $('#transfer-history').checked = true;
      document.querySelector('input[name=xfer-mode][value=sector]').checked = true;
      fillTransferUsers(); toggleTransferMode();
      $('#transfer-dialog').showModal();
      return;
    }
    if (act === 'close') { $('#close-resolution').value = ''; $('#close-dialog').showModal(); return; }
    if (act === 'charges') { await openCharges(); return; }
    if (act === 'ticket') {
      // começa com o que o cliente escreveu: a primeira linha vira o assunto, as últimas mensagens a descrição
      const said = [...document.querySelectorAll('#msgs .msg.in')].map((m) => m.childNodes[0]?.textContent?.trim() || '').filter(Boolean);
      $('#ticket-subject').value = (said[0] || '').split('\n')[0].slice(0, 120);
      $('#ticket-desc').value = said.slice(-5).join('\n');
      const conv = state.conv || {};
      $('#ticket-proto').textContent = proto(conv.protocol);
      $('#ticket-sector').innerHTML = state.sectors.map((s) => `<option value="${s.id}"${s.id == conv.sector_id ? ' selected' : ''}>${esc(s.name)}</option>`).join('');
      $('#ticket-dialog').showModal(); $('#ticket-subject').focus();
      return;
    }
    await openConversation(state.current); loadList();
  } catch (err) { toast(err.message); }
});

// menu ⋯ do topo da conversa (como o dos grupos)
function chMenu(open) {
  const m = $('#ch-menu'); const b = $('#ch-more'); if (!m) return;
  const on = open ?? m.hidden; m.hidden = !on; b.setAttribute('aria-expanded', on ? 'true' : 'false');
  if (on) m.querySelector('button,a')?.focus();
}
document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && $('#ch-menu') && !$('#ch-menu').hidden) { chMenu(false); $('#ch-more').focus(); } });
// Dados do contato: na tela larga o painel já está à direita (só pisca); no tablet ele fica embaixo da conversa
// (rola até ele e pisca); no celular abre por cima da conversa
function showSide() {
  const lay = document.querySelector('.layout');
  if (matchMedia('(max-width:600px)').matches) { lay.classList.add('show-side'); return; }
  const side = $('#side');
  if (lay.classList.contains('side-min')) setSideMin(false);
  if (side.offsetTop > $('#chat').offsetTop + 10) side.scrollIntoView({ behavior: matchMedia('(prefers-reduced-motion:reduce)').matches ? 'auto' : 'smooth', block: 'start' });
  else side.scrollTop = 0;
  side.classList.remove('ch-flash'); void side.offsetWidth; side.classList.add('ch-flash');
}
// tablet (dados embaixo): ao abrir outra conversa, a área de atendimento volta para o topo
document.addEventListener('click', (e) => {
  if (e.target.closest('#conversations li[data-id], #side [data-open]')) document.querySelector('.layout').scrollTop = 0;
}, true);
$('#side-close')?.addEventListener('click', () => document.querySelector('.layout').classList.remove('show-side'));
// PC com 3 colunas (1.26.0): os dados do contato recolhem deslizando para a direita e ficam numa mini barra;
// a escolha fica guardada neste navegador. No tablet (dados embaixo) e no celular (gaveta) o botão não aparece.
function setSideMin(on) {
  document.querySelector('.layout').classList.toggle('side-min', on);
  const b = $('#side-toggle'); const t = on ? 'Abrir dados do contato' : 'Recolher dados do contato';
  b.setAttribute('aria-expanded', on ? 'false' : 'true'); b.title = t; b.setAttribute('aria-label', t);
  try { localStorage.setItem('talk.side', on ? '1' : '0'); } catch (e) { /* navegador sem armazenamento */ }
}
try { if (localStorage.getItem('talk.side') === '1') setSideMin(true); } catch (e) { /* idem */ }
$('#side-toggle')?.addEventListener('click', (e) => { e.stopPropagation(); setSideMin(!document.querySelector('.layout').classList.contains('side-min')); });
// com o painel recolhido, clicar em qualquer ponto da mini barra abre de novo
$('#side').addEventListener('click', (e) => {
  const lay = document.querySelector('.layout');
  if (lay.classList.contains('side-min') && getComputedStyle($('#side-toggle')).display !== 'none') { e.preventDefault(); setSideMin(false); }
});

// mudança de status pelo seletor do topo da conversa
$('#chat').addEventListener('change', async (e) => {
  const sel = e.target.closest('#status-select');
  if (!sel || !state.current) return;
  const to = sel.value;
  if (to === 'closed') { sel.value = sel.dataset.cur; $('#close-resolution').value = ''; $('#close-dialog').showModal(); return; }
  try {
    await api(`/api/conversations/${state.current}/status`, { method: 'POST', body: { status: to } });
  } catch (err) { toast(err.message); }
  await openConversation(state.current); loadList();
});
// botão "Enviar 2ª via do boleto": pergunta ao ERP se há boleto que pode sair para este contato. A resposta fica
// guardada por 2 minutos por conversa, para a atualização em tempo real não consultar o ERP a cada mensagem.
const chargesCache = new Map();
async function showChargesButton(convId, personId) {
  const key = `${convId}:${personId}`;
  let hit = chargesCache.get(key);
  if (!hit || Date.now() - hit.at > 120000) {
    let ok = false;
    try { const r = await api(`/api/conversations/${convId}/charges`); ok = !!r.available && r.charges.length > 0; } catch {}
    hit = { ok, at: Date.now() };
    chargesCache.set(key, hit);
  }
  const slot = $('#charges-slot');
  if (!hit.ok || state.current != convId || !slot) return;
  slot.outerHTML = `<button type="button" role="menuitem" data-act="charges" title="Buscar no Connect ERP a 2ª via do boleto e enviar ao cliente">${ico('boleto')}Enviar 2ª via do boleto</button>`;
}
// 2ª via do boleto: o ERP diz quais boletos podem sair; o atendente escolhe um e ele vai para o cliente
async function openCharges() {
  const list = $('#charges-list');
  list.innerHTML = '<li class="meta">Buscando no Connect ERP…</li>';
  $('#charges-pick').hidden = true;
  $('#charges-dialog').showModal();
  try {
    const r = await api(`/api/conversations/${state.current}/charges`);
    list.innerHTML = r.charges.length ? r.charges.map((b) => `<li class="charge">
        <div><b>${esc(b.reference)}</b> · vence ${esc(b.due)} · <b>${esc(b.amount)}</b>
        <div class="meta">${esc(b.condominium)}${b.unit ? ' · ' + esc(b.unit) : ''}${b.digitable_line ? '' : ' · sem linha digitável'}${b.pix_copy_paste ? ' · com Pix' : ''}${b.pdf_available ? ' · com PDF' : ' · sem PDF do banco'}</div></div>
        <button type="button" class="primary" data-charge="${b.id}">Enviar ao cliente</button></li>`).join('')
      : `<li class="meta">${esc(r.reason || 'Nenhum boleto em aberto.')}</li>`;
    $('#charges-pick').hidden = r.charges.length < 2;
  } catch (err) { list.innerHTML = `<li class="meta">${esc(err.message)}</li>`; }
}
$('#charges-list').addEventListener('click', async (e) => {
  const btn = e.target.closest('[data-charge]');
  if (!btn) return;
  btn.disabled = true;
  try {
    const r = await api(`/api/conversations/${state.current}/charges`, { method: 'POST', body: { charge_id: +btn.dataset.charge, pdf: $('#charges-pdf').checked } });
    $('#charges-dialog').close();
    if (r.warning) toast(r.warning); // sucesso aparece na própria conversa (texto e PDF)
    await openConversation(state.current); loadList();
  } catch (err) { btn.disabled = false; toast(err.message); }
});
$('#ticket-dialog').addEventListener('close', async () => {
  if ($('#ticket-dialog').returnValue !== 'ok') return;
  try {
    const c = await api(`/api/conversations/${state.current}/ticket`, { method: 'POST', body: { subject: $('#ticket-subject').value, description: $('#ticket-desc').value, sector_id: +$('#ticket-sector').value || null } });
    toast(`Chamado ${proto(c.helpdesk_protocol || c.protocol)} aberto no SAC, ligado à conversa ${proto(c.protocol)}.`);
    await openConversation(state.current); loadList();
  } catch (err) { toast(err.message); }
});
$('#transfer-dialog').addEventListener('close', async () => {
  if ($('#transfer-dialog').returnValue !== 'ok') return;
  try {
    const toUser = document.querySelector('input[name=xfer-mode]:checked').value === 'user' ? +$('#transfer-user').value || null : null;
    const opt = $('#transfer-user').selectedOptions[0];
    const sectorId = toUser ? +opt.dataset.sector : +$('#transfer-sector').value;
    await api(`/api/conversations/${state.current}/transfer`, { method: 'POST', body: {
      sector_id: sectorId, user_id: toUser, note: $('#transfer-note').value, keep_history: $('#transfer-history').checked } });
    loadList();
    // quem transferiu pode ter perdido o acesso (outro setor): nesse caso só fecha a conversa
    await openConversation(state.current).catch((err) => {
      if (err.status !== 403) throw err;
      state.current = null; $('#chat').innerHTML = '<div class="empty">Conversa transferida para outro setor.</div>'; $('#contact-panel').innerHTML = '';
    });
  } catch (err) { toast(err.message); }
});
// Trocar atendente: atendentes de todos os setores (menos eu), agrupados por setor
function fillTransferUsers() {
  const groups = state.sectors.map((s) => {
    const people = state.staff.filter((p) => p.sector_id == s.id && p.user_id != state.me.id);
    return people.length ? `<optgroup label="${esc(s.name)}">${people.map((p) => `<option value="${p.user_id}" data-sector="${s.id}">${esc(p.name)}</option>`).join('')}</optgroup>` : '';
  }).join('');
  $('#transfer-user').innerHTML = '<option value="">Selecione um atendente</option>' + groups;
}
function toggleTransferMode() {
  const user = document.querySelector('input[name=xfer-mode]:checked').value === 'user';
  $('#transfer-user').disabled = !user; $('#transfer-sector').disabled = user;
  $('#transfer-user').required = user;
}
document.querySelectorAll('input[name=xfer-mode]').forEach((r) => r.addEventListener('change', toggleTransferMode));
$('#transfer-note').addEventListener('input', (e) => { $('#transfer-count').textContent = `${e.target.value.length}/500`; });

$('#close-dialog').addEventListener('close', async () => {
  if ($('#close-dialog').returnValue !== 'ok') return;
  try {
    await api(`/api/conversations/${state.current}/close`, { method: 'POST', body: { resolution: $('#close-resolution').value } });
    await openConversation(state.current); loadList();
  } catch (err) { toast(err.message); }
});

document.addEventListener('submit', async (e) => {
  if (e.target.id === 'composer') {
    e.preventDefault();
    if (voice.on) return voice.send();
    const text = $('#reply').value.trim();
    if (state.attach) return sendAttach(text);
    if (!text) return voice.start(); // campo vazio: o botão é o microfone, como no WhatsApp
    const replyTo = state.replyTo;
    const conv = state.current;
    $('#reply').value = ''; state.replyTo = null; paintReplying(); syncComposer('');
    // 1.18.6: o balão aparece na hora com o reloginho, como no WhatsApp; o tempo real troca pelo de verdade
    const temp = optimisticBubble(text, replyTo);
    try { await api(`/api/conversations/${conv}/reply`, { method: 'POST', body: { text, reply_to: replyTo } }); scheduleRefresh(conv); }
    catch (err) { temp?.remove(); toast(err.message); if (state.current === conv) { $('#reply').value = text; state.replyTo = replyTo; paintReplying(); syncComposer(''); } }
  }
  if (e.target.id === 'search-form') { e.preventDefault(); state.search = $('#search').value.trim(); loadList(); }
});
document.addEventListener('keydown', (e) => {
  if (e.target.id === 'reply' && quickPickKey(e)) return;
  if (e.target.id === 'reply' && e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); if (e.target.value.trim() || state.attach) e.target.form.requestSubmit(); } // Enter envia, Shift+Enter quebra a linha
});

// ------------------------------------------------------------ arquivos
const MAX_FILE = 16 * 1024 * 1024;
function pickAttach(file, noFocus = false) {
  if (!file) return;
  if (file.size > MAX_FILE) { toast('Arquivo maior que 16 MB.'); return; }
  state.attach = file;
  const chip = $('#attach-chip');
  chip.innerHTML = `📎 <b>${esc(file.name)}</b> <small>${kb(file.size)}</small> <button type="button" id="attach-clear" title="Remover">✕</button>`;
  chip.hidden = false;
  $('#reply').placeholder = file.type.startsWith('audio/') ? 'Áudio não leva legenda. Enter envia.' : 'Legenda (opcional). Enter envia o arquivo.';
  syncComposer('', true);
  if (!noFocus) $('#reply').focus();
}
function clearAttach() {
  state.attach = null;
  if ($('#attach-chip')) { $('#attach-chip').hidden = true; $('#attach-chip').innerHTML = ''; }
  if ($('#attach-input')) $('#attach-input').value = '';
  if ($('#reply')) { $('#reply').placeholder = 'Digite uma mensagem'; syncComposer('', false); }
}
async function sendAttach(caption) {
  const fd = new FormData();
  fd.append('file', state.attach);
  if (caption) fd.append('caption', caption);
  const btn = $('#send-btn'); btn.disabled = true;
  try {
    const res = await fetch(`/api/conversations/${state.current}/attach`, { method: 'POST', headers: { 'X-CSRF': csrf }, body: fd });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || (res.status === 413 ? 'Arquivo grande demais.' : 'Erro ao enviar o arquivo.'));
    clearAttach(); $('#reply').value = '';
    await openConversation(state.current);
  } catch (err) { toast(err.message); btn.disabled = false; }
}
document.addEventListener('change', (e) => {
  if (e.target.id === 'attach-input' || e.target.id === 'media-input') pickAttach(e.target.files[0]);
});
document.addEventListener('click', (e) => {
  if (e.target.id === 'attach-clear') clearAttach();
  if (e.target.id === 'search-clear') { state.search = ''; $('#search').value = ''; loadList(); }
});
// a busca do topo: apagar o texto (ou o "x" do campo) volta para a lista
$('#search').addEventListener('search', () => { if (!$('#search').value.trim() && state.search) { state.search = ''; loadList(); } });
// colar uma imagem (print) direto no campo de resposta
document.addEventListener('paste', (e) => {
  if (e.target.id !== 'reply') return;
  const f = [...(e.clipboardData?.files || [])][0];
  if (f) { e.preventDefault(); pickAttach(f); }
});
// arrastar um arquivo para a conversa
document.addEventListener('dragover', (e) => { if (e.target.closest?.('#chat') && $('#composer')) e.preventDefault(); });
document.addEventListener('drop', (e) => {
  if (!e.target.closest?.('#chat') || !$('#composer')) return;
  e.preventDefault(); pickAttach(e.dataTransfer.files[0]);
});

// ------------------------------------------------------------ áudio gravado (nota de voz), igual ao WhatsApp
// O microfone (o botão verde quando o campo está vazio) grava no navegador: onda ao vivo, tempo, lixeira, pausar e
// enviar. O servidor converte para Ogg/Opus e o cliente recebe como áudio de voz. Gravar exige https (regra do navegador).
const voice = new VoiceRecorder({
  barSel: '#rec-bar',
  aviso,
  onChange: (on) => { $('#composer')?.classList.toggle('is-rec', on); if (on && state.attach) clearAttach(); },
  onSend: async (blob, mime) => {
    const conv = state.current;
    const fd = new FormData();
    fd.append('file', blob, `audio.${recExt(mime)}`);
    fd.append('voice', '1');
    const res = await fetch(`/api/conversations/${conv}/attach`, { method: 'POST', headers: { 'X-CSRF': csrf }, body: fd });
    const data = await res.json().catch(() => ({}));
    if (!res.ok) throw new Error(data.error || (res.status === 413 ? 'Áudio grande demais.' : 'Erro ao enviar o áudio.'));
    if (state.current == conv) setTimeout(() => openConversation(conv).catch(() => {}), 0);
  },
});
document.addEventListener('click', (e) => { if (e.target.closest?.('#rec-bar')) voice.handle(e); });
// Enter envia o áudio, Esc descarta
document.addEventListener('keydown', (e) => {
  if (!voice.on || !$('#composer')) return;
  if (e.key === 'Escape') { e.preventDefault(); voice.cancel(); }
  else if (e.key === 'Enter' && !e.target.closest?.('button')) { e.preventDefault(); voice.send(); }
});

// ------------------------------------------------------------ mensagens rápidas
async function loadQuick() { state.quick = await api('/api/quick-messages'); return state.quick; }
const fillQuick = (body) => {
  const x = state.ctx || {};
  const first = (x.nome || '').trim().split(' ')[0] || '';
  return body.replace(/\{(primeiro_nome|nome|protocolo|setor|atendente)\}/g, (_, k) => (k === 'primeiro_nome' ? first : x[k] || ''))
    .replace(/ +([,!.?])/g, '$1').replace(/  +/g, ' ');
};
// "/termo" no começo do campo ou depois de um espaço/linha
const quickQuery = (ta) => { const m = ta.value.slice(0, ta.selectionStart).match(/(^|\s)\/([\w-]*)$/); return m ? m[2].toLowerCase() : null; };
function renderQuickPick() {
  const ta = $('#reply'); const pick = $('#quick-pick');
  if (!ta || !pick) return;
  const q = quickQuery(ta);
  // atalho que começa com o termo primeiro, depois atalho que contém, depois o texto
  const rank = (m) => (m.shortcut.startsWith(q) ? 0 : m.shortcut.includes(q) ? 1 : m.body.toLowerCase().includes(q) ? 2 : 9);
  const items = q === null ? [] : (state.quick || []).filter((m) => rank(m) < 9).sort((a, b) => rank(a) - rank(b)).slice(0, 8);
  pick.hidden = items.length === 0;
  pick.innerHTML = items.map((m, i) => `<li data-id="${m.id}" class="${i === 0 ? 'sel' : ''}"><b>/${esc(m.shortcut)}</b><span>${esc(fillQuick(m.body))}</span></li>`).join('');
}
function useQuick(id) {
  const m = (state.quick || []).find((x) => x.id == id); const ta = $('#reply');
  if (!m || !ta) return;
  const before = ta.value.slice(0, ta.selectionStart).replace(/\/[\w-]*$/, '');
  const text = fillQuick(m.body);
  ta.value = before + text + ta.value.slice(ta.selectionStart);
  ta.selectionStart = ta.selectionEnd = before.length + text.length;
  $('#quick-pick').hidden = true; ta.focus();
}
function quickPickKey(e) {
  const pick = $('#quick-pick');
  if (!pick || pick.hidden) return false;
  const li = [...pick.children]; let i = li.findIndex((x) => x.classList.contains('sel'));
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    e.preventDefault(); i = (i + (e.key === 'ArrowDown' ? 1 : li.length - 1)) % li.length;
    li.forEach((x, j) => x.classList.toggle('sel', j === i)); li[i].scrollIntoView({ block: 'nearest' }); return true;
  }
  if (e.key === 'Enter' || e.key === 'Tab') { e.preventDefault(); useQuick(li[Math.max(0, i)].dataset.id); return true; }
  if (e.key === 'Escape') { e.preventDefault(); pick.hidden = true; return true; }
  return false;
}
document.addEventListener('input', (e) => { if (e.target.id === 'reply') renderQuickPick(); });
document.addEventListener('mousedown', (e) => { const li = e.target.closest('#quick-pick li'); if (li) { e.preventDefault(); useQuick(li.dataset.id); } });

// cadastro (supervisor: gerais e de todos os setores; gerente: do seu setor)
const canManageQuick = () => state.me.supervisor || (state.me.manager_sectors || []).length > 0;
function renderQuickList() {
  $('#quick-list').innerHTML = (state.quick || []).map((m) => `
    <li><div><b>/${esc(m.shortcut)}</b> <small>${esc(m.sector_name || 'Todos os setores')}</small><p>${esc(m.body)}</p></div>
    ${m.can_edit ? `<span><button type="button" data-qedit="${m.id}">Editar</button><button type="button" data-qdel="${m.id}">Excluir</button></span>` : ''}</li>`).join('')
    || '<li class="empty">Nenhuma mensagem rápida ainda.</li>';
  $('#quick-new').hidden = !canManageQuick();
}
function quickEdit(m) {
  const opts = [];
  if (state.me.supervisor) opts.push('<option value="">Todos os setores</option>');
  state.sectors.filter((s) => state.me.supervisor || (state.me.manager_sectors || []).includes(Number(s.id)))
    .forEach((s) => opts.push(`<option value="${s.id}">${esc(s.name)}</option>`));
  $('#quick-sector').innerHTML = opts.join('');
  $('#quick-id').value = m?.id || ''; $('#quick-shortcut').value = m?.shortcut || ''; $('#quick-body').value = m?.body || '';
  $('#quick-sector').value = m?.sector_id ?? (state.me.supervisor ? '' : $('#quick-sector').value);
  $('#quick-form').hidden = false; $('#quick-actions').hidden = true; $('#quick-shortcut').focus();
}
const quickFormClose = () => { $('#quick-form').hidden = true; $('#quick-actions').hidden = false; };
$('#nav-quick')?.addEventListener('click', async (e) => {
  e.preventDefault(); await loadQuick(); renderQuickList(); quickFormClose(); $('#quick-dialog').showModal();
});
$('#quick-new').addEventListener('click', () => quickEdit(null));
$('#quick-cancel').addEventListener('click', quickFormClose);
$('#quick-close').addEventListener('click', () => $('#quick-dialog').close());
$('#quick-list').addEventListener('click', async (e) => {
  const ed = e.target.dataset.qedit; const del = e.target.dataset.qdel;
  if (ed) quickEdit(state.quick.find((m) => m.id == ed));
  if (del && await confirmar('Excluir esta mensagem rápida?', { ok: 'Excluir', perigo: true })) {
    try { await api(`/api/quick-messages/${del}/delete`, { method: 'POST' }); await loadQuick(); renderQuickList(); } catch (err) { toast(err.message); }
  }
});
$('#quick-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const id = $('#quick-id').value;
  try {
    await api(id ? `/api/quick-messages/${id}` : '/api/quick-messages', { method: 'POST',
      body: { shortcut: $('#quick-shortcut').value, body: $('#quick-body').value, sector_id: $('#quick-sector').value } });
    await loadQuick(); renderQuickList(); quickFormClose();
  } catch (err) { toast(err.message); }
});
$('#sector-filter').addEventListener('change', (e) => { state.sector = e.target.value; loadList(); });

// balão provisório da mensagem enviada (1.18.6): some quando a conversa recarrega com a mensagem gravada
function optimisticBubble(text, replyTo) {
  const box = $('#msgs');
  if (!box) return null;
  const quoted = replyTo ? state.msgs?.find((x) => x.id == replyTo) : null;
  const sign = (state.me?.name || '').split(' (')[0]; // o servidor assina assim (*Nome:*), então o balão já nasce igual
  const html = renderMsg({ id: 'tmp', direction: 'out', type: 'text', body: sign ? `*${sign}:*\n${text}` : text, ack: 'pending', created_at: new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 19), // hora local, como o servidor manda
    reply_to: quoted ? { id: quoted.id, direction: quoted.direction, body: quoted.body, type: quoted.type } : null });
  box.insertAdjacentHTML('beforeend', html.replace('data-id="tmp"', 'data-id="tmp" data-temp="1"'));
  const el = box.lastElementChild;
  el.querySelector('.ck-more')?.remove(); // sem menu até ser gravada
  box.scrollTop = box.scrollHeight;
  return el;
}
// confirmação do WhatsApp (✓, ✓✓ cinza, ✓✓ azul): troca só o tique no balão, sem recarregar a conversa nem a lista (1.18.6).
// No envio em massa chegam centenas delas; antes cada uma recarregava tudo na tela de cada atendente.
function patchAck(d) {
  if (d.conversation_id != state.current) return true;
  const m = state.msgs?.find((x) => x.id == d.message_id);
  const el = document.querySelector(`#msgs .msg[data-id="${Number(d.message_id)}"] .ck-ack`);
  if (!m || !el) return false; // ainda não está na tela: recarrega como antes
  if (d.ack === 'failed') return false; // falhou: recarrega para mostrar o aviso e o menu certos
  const order = ['pending', 'sent', 'delivered', 'read'];
  if (order.indexOf(d.ack) < order.indexOf(m.ack)) return true; // o WhatsApp manda fora de ordem: lida não volta a entregue
  m.ack = d.ack;
  el.outerHTML = ackHtml(d.ack);
  return true;
}

// ------------------------------------------------------------ mensagens antigas e busca na conversa (1.19.0)
let olderBusy = false;
async function loadOlder() {
  if (olderBusy || state.olderEnd || !state.current || !state.msgs?.length) return false;
  olderBusy = true;
  const conv = state.current;
  try {
    const { messages } = await api(`/api/conversations/${conv}/messages?before=${state.msgs[0].id}`);
    if (conv !== state.current) return false;
    if (messages.length < 50) state.olderEnd = true;
    if (!messages.length) { $('#ck-older')?.remove(); return false; }
    state.older = [...messages, ...state.older];
    state.msgs = [...messages, ...state.msgs];
    const box = $('#msgs');
    const fromBottom = box.scrollHeight - box.scrollTop;
    $('#ck-older')?.remove();
    box.insertAdjacentHTML('afterbegin', (state.olderEnd ? '' : '<div class="ck-older" id="ck-older">Role para cima para ver as mais antigas</div>') + messages.map(renderMsg).join(''));
    box.scrollTop = box.scrollHeight - fromBottom; // a tela fica parada onde a pessoa estava
    return true;
  } catch (err) { toast(err.message); return false; } finally { olderBusy = false; }
}
let findTimer;
function openFind() { const bar = $('#ch-findbar'); if (!bar) return; bar.hidden = false; $('#ch-find-q').focus(); $('#ch-find-q').select(); }
function closeFind() { if (!$('#ch-findbar')) return; $('#ch-findbar').hidden = true; $('#ch-find-q').value = ''; $('#ch-found').hidden = true; document.querySelectorAll('#msgs .gp-hit').forEach((m) => m.classList.remove('gp-hit')); }
async function runFind() {
  const q = $('#ch-find-q')?.value.trim(); const ul = $('#ch-found');
  if (!ul) return;
  if (!q || q.length < 2) { ul.hidden = true; return; }
  try {
    const r = await api(`/api/conversations/${state.current}/find?${new URLSearchParams({ q })}`);
    if ($('#ch-find-q')?.value.trim() !== q) return; // a pessoa continuou digitando
    const re = new RegExp(reEsc(esc(q)), 'gi');
    const who = (m) => (m.direction === 'in' ? (state.contact?.name || 'Cliente') : m.direction === 'internal' ? 'Nota interna' : 'Você');
    ul.innerHTML = r.results.map((m) => `<li><button type="button" data-found="${m.id}"><small class="meta">${esc(who(m))} · ${esc(hhmm(m.created_at))}</small>${esc(waPlain(m.body || '').slice(0, 160)).replace(re, (x) => `<mark>${x}</mark>`)}</button></li>`).join('')
      || '<li class="meta">Nenhuma mensagem com esse texto.</li>';
    ul.hidden = false;
  } catch (err) { ul.hidden = false; ul.innerHTML = `<li class="meta">${esc(err.message)}</li>`; }
}
async function jumpTo(id) {
  $('#ch-found').hidden = true;
  let el = document.querySelector(`#msgs .msg[data-id="${id}"]`);
  // mais antiga do que as da tela: busca para trás, de 50 em 50 (até 20 páginas)
  for (let i = 0; !el && i < 20 && !state.olderEnd; i++) {
    if (!(await loadOlder())) break;
    el = document.querySelector(`#msgs .msg[data-id="${id}"]`);
  }
  if (!el) { toast('Não achei essa mensagem na conversa.'); return; }
  document.querySelectorAll('#msgs .gp-hit').forEach((m) => m.classList.remove('gp-hit'));
  el.classList.add('gp-hit'); el.scrollIntoView({ block: 'center', behavior: 'smooth' });
}
document.addEventListener('input', (e) => { if (e.target.id === 'ch-find-q') { clearTimeout(findTimer); findTimer = setTimeout(runFind, 250); } });
document.addEventListener('click', (e) => {
  if (e.target.closest('#ch-find-close')) { closeFind(); return; }
  const f = e.target.closest('#ch-found [data-found]');
  if (f) jumpTo(Number(f.dataset.found));
});
document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape' && e.target.id === 'ch-find-q') { closeFind(); return; }
  if ((e.ctrlKey || e.metaKey) && e.shiftKey && (e.key === 'f' || e.key === 'F') && state.current) { e.preventDefault(); openFind(); } // Ctrl+Shift+F, como no WhatsApp Web
});

// ------------------------------------------------------------ tempo real (SSE)
let refreshTimer;
function scheduleRefresh(convId) {
  clearTimeout(refreshTimer);
  refreshTimer = setTimeout(() => {
    loadList();
    if (state.current && (convId == null || convId == state.current)) {
      openConversation(state.current).catch((err) => {
        // perdeu o acesso (ex.: transferida para outro setor): fecha a conversa sem alarde
        if (err.status === 403) { state.current = null; $('#chat').innerHTML = '<div class="empty">Conversa transferida para outro setor.</div>'; $('#contact-panel').innerHTML = ''; }
      });
    }
  }, 150);
}
function connect() {
  const es = new EventSource('/events');
  es.onopen = () => { $('#live').textContent = '● Online'; $('#live').classList.add('on'); };
  es.onerror = () => { $('#live').dataset.sse = '1'; $('#live').textContent = '● reconectando'; $('#live').classList.remove('on'); };
  ['conversation.created', 'conversation.updated', 'conversation.transferred', 'message.created', 'message.ack', 'message.media', 'message.updated'].forEach((t) =>
    es.addEventListener(t, (ev) => {
      const d = JSON.parse(ev.data);
      window.talkEvent?.(t, d); // som, aviso na área de trabalho e sino (topbar.js)
      if (t === 'message.ack' && patchAck(d)) return;
      scheduleRefresh(d.conversation_id);
    }));
}
// voltou para o Talk: a conversa aberta conta como lida agora (com a aba escondida ela fica "não lida")
document.addEventListener('visibilitychange', () => {
  if (!document.hidden && state.readLater && state.readLater == state.current) { const id = state.readLater; state.readLater = null; api(`/api/conversations/${id}/read`, { method: 'POST' }).then(() => { loadList(); window.talkCheck?.(); }).catch(() => {}); }
});
// clique no aviso da área de trabalho: abre a conversa aqui mesmo
window.talkOpen = (id) => openConversation(Number(id)).catch((err) => toast(err.message));

// ------------------------------------------------------------ início
(async function init() {
  const me = await api('/api/me');
  Object.assign(state, { me: me.user, sectors: me.sectors, users: me.users, staff: me.staff || [] });
  $('#sector-filter').innerHTML += me.sectors.map((s) => `<option value="${s.id}">${esc(s.name)}</option>`).join('');
  await loadTags().catch(() => {});
  if (!(me.user.supervisor || (me.user.manager_sectors || []).length)) $('#nav-tags')?.remove();
  // links vindos de fora: /?c=ID abre a conversa (Fila, chamado do ERP); /?abrir=... abre um diálogo;
  // /?q=... vem da busca do topo em outra tela; /?aba=mine vem das notificações
  const qs = new URLSearchParams(location.search);
  if (qs.get('aba') === 'pending') { location.replace('/'); return; } // a aba Fila saiu: a fila fica em Fila de atendimento
  if (['mine', 'open', 'closed'].includes(qs.get('aba'))) {
    state.tab = qs.get('aba');
    document.querySelectorAll('#tabs button').forEach((b) => b.classList.toggle('active', b.dataset.tab === state.tab));
  }
  if (qs.get('q')) { state.search = qs.get('q').trim(); $('#search').value = state.search; }
  await loadList();
  loadQuick().catch(() => {});
  if (qs.get('c')) openConversation(Number(qs.get('c'))).catch((err) => toast(err.message));
  const abrir = qs.get('abrir');
  if (abrir === 'mensagens') $('#nav-quick')?.click();
  if (abrir === 'etiquetas') $('#nav-tags')?.click();
  if (abrir === 'busca') $('#search').focus();
  if (qs.toString()) history.replaceState(null, '', '/atendimentos');
  connect();
})();


// ------------------------------------------------------------ emojis (dentro do campo, como no WhatsApp)
bindEmojiPicker('#emoji-btn', '#emoji-pick', '#reply', () => { if ($('#quick-pick')) $('#quick-pick').hidden = true; });

// "Cadastrar no ERP" (ADR 0760 do ERP): o ERP cadastra em nome do atendente; o Talk só guarda a cópia
async function regUnits() {
  const sel = $('#reg-unit'); const id = +$('#reg-condo').value;
  sel.innerHTML = '<option value="">Carregando…</option>';
  if (!id) { sel.innerHTML = '<option value="">Escolha o condomínio</option>'; return; }
  try {
    const r = await api(`/api/erp/condominios/${id}/unidades`);
    sel.innerHTML = '<option value="">Escolha a unidade</option>' + r.items.map((u) => `<option value="${u.id}">${esc(u.label)}</option>`).join('');
  } catch (err) { sel.innerHTML = '<option value="">Sem unidades</option>'; toast(err.message); }
}
document.addEventListener('click', async (e) => {
  if (!e.target.closest('#erp-register') || !state.panel) return;
  const { contact } = state.panel;
  $('#reg-form').reset();
  $('#reg-name').value = contact.name || '';
  $('#reg-phone').textContent = fmtPhone(contact.phone);
  $('#reg-condo').innerHTML = '<option value="">Carregando…</option>';
  $('#reg-dialog').showModal();
  try {
    const r = await api('/api/erp/condominios');
    $('#reg-condo').innerHTML = '<option value="">Escolha o condomínio</option>' + r.items.map((c) => `<option value="${c.id}">${esc(c.name)}</option>`).join('');
  } catch (err) { $('#reg-dialog').close(); toast(err.message); }
});
$('#reg-condo').addEventListener('change', regUnits);
$('#reg-dialog').addEventListener('close', async () => {
  if ($('#reg-dialog').returnValue !== 'ok') return;
  try {
    const r = await api(`/api/conversations/${state.current}/register`, { method: 'POST', body: {
      condominium_id: +$('#reg-condo').value, unit_id: +$('#reg-unit').value || null, relationship: $('#reg-rel').value,
      name: $('#reg-name').value, document: $('#reg-doc').value, email: $('#reg-email').value } });
    toast(`${r.name} cadastrado no Connect ERP e ligado a esta conversa.`);
    await openConversation(state.current); loadList();
  } catch (err) { toast(err.message); }
});

// ------------------------------------------------------------ menu da mensagem e barra de envio (1.13.0), iguais ao WhatsApp
function paintReplying() {
  const el = $('#replying'); if (!el) return;
  const m = (state.msgs || []).find((x) => x.id == state.replyTo);
  if (!m) { state.replyTo = null; el.hidden = true; el.innerHTML = ''; return; }
  const text = waPlain(m.body || ({ image: '📷 Foto', audio: '🎤 Áudio', video: '🎬 Vídeo', document: '📄 Documento' }[m.type] || '')).slice(0, 120);
  el.hidden = false;
  el.innerHTML = `<div><b>${m.direction === 'out' ? 'Você' : esc(state.contact?.name || 'Cliente')}</b><span>${esc(text)}</span></div><button type="button" id="replying-x" aria-label="Não responder a esta mensagem" title="Cancelar">✕</button>`;
}
const msgOf = (id) => (state.msgs || []).find((x) => x.id == id);
const EDIT_MS = 15 * 60 * 1000; const REVOKE_MS = 48 * 3600 * 1000;
const age = (m) => Date.now() - new Date(String(m.created_at).replace(' ', 'T')).getTime();
async function msgAction(id, action, emoji) {
  const m = msgOf(id); if (!m) return;
  try {
    if (action === 'react') { await api(`/api/messages/${id}/react`, { method: 'POST', body: { emoji } }); await openConversation(state.current); return; }
    if (action === 'reply') { state.replyTo = id; paintReplying(); $('#reply')?.focus(); return; }
    if (action === 'copy') { if (await copyText(waPlain(m.body || ''))) flash('Mensagem copiada'); return; }
    if (action === 'star') {
      const r = await api(`/api/messages/${id}/star`, { method: 'POST', body: { on: !m.starred } });
      m.starred = r.starred;
      const el = document.querySelector(`#msgs .msg[data-id="${id}"]`);
      if (el) el.outerHTML = renderMsg(m);
      flash(r.starred ? 'Mensagem favoritada' : 'Estrela removida'); renderStarred(); return;
    }
    if (action === 'forward') {
      const to = await forwardDialog(api, (k, i, at, n) => avatar(initials(n), photoUrl(k === 'conversa' ? 'contato' : 'grupo', i, at)), waPlain(m.body || m.media_name || '').slice(0, 120));
      if (!to) return;
      // a conversa da lista traz o contato: a foto vem pelo contato
      const r = await api(`/api/messages/${id}/forward`, { method: 'POST', body: { to } });
      flash(r.sent > 1 ? `Encaminhada para ${r.sent}` : 'Mensagem encaminhada'); loadList(); return;
    }
    if (action === 'edit') {
      const cur = String(m.body || '').replace(/^\*[^*\n]{1,80}:\*\n/, '');
      const text = await perguntar('Editar mensagem', { valor: cur, multilinha: true, max: 4000, texto: 'O cliente vê "editada" no WhatsApp.' });
      if (text === null || text.trim() === '' || text.trim() === cur) return;
      await api(`/api/messages/${id}/edit`, { method: 'POST', body: { text } }); await openConversation(state.current); return;
    }
    if (action === 'delete') {
      if (!(await confirmar('A mensagem some no WhatsApp do cliente. Aqui fica "Você apagou esta mensagem".', { titulo: 'Apagar para todos?', ok: 'Apagar para todos', perigo: true }))) return;
      await api(`/api/messages/${id}/delete`, { method: 'POST' }); await openConversation(state.current);
    }
  } catch (err) { toast(err.message); }
}
function showMsgMenu(bubble) {
  const m = msgOf(bubble.dataset.id); if (!m || m.deleted || m.direction === 'internal') return;
  const live = state.canAct && (state.conv?.status === 'open' || state.conv?.status === 'pending');
  const mine = m.direction === 'out' && (m.author_user_id == state.me.id);
  const items = [];
  if (live) items.push({ id: 'reply', label: 'Responder', icon: 'reply' });
  items.push({ id: 'forward', label: 'Encaminhar', icon: 'forward' });
  if (m.body) items.push({ id: 'copy', label: 'Copiar', icon: 'copy' });
  items.push({ id: 'star', label: m.starred ? 'Desfavoritar' : 'Favoritar', icon: 'star' });
  if (live && mine && m.type === 'text' && !m.media_path && age(m) < EDIT_MS) items.push({ id: 'edit', label: 'Editar', icon: 'edit' });
  if (live && m.direction === 'out' && (mine || state.me.supervisor) && age(m) < REVOKE_MS && m.ack !== 'pending' && m.ack !== 'failed') items.push({ id: 'delete', label: 'Apagar para todos', icon: 'delete', danger: true });
  openMsgMenu(bubble, { react: live && m.ack !== 'pending', current: m.reaction_out, items, onPick: (a, emoji) => msgAction(m.id, a, emoji) });
}
document.addEventListener('click', (e) => {
  const b = e.target.closest?.('#msgs [data-msg-menu]');
  if (b) { e.preventDefault(); showMsgMenu(b.closest('.msg')); return; }
  if (e.target.closest?.('#replying-x')) { state.replyTo = null; paintReplying(); $('#reply')?.focus(); return; }
  const q = e.target.closest?.('#msgs .ck-quote[data-goto]');
  if (q) { const t = $(`#msgs .msg[data-id="${q.dataset.goto}"]`); if (t) { t.scrollIntoView({ block: 'center', behavior: 'smooth' }); t.classList.add('ck-flash-msg'); setTimeout(() => t.classList.remove('ck-flash-msg'), 1400); } }
});
// botão direito no balão também abre o menu
document.addEventListener('contextmenu', (e) => {
  const bubble = e.target.closest?.('#msgs .msg[data-id]');
  if (!bubble || e.target.closest('a,audio,video') || window.getSelection()?.toString()) return;
  e.preventDefault(); showMsgMenu(bubble);
});
bindPlusMenu('', async (k) => {
  if (k === 'file') $('#attach-input')?.click();
  else if (k === 'media') $('#media-input')?.click();
  else if (k === 'contact') {
    const c = await contactDialog(api); if (!c) return;
    try { await api(`/api/conversations/${state.current}/contact`, { method: 'POST', body: c }); await openConversation(state.current); }
    catch (err) { toast(err.message); }
  }
});
document.addEventListener('input', (e) => { if (e.target.id === 'reply') syncComposer('', !!state.attach); });
