import { confirmar, aviso } from './dialog.js';
// Connect Talk — Etiquetas em tela própria (antes era uma janela na tela de Atendimentos)
const csrf = document.querySelector('meta[name=csrf]').content;
const $ = (s) => document.querySelector(s);
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const tagChip = (t) => `<span class="chip" style="--c:${esc(t.color)}">${esc(t.name)}</span>`;
const TAG_COLORS = ['#12804A', '#C9A227', '#2F6FDE', '#C2410C', '#B42318', '#7A3EC8', '#0E7490', '#5F6B66'];
const state = { tags: [] };
async function api(path, opts = {}) {
  const res = await fetch(path, { method: opts.method || 'GET', headers: { 'Content-Type': 'application/json', 'X-CSRF': csrf }, body: opts.body ? JSON.stringify(opts.body) : undefined });
  const data = await res.json().catch(() => ({}));
  if (res.status === 401) location.href = '/login';
  if (!res.ok) throw new Error(data.error || 'Erro');
  return data;
}
async function load() {
  state.tags = (await api('/api/tags')).map((t) => ({ ...t, id: Number(t.id) }));
  $('#tags-list').innerHTML = state.tags.map((t) => `<li>${tagChip(t)} <small>${t.contacts} contato(s)</small>
    <span><button type="button" data-tedit="${t.id}">Editar</button><button type="button" data-tdel="${t.id}">Excluir</button></span></li>`).join('')
    || '<li class="empty">Nenhuma etiqueta ainda.</li>';
}
function tagForm(t) {
  $('#tag-id').value = t?.id || ''; $('#tag-name').value = t?.name || '';
  const color = (t?.color || TAG_COLORS[0]).toUpperCase();
  const custom = !TAG_COLORS.includes(color);
  $('#tag-colors').innerHTML = TAG_COLORS.map((c) => `<label style="--c:${c}" title="${c}"><input type="radio" name="tag-color" value="${c}" ${c === color ? 'checked' : ''}><span></span></label>`).join('')
    + `<label class="custom${custom ? ' on' : ''}" style="--c:${custom ? color : 'transparent'}" title="Escolher outra cor"><input type="color" id="tag-custom" value="${custom ? color.toLowerCase() : '#12804a'}" aria-label="Escolher outra cor"><i></i></label>`
    + `<input class="tag-hex" id="tag-hex" value="${color}" maxlength="7" aria-label="Código da cor" title="Código da cor (ex.: #12804A)">`;
  preview();
  $('#tag-save').textContent = t ? 'Salvar' : 'Criar etiqueta';
  $('#tag-form-title').textContent = t ? `Editar etiqueta "${t.name}"` : 'Nova etiqueta';
  $('#tag-cancel').hidden = !t;
}
// cor: as sugeridas, o seletor livre ou o código (#RRGGBB)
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
  preview();
}
function preview() {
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
$('#tag-name').addEventListener('input', preview);
$('#tag-cancel').addEventListener('click', () => tagForm(null));
$('#tags-list').addEventListener('click', async (e) => {
  const ed = e.target.dataset.tedit; const del = e.target.dataset.tdel;
  if (ed) { tagForm(state.tags.find((t) => t.id == ed)); $('#tag-name').focus(); }
  if (del && await confirmar('Excluir esta etiqueta? Ela sai de todos os contatos.', { ok: 'Excluir', perigo: true })) {
    try { await api(`/api/tags/${del}/delete`, { method: 'POST' }); await load(); } catch (err) { aviso(err.message, { erro: true }); }
  }
});
$('#tag-form').addEventListener('submit', async (e) => {
  e.preventDefault();
  const id = $('#tag-id').value;
  try {
    await api(id ? `/api/tags/${id}` : '/api/tags', { method: 'POST', body: { name: $('#tag-name').value, color: tagColor() } });
    await load(); tagForm(null);
  } catch (err) { aviso(err.message, { erro: true }); }
});
tagForm(null);
load().catch((err) => aviso(err.message, { erro: true }));
