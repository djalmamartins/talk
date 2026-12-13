// Menu recolhido antes de desenhar a tela (sem "piscar"). Arquivo à parte, não inline, por causa do CSP (1.18.7).
try { var w = innerWidth, s = localStorage.getItem('talk.sidebar'); if (w > 900 && (w <= 1100 || s === '1')) document.querySelector('.shell').classList.add('is-collapsed'); } catch (e) {}
