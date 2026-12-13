// Escapa texto para pôr dentro do HTML (1.21.2): um só lugar para todas as telas. Todo texto que vem de fora
// (WhatsApp, ERP, nome digitado) passa por aqui antes de ir para innerHTML; o CSP (1.18.7) é a segunda barreira.
export const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
