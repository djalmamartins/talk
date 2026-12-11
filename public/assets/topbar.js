// Connect Talk — topo de todas as telas: busca (Ctrl K), notificações e menus suspensos.
const $ = (s) => document.querySelector(s);
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const ICON = {
  queue: '<path d="M4 5h16v10H8l-4 4z"/>',
  unread: '<path d="M4 6h16v12H4zM4 7l8 6 8-6"/>',
  schedules: '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4M12 13v3M12 18.5v.5"/>',
  channels: '<rect x="7" y="2" width="10" height="20" rx="2"/><path d="M11 18h2"/>',
  transfer: '<path d="M4 8h13l-3-3M20 16H7l3 3"/>',
  group: '<circle cx="8" cy="9" r="3"/><circle cx="16" cy="9" r="3"/><path d="M2 20c0-3 2.7-5 6-5s6 2 6 5M14 15.3c.6-.2 1.3-.3 2-.3 3.3 0 6 2 6 5"/>',
  rating: '<path d="M12 3l2.7 5.6 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.9 1-6.1-4.4-4.3 6.1-.9z"/>',
};

// um menu aberto por vez; clique fora ou Esc fecha
const drops = [...document.querySelectorAll('.tb-drop, .envswitch')];
drops.forEach((d) => d.addEventListener('toggle', () => { if (d.open) drops.forEach((o) => { if (o !== d) o.open = false; }); }));
document.addEventListener('click', (e) => drops.forEach((d) => { if (d.open && !d.contains(e.target)) d.open = false; }));
document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape') drops.forEach((d) => { d.open = false; });
  if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); $('#search').focus(); $('#search').select(); }
});
if (/Mac|iPhone|iPad/.test(navigator.platform)) $('.tb-search kbd').textContent = '⌘ K';
document.getElementById('my-password')?.addEventListener('click', () => drops.forEach((d) => { d.open = false; }));

// ------------------------------------------------------------ som de alerta
// "Plim-plim" gerado aqui mesmo (sem arquivo), tocado por um <audio> (continua tocando com a aba em segundo
// plano) e, se ele falhar, pelo Web Audio. Liga/desliga no menu do usuário; a escolha fica neste navegador.
// O navegador só deixa tocar depois de um clique ou tecla na página: o primeiro clique em qualquer lugar libera
// o som em silêncio; enquanto ninguém clicou, aparece no topo o botão "Ativar som" (sem pop-up do navegador).
const SOUND_KEY = 'talk.sound';
let audio = null; // Web Audio (reserva)
let player = null; // <audio> com o plim-plim
let unlocked = false;
let lastAlert = 0;
const soundOn = () => { try { return localStorage.getItem(SOUND_KEY) !== 'off'; } catch { return true; } };
function chimeUrl() {
  // duas vezes "lá–mi" (plim-plim), decaindo como um sininho; WAV mono 16 bits
  const sr = 22050; const len = Math.floor(sr * 1.15); const pcm = new Float32Array(len);
  [[880, 0], [1318.5, 0.12], [880, 0.45], [1318.5, 0.57]].forEach(([f, d]) => {
    const s0 = Math.floor(d * sr);
    for (let i = 0; i < sr * 0.55 && s0 + i < len; i += 1) {
      const t = i / sr;
      pcm[s0 + i] += Math.sin(2 * Math.PI * f * t) * Math.min(1, t / 0.008) * Math.exp(-t * 7) * 0.5;
    }
  });
  const buf = new DataView(new ArrayBuffer(44 + len * 2));
  const str = (o, x) => [...x].forEach((c, i) => buf.setUint8(o + i, c.charCodeAt(0)));
  str(0, 'RIFF'); buf.setUint32(4, 36 + len * 2, true); str(8, 'WAVEfmt '); buf.setUint32(16, 16, true);
  buf.setUint16(20, 1, true); buf.setUint16(22, 1, true); buf.setUint32(24, sr, true); buf.setUint32(28, sr * 2, true);
  buf.setUint16(32, 2, true); buf.setUint16(34, 16, true); str(36, 'data'); buf.setUint32(40, len * 2, true);
  pcm.forEach((v, i) => buf.setInt16(44 + i * 2, Math.max(-1, Math.min(1, v)) * 32767, true));
  return URL.createObjectURL(new Blob([buf], { type: 'audio/wav' }));
}
try { player = new Audio(chimeUrl()); player.preload = 'auto'; } catch { player = null; }
function setUnlocked(ok) {
  unlocked = ok;
  const b = $('#sound-unlock'); if (b) b.hidden = ok || !soundOn();
}
function unlockAudio() {
  if (!audio) { try { audio = new (window.AudioContext || window.webkitAudioContext)(); } catch { /* sem Web Audio */ } }
  if (audio && audio.state !== 'running') audio.resume().then(() => setUnlocked(true)).catch(() => {});
  if (player && !unlocked) {
    // toca mudo e para: daqui em diante o navegador deixa este <audio> tocar sem clique
    player.muted = true;
    player.play().then(() => { player.pause(); player.currentTime = 0; player.muted = false; setUnlocked(true); })
      .catch(() => { player.muted = false; });
  }
}
['pointerdown', 'keydown', 'touchend'].forEach((ev) => document.addEventListener(ev, unlockAudio, { capture: true, passive: true }));
// ao abrir a página: se o navegador ainda não deixa tocar, mostra o botão "Ativar som"
try {
  audio = new (window.AudioContext || window.webkitAudioContext)();
  setUnlocked(audio.state === 'running');
} catch { setUnlocked(false); }
function webChime() {
  if (!audio) return false;
  if (audio.state !== 'running') { audio.resume().catch(() => {}); if (audio.state !== 'running') return false; }
  const t = audio.currentTime;
  [[880, 0], [1318.5, 0.12], [880, 0.45], [1318.5, 0.57]].forEach(([f, d]) => {
    const o = audio.createOscillator(); const g = audio.createGain();
    o.type = 'sine'; o.frequency.value = f;
    g.gain.setValueAtTime(0.0001, t + d);
    g.gain.exponentialRampToValueAtTime(0.4, t + d + 0.01);
    g.gain.exponentialRampToValueAtTime(0.0001, t + d + 0.55);
    o.connect(g).connect(audio.destination); o.start(t + d); o.stop(t + d + 0.6);
  });
  return true;
}
function chime() {
  if (!player) { if (!webChime()) setUnlocked(false); return; }
  player.muted = false; player.currentTime = 0;
  player.play().then(() => setUnlocked(true)).catch(() => { if (!webChime()) setUnlocked(false); });
}

// ------------------------------------------------------------ aviso na área de trabalho
// Com a aba em segundo plano ou a janela sem foco, o sistema mostra "Nova mensagem de Fulano".
// A permissão é pedida só quando a pessoa clica em "Ativar som" ou no item do menu do usuário.
const canNotify = () => 'Notification' in window && window.isSecureContext;
function askNotify() {
  if (canNotify() && Notification.permission === 'default') Notification.requestPermission().then(renderSound).catch(() => {});
}
function desktop(info) {
  if (!info || !canNotify() || Notification.permission !== 'granted') return;
  if (!document.hidden && document.hasFocus()) return; // a pessoa já está olhando o Talk
  try {
    const n = new Notification(info.title, { body: info.body || '', tag: info.tag || 'talk', icon: '/assets/icons/icon-192.png', renotify: true });
    n.onclick = () => {
      window.focus(); n.close();
      if (info.conversationId && window.talkOpen) window.talkOpen(info.conversationId);
      else if (info.href) location.href = info.href;
    };
  } catch { /* alguns navegadores só notificam pelo service worker */ }
}

/** Avisa que chegou algo: toca o som (se ligado), balança o sino e, fora de foco, avisa na área de trabalho.
 *  O som toca no máximo uma vez a cada 3 s (várias mensagens seguidas = um plim-plim só). */
window.talkAlert = function talkAlert(info) {
  desktop(info);
  const now = Date.now();
  if (now - lastAlert < 3000) return;
  lastAlert = now;
  if (soundOn()) chime();
  const bell = $('#tb-notif summary');
  bell.classList.remove('ring'); void bell.offsetWidth; bell.classList.add('ring');
};
/** Eventos do tempo real (Atendimentos e Fila chamam isto): decide se apita. Apita para mensagem do cliente
 *  em conversa da própria pessoa ou que ainda está na fila, e para conversa nova na fila. Mensagens das
 *  conversas de outros atendentes não apitam (o supervisor vê tudo, mas não toca a cada mensagem dos outros). */
window.talkEvent = function talkEvent(type, d) {
  if (type === 'message.created' && d.direction === 'in' && (d.mine || d.queued || d.mine === undefined)) {
    const who = d.contact || 'cliente';
    const body = d.type === 'text' ? String(d.body || '').slice(0, 140) : ({ image: '📷 Imagem', audio: '🎤 Áudio', video: '🎬 Vídeo', document: '📄 Documento', rating: '⭐ Avaliação' }[d.type] || 'Nova mensagem');
    window.talkAlert({ title: `Nova mensagem de ${who}`, body, tag: `conv-${d.conversation_id}`, conversationId: d.conversation_id, href: `/?c=${d.conversation_id}` });
    unreadTitle(1);
  }
  // conversa nova na fila e transferência: o sino confere na hora e apita se aumentou (com o texto do sino)
  if (type.startsWith('conversation.') || (type === 'message.created' && d.direction === 'in')) window.talkCheck?.();
};
// título da aba com a contagem enquanto a pessoa está em outra aba: "(3) Connect Talk"
const baseTitle = document.title;
let titleCount = 0;
function unreadTitle(add) {
  if (!document.hidden) return;
  titleCount += add;
  document.title = `(${titleCount}) ${baseTitle}`;
}
document.addEventListener('visibilitychange', () => { if (!document.hidden) { titleCount = 0; document.title = baseTitle; } });

function renderSound() {
  const on = soundOn();
  $('#sound-toggle').setAttribute('aria-pressed', String(on));
  $('#sound-state').textContent = on ? 'Ligado: toca quando chega mensagem ou alguém entra na fila' : 'Desligado';
  const nt = $('#notify-toggle');
  if (nt) {
    nt.hidden = !canNotify();
    const p = canNotify() ? Notification.permission : 'denied';
    nt.setAttribute('aria-pressed', String(p === 'granted'));
    $('#notify-state').textContent = p === 'granted' ? 'Ligado: aparece quando o Talk está em segundo plano'
      : p === 'denied' ? 'Bloqueado no navegador (libere no cadeado da barra de endereço)' : 'Desligado: clique para ligar';
  }
  setUnlocked(unlocked);
}
$('#sound-toggle').addEventListener('click', () => {
  try { localStorage.setItem(SOUND_KEY, soundOn() ? 'off' : 'on'); } catch { /* sem armazenamento: fica ligado */ }
  renderSound(); unlockAudio();
  if (soundOn()) setTimeout(chime, 50); // toca uma vez para a pessoa ouvir como fica
});
$('#notify-toggle')?.addEventListener('click', () => {
  askNotify();
  if (canNotify() && Notification.permission === 'granted') desktop({ title: 'Connect Talk', body: 'Os avisos já estão ligados neste navegador.' });
});
$('#sound-unlock')?.addEventListener('click', () => { unlockAudio(); askNotify(); setTimeout(chime, 80); });
renderSound();

let failures = 0;
// o que já foi avisado, para tocar só quando aparece algo novo (em qualquer tela, com ou sem tempo real)
let seen = null; // {queue, unread, transfers:Set}
let queueNow = 0;
let unreadMsgs = 0;
const RATED_KEY = 'talk.rated';
const ratedSeen = () => { try { return new Set(JSON.parse(localStorage.getItem(RATED_KEY) || '[]')); } catch { return new Set(); } };
function markRated(ids) { try { localStorage.setItem(RATED_KEY, JSON.stringify([...ids].slice(-50))); } catch { /* sem armazenamento */ } }
function toastRating(it) {
  const t = document.createElement('a');
  t.className = `rating-toast ${it.score >= 4 ? 'good' : 'review'}`;
  t.href = it.href;
  t.innerHTML = `<span aria-hidden="true">${'★'.repeat(it.score)}${'☆'.repeat(5 - it.score)}</span><b>${esc(it.title)}</b><small>${esc(it.text)}</small>`;
  document.body.appendChild(t);
  setTimeout(() => t.classList.add('out'), 9000);
  setTimeout(() => t.remove(), 9600);
}
// ------------------------------------------------------------ notificações: pop-up e dispensar
// Como no Studio do ERP: clicar numa notificação abre um pop-up com o aviso e três saídas (Abrir, Ver depois,
// Dispensar). Abrir e Dispensar tiram o aviso do sino; ele só volta quando muda o que ele diz (chegou alguém
// novo na fila, outra mensagem, outro agendamento com falha...). Fica guardado neste navegador.
const DISMISS_KEY = 'talk.notif.dismissed';
let notifItems = [];
let current = null;
const dismissed = () => { try { return JSON.parse(localStorage.getItem(DISMISS_KEY) || '{}') || {}; } catch { return {}; } };
const isDismissed = (it, map = dismissed()) => it.key && map[it.key] === it.sig;
function dismiss(list) {
  const map = dismissed();
  list.forEach((it) => { if (it.key) map[it.key] = it.sig; });
  // guarda só o que ainda aparece, para a lista não crescer para sempre
  const keep = {}; notifItems.forEach((it) => { if (it.key && map[it.key] !== undefined) keep[it.key] = map[it.key]; });
  list.forEach((it) => { if (it.key) keep[it.key] = it.sig; });
  try { localStorage.setItem(DISMISS_KEY, JSON.stringify(keep)); } catch { /* sem armazenamento */ }
  renderNotifications(notifItems);
}
function renderNotifications(items) {
  notifItems = items;
  const map = dismissed();
  const visible = items.filter((it) => !isDismissed(it, map));
  const total = visible.reduce((a, it) => a + it.count, 0);
  const n = $('#tb-notif-n');
  n.hidden = !total; n.textContent = total > 99 ? '99+' : total;
  $('#tb-notif summary').classList.toggle('has', !!total);
  $('#tb-notif summary').setAttribute('aria-label', total ? `Notificações (${total})` : 'Notificações');
  $('#tb-notif-clear').hidden = !visible.length;
  $('#tb-notif-list').innerHTML = visible.map((it, i) => `<button type="button" class="tb-item" data-i="${items.indexOf(it)}">
      <span class="tb-ico k-${esc(it.kind)}"><svg viewBox="0 0 24 24">${ICON[it.kind] || ''}</svg></span>
      <span><b>${esc(it.title)}</b><small>${esc(it.text)}</small></span></button>`).join('')
    || '<p class="tb-empty">Tudo em dia. Nada pede sua atenção agora.</p>';
}
const dlg = $('#notif-dialog');
$('#tb-notif-list').addEventListener('click', (e) => {
  const b = e.target.closest('[data-i]'); if (!b) return;
  current = notifItems[+b.dataset.i]; if (!current) return;
  $('#tb-notif').open = false;
  $('#notif-dialog-ico').className = `tb-ico notif-ico k-${current.kind}`;
  $('#notif-dialog-ico svg').innerHTML = ICON[current.kind] || '';
  $('#notif-dialog-title').textContent = current.title;
  $('#notif-dialog-text').textContent = current.text;
  dlg.showModal();
  dlg.querySelector('[data-notif="open"]').focus();
});
dlg.addEventListener('click', (e) => {
  if (e.target === dlg) { dlg.close(); return; } // clique fora do cartão
  const act = e.target.closest('[data-notif]')?.dataset.notif; if (!act || !current) return;
  const it = current; dlg.close(); current = null;
  if (act === 'dismiss') dismiss([it]);
  if (act === 'open') { dismiss([it]); location.href = it.href; }
});
$('#tb-notif-clear').addEventListener('click', () => { dismiss(notifItems.filter((it) => !isDismissed(it))); });

async function loadNotifications() {
  try {
    const res = await fetch('/api/notifications', { headers: { Accept: 'application/json' } });
    if (res.status === 401) { location.href = '/login'; return; }
    const d = await res.json();
    failures = 0;
    const count = (k) => d.items.filter((it) => it.kind === k).reduce((a, it) => a + it.count, 0);
    // contador da fila no menu lateral (a aba Fila saiu de Atendimentos)
    const waiting = count('queue');
    queueNow = waiting;
    const fila = $('#badge-queue'); if (fila && !fila.dataset.live) fila.textContent = waiting || '';
    // bolinha em Atendimentos: mensagens novas nas conversas da pessoa (pedido do Djalma, 11/12/2026)
    const msgs = d.items.filter((it) => it.kind === 'unread').reduce((a, it) => a + (it.msgs ?? it.count), 0);
    const nav = $('#badge-nav');
    if (nav) { nav.textContent = msgs > 99 ? '99+' : (msgs || ''); nav.title = msgs ? `${msgs} mensage${msgs > 1 ? 'ns novas' : 'm nova'}` : ''; }
    unreadMsgs = msgs;
    // bolinha em Grupos: marcações da Connect ainda sem resposta (1.12.0)
    const marks = count('group');
    const gb = $('#badge-groups'); if (gb && !gb.dataset.live) { gb.textContent = marks > 99 ? '99+' : (marks || ''); gb.title = marks ? `${marks} marcaç${marks > 1 ? 'ões' : 'ão'} sem resposta` : ''; }
    const now = { queue: waiting, unread: msgs, group: marks,
      transfers: new Set(d.items.filter((it) => it.kind === 'transfer').map((it) => it.href)) };
    if (seen !== null && (now.queue > seen.queue || now.unread > seen.unread || now.group > (seen.group ?? 0) || [...now.transfers].some((h) => !seen.transfers.has(h)))) {
      const it = now.unread > seen.unread ? d.items.find((x) => x.kind === 'unread')
        : now.group > (seen.group ?? 0) ? d.items.find((x) => x.kind === 'group')
        : now.queue > seen.queue ? d.items.find((x) => x.kind === 'queue') : d.items.find((x) => x.kind === 'transfer' && !seen.transfers.has(x.href));
      window.talkAlert(it ? { title: it.title, body: it.text, tag: `bell-${it.kind}`, href: it.href } : undefined);
    }
    seen = now;
    // avaliação nova: aviso na tela uma vez por avaliação (neste navegador)
    const rated = ratedSeen();
    const fresh = d.items.filter((it) => it.kind === 'rating' && !rated.has(it.id));
    if (fresh.length) {
      fresh.slice(0, 2).forEach(toastRating);
      window.talkAlert();
      fresh.forEach((it) => rated.add(it.id)); markRated(rated);
    }
    renderNotifications(d.items);
    // telas sem tempo real próprio: mostra que o Talk está respondendo
    const live = $('#live');
    if (live && !live.classList.contains('on') && !live.dataset.sse) { live.textContent = '● Online'; live.classList.add('on'); }
  } catch {
    failures += 1;
    if (failures > 1) { const live = $('#live'); if (live) { live.textContent = '● sem conexão'; live.classList.remove('on'); } }
  }
}
loadNotifications();
setInterval(loadNotifications, 15000);
// telas com tempo real chamam isto quando muda alguma conversa: o sino confere na hora (com folga para juntar eventos)
let checkTimer;
window.talkCheck = function talkCheck() { clearTimeout(checkTimer); checkTimer = setTimeout(loadNotifications, 600); };
// enquanto houver alguém esperando na fila, lembra com o som a cada minuto; mensagem sua sem ler também
// (só com o Talk em segundo plano, porque na tela a bolinha já mostra)
setInterval(() => { if (queueNow > 0 || (unreadMsgs > 0 && (document.hidden || !document.hasFocus()))) window.talkAlert(); }, 60000);
$('#tb-notif').addEventListener('toggle', (e) => { if (e.target.open) loadNotifications(); });
