// Modal único do Talk (pedido do Djalma em 07/12/2026): substitui alert, confirm e prompt do navegador.
// Uma janela só, no visual do sistema, que cresce com o conteúdo e não rola de lado.
//
//   import { aviso, confirmar, perguntar } from './dialog.js';
//   await aviso('Salvo.');                                   // erro: aviso(msg, { erro: true })
//   if (!(await confirmar('Excluir?', { ok: 'Excluir', perigo: true }))) return;
//   const nome = await perguntar('Nome do contato', { valor: 'Ana' });   // null = cancelou

const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

let fila = Promise.resolve();

function abrir({ titulo, texto, ok = 'OK', cancelar = null, perigo = false, erro = false, campo = null }) {
  const d = document.createElement('dialog');
  d.className = 'tk-modal' + (erro ? ' is-error' : '');
  d.setAttribute('aria-label', titulo || (erro ? 'Erro' : 'Aviso'));
  d.innerHTML = `<form method="dialog">
    ${titulo ? `<h3>${esc(titulo)}</h3>` : ''}
    ${texto ? `<p class="tk-modal-text">${esc(texto)}</p>` : ''}
    ${campo ? `<label class="tk-modal-field">${campo.multilinha ? `<textarea rows="4" maxlength="${campo.max || 2000}"></textarea>` : `<input maxlength="${campo.max || 200}">`}</label>` : ''}
    <menu>${cancelar ? `<button value="cancel" formnovalidate>${esc(cancelar)}</button>` : ''}<button value="ok" class="primary${perigo ? ' danger' : ''}">${esc(ok)}</button></menu>
  </form>`;
  const input = d.querySelector('input,textarea');
  if (input) input.value = campo.valor ?? '';
  // Enter no campo confirma (sem isto o form usaria o primeiro botão, o Cancelar).
  if (input && !campo.multilinha) input.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); d.close('ok'); } });
  document.body.append(d);
  return new Promise((resolve) => {
    d.addEventListener('close', () => {
      const confirmou = d.returnValue === 'ok';
      d.remove();
      resolve(campo ? (confirmou ? input.value : null) : confirmou);
    }, { once: true });
    d.showModal();
    (input || d.querySelector('button.primary')).focus();
    if (input && !campo.multilinha) input.select();
  });
}

// Uma janela por vez: se pedirem outra com uma aberta, espera a primeira fechar.
const emFila = (opts) => (fila = fila.then(() => abrir(opts), () => abrir(opts)));

/** Aviso ou erro, só com OK. */
export const aviso = (texto, { titulo = '', erro = false } = {}) => emFila({ titulo: titulo || (erro ? 'Não deu certo' : ''), texto, erro });

/** Pergunta sim/não. Devolve true se a pessoa confirmou. */
export const confirmar = (texto, { titulo = '', ok = 'Confirmar', cancelar = 'Cancelar', perigo = false } = {}) =>
  emFila({ titulo, texto, ok, cancelar, perigo });

/** Pede um texto. Devolve o texto ou null se cancelou. */
export const perguntar = (titulo, { texto = '', valor = '', ok = 'Salvar', multilinha = false, max } = {}) =>
  emFila({ titulo, texto, ok, cancelar: 'Cancelar', campo: { valor, multilinha, max } });

// Rede de segurança: um alert esquecido em qualquer tela também abre o modal do Talk.
window.alert = (m) => { aviso(String(m ?? '')); };
