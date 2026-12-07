import { confirmar, aviso } from './dialog.js';
// Connect Talk — Mensagens rápidas em tela própria (antes era uma janela na tela de Atendimentos)
const csrf = document.querySelector('meta[name=csrf]').content;
const $ = (s) => document.querySelector(s);
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const state = { quick: [], me: null, sectors: [] };
async function api(path, opts = {}) {
  const res = await fetch(path, { method: opts.method || 'GET', headers: { 'Content-Type': 'application/json', 'X-CSRF': csrf }, body: opts.body ? JSON.stringify(opts.body) : undefined });
  const data = await res.json().catch(() => ({}));
  if (res.status === 401) location.href = '/login';
  if (!res.ok) throw new Error(data.error || 'Erro');
  return data;
}
// supervisor: gerais e de todos os setores; gerente: do seu setor
const canManage = () => state.me.supervisor || (state.me.manager_sectors || []).length > 0;
async function load() { state.quick = await api('/api/quick-messages'); render(); }
function render() {
  $('#quick-list').innerHTML = state.quick.map((m) => `
    <li><div><b>/${esc(m.shortcut)}</b> <small>${esc(m.sector_name || 'Todos os setores')}</small><p>${esc(m.body)}</p></div>
    ${m.can_edit ? `<span><button type="button" data-qedit="${m.id}">Editar</button><button type="button" data-qdel="${m.id}">Excluir</button></span>` : ''}</li>`).join('')
    || '<li class="empty">Nenhuma mensagem rápida ainda.</li>';
}
function edit(m) {
  const opts = [];
  if (state.me.supervisor) opts.push('<option value="">Todos os setores</option>');
  state.sectors.filter((s) => state.me.supervisor || (state.me.manager_sectors || []).includes(Number(s.id)))
    .forEach((s) => opts.push(`<option value="${s.id}">${esc(s.name)}</option>`));
  $('#quick-sector').innerHTML = opts.join('');
  $('#quick-id').value = m?.id || ''; $('#quick-shortcut').value = m?.shortcut || ''; $('#quick-body').value = m?.body || '';
  $('#quick-sector').value = m?.sector_id ?? (state.me.supervisor ? '' : $('#quick-sector').value);
  $('#quick-form-title').textContent = m ? `Editar /${m.shortcut}` : 'Nova mensagem rápida';
  $('#quick-form').hidden = false; $('#quick-new').hidden = true; $('#quick-shortcut').focus();
}
const closeForm = () => { $('#quick-form').hidden = true; $('#quick-new').hidden = !canManage(); };
$('#quick-new').addEventListener('click', () => edit(null));
$('#quick-cancel').addEventListener('click', closeForm);
document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !$('#quick-form').hidden && !document.querySelector('dialog[open]')) closeForm(); });
$('#quick-list').addEventListener('click', async (e) => {
  const ed = e.target.dataset.qedit; const del = e.target.dataset.qdel;
  if (ed) edit(state.quick.find((m) => m.id == ed));
  if (del && await confirmar('Excluir esta mensagem rápida?', { ok: 'Excluir', perigo: true })) {
    try { await api(`/api/quick-messages/${del}/delete`, { method: 'POST' }); await load(); } catch (err) { aviso(err.message, { erro: true }); }
  }
});
$('#quick-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const id = $('#quick-id').value;
  try {
    await api(id ? `/api/quick-messages/${id}` : '/api/quick-messages', { method: 'POST',
      body: { shortcut: $('#quick-shortcut').value, body: $('#quick-body').value, sector_id: $('#quick-sector').value } });
    await load(); closeForm();
  } catch (err) { aviso(err.message, { erro: true }); }
});
(async () => {
  const me = await api('/api/me');
  Object.assign(state, { me: me.user, sectors: me.sectors });
  closeForm();
  await load();
  if (new URLSearchParams(location.search).get('nova') && canManage()) edit(null);
})().catch((err) => aviso(err.message, { erro: true }));
