import './dialog.js'; // modal do Talk no lugar do alert do navegador em todas as telas
// Connect Talk — menu lateral igual ao do Connect ERP: recolher no computador (fica guardado neste navegador),
// já recolhido no tablet (901 a 1100 px) e gaveta no celular (até 900 px), com fundo escuro e Esc para fechar.
const shell = document.querySelector('.shell');
const sidebar = document.getElementById('sidebar');
const collapse = document.getElementById('sb-collapse');
const openBtn = document.querySelector('[data-sb-open]');
const KEY = 'talk.sidebar';
const mobile = matchMedia('(max-width: 900px)');
const tablet = matchMedia('(min-width: 901px) and (max-width: 1100px)');
const store = {
  get: () => { try { return localStorage.getItem(KEY); } catch { return null; } },
  set: (v) => { try { localStorage.setItem(KEY, v); } catch { /* modo privado */ } },
};

if (shell && sidebar) {
  const setCollapsed = (value, save) => {
    shell.classList.toggle('is-collapsed', value);
    collapse?.setAttribute('aria-expanded', String(!value));
    const label = value ? 'Expandir menu' : 'Recolher menu';
    collapse?.setAttribute('aria-label', label);
    collapse?.setAttribute('title', label);
    if (save) store.set(value ? '1' : '0'); // no tablet a escolha vale só para esta página
  };
  const setOpen = (value) => {
    shell.classList.toggle('is-nav-open', value);
    openBtn?.setAttribute('aria-expanded', String(value));
    if (value) { sidebar.removeAttribute('inert'); sidebar.querySelector('a, button')?.focus(); }
    else if (mobile.matches) { sidebar.setAttribute('inert', ''); openBtn?.focus(); }
  };
  const sync = () => {
    shell.classList.remove('is-nav-open');
    if (mobile.matches) { sidebar.setAttribute('inert', ''); setCollapsed(false, false); return; }
    sidebar.removeAttribute('inert');
    setCollapsed(tablet.matches || store.get() === '1', false);
  };
  sync();
  mobile.addEventListener('change', sync);
  tablet.addEventListener('change', sync);
  collapse?.addEventListener('click', () => setCollapsed(!shell.classList.contains('is-collapsed'), !tablet.matches));
  openBtn?.addEventListener('click', () => setOpen(true));
  document.querySelectorAll('[data-sb-close]').forEach((el) => el.addEventListener('click', () => setOpen(false)));
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && shell.classList.contains('is-nav-open')) setOpen(false); });
  // no celular, escolher uma página (ou abrir um diálogo do menu) fecha a gaveta
  sidebar.querySelectorAll('.sb-nav a').forEach((a) => a.addEventListener('click', () => { if (mobile.matches) setOpen(false); }));
}

// Alternador de ambientes: o painel "Ambientes Connect" é fixo na tela (o menu corta o que passa da borda),
// então abre logo abaixo do botão, como no ERP; sobe se não couber embaixo. Rolar o menu fecha o painel.
const env = document.querySelector('.envswitch');
const envPanel = env?.querySelector('.envswitch-panel');
if (env && envPanel) {
  const place = () => {
    const r = env.querySelector('summary').getBoundingClientRect();
    const w = envPanel.offsetWidth;
    let top = r.bottom + 6;
    const room = innerHeight - top - 10;
    if (room < 220 && r.top > room) top = Math.max(10, r.top - 6 - envPanel.offsetHeight);
    envPanel.style.left = `${Math.min(Math.max(10, r.left), Math.max(10, innerWidth - w - 10))}px`;
    envPanel.style.top = `${top}px`;
  };
  env.addEventListener('toggle', () => { if (env.open) place(); });
  addEventListener('resize', () => { if (env.open) place(); });
  document.querySelector('.sb-nav')?.addEventListener('scroll', () => { env.open = false; }, { passive: true });
}

// rodapé do menu: repete o estado da conexão do topo (Online / reconectando) ao lado do papel da pessoa
{
  const live = document.getElementById('live');
  const sb = document.getElementById('sb-live');
  if (live && sb) {
    const sync = () => { sb.textContent = live.textContent.replace('●', '').trim(); sb.classList.toggle('on', live.classList.contains('on')); };
    new MutationObserver(sync).observe(live, { childList: true, characterData: true, subtree: true, attributes: true });
    sync();
  }
}
