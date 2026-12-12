// Connect Talk — avatar com a foto do perfil do WhatsApp (1.13.0). Mostra as iniciais e, por cima, a foto guardada no
// Talk (/media/foto/…); se a pessoa não tem foto ou a foto não carrega, ficam as iniciais.
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
export const initials = (n) => (n || '?').replace(/\(.*\)/, '').trim().split(/\s+/).slice(0, 2).map((w) => w[0]).join('').toUpperCase() || '?';
/** Endereço da foto: kind 'contato' ou 'grupo'; at = quando a foto mudou (vazio = sem foto). */
export const photoUrl = (kind, id, at) => (id && at ? `/media/foto/${kind}/${id}?v=${String(at).replace(/\D/g, '')}` : '');
/** @param text iniciais (ou letra) @param url foto (vazio = só as iniciais) @param cls tamanho: '' | 'sm' | 'xs' */
export function avatar(text, url, cls = 'sm', style = '') {
  return `<span class="avatar ${cls}${url ? ' has-photo' : ''}"${style ? ` style="${esc(style)}"` : ''} aria-hidden="true">${esc(text)}${url ? `<img class="av-img" src="${esc(url)}" alt="" loading="lazy" decoding="async">` : ''}</span>`;
}
// foto que não carrega (apagada, sem acesso): some e ficam as iniciais
document.addEventListener('error', (e) => {
  const t = e.target;
  if (t instanceof HTMLImageElement && t.classList.contains('av-img')) { t.parentElement?.classList.remove('has-photo'); t.remove(); }
}, true);
