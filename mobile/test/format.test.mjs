// Testes das funções puras do app (rodar: npm test). As telas são conferidas no aparelho (docs/app-movel.md).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { cacheName, displayName, duration, fileSize, initials, isSticker, listTime, locationParts, mentionNames, needsM4a, plain, quotePreview, waBold, waitLabel } from '../src/lib/format.js';

test('hora da lista como no app de mensagens', () => {
  const now = new Date(2026, 10, 27, 15, 0);
  assert.equal(listTime('2026-11-27 10:41:00', now), '10:41');
  assert.equal(listTime('2026-11-26 22:00:00', now), 'Ontem');
  assert.equal(listTime('2026-11-22 09:00:00', now), 'domingo');
  assert.equal(listTime('2026-11-20 09:00:00', now), '20/11/2026');
  assert.equal(listTime(null, now), '');
});

test('tempo de espera na fila', () => {
  assert.equal(waitLabel(20), 'agora');
  assert.equal(waitLabel(240), '4 min');
  assert.equal(waitLabel(3900), '1 h 05');
});

test('nome, iniciais e prévia sem a marcação do WhatsApp', () => {
  assert.equal(displayName('', '5531988093555'), '+5531988093555');
  assert.equal(displayName('  Carla Ferreira ', ''), 'Carla Ferreira');
  assert.equal(initials('Carla de Souza Ferreira'), 'CF');
  assert.equal(initials('', '5531999990042'), '42');
  assert.equal(plain('*Boleto* de _novembro_\n pago'), 'Boleto de novembro pago');
});

test('duração e tamanho dos anexos', () => {
  assert.equal(duration(7.9), '0:07');
  assert.equal(duration(92), '1:32');
  assert.equal(duration(undefined), '0:00');
  assert.equal(fileSize(0), '');
  assert.equal(fileSize(300), '1 KB');
  assert.equal(fileSize(87040), '85 KB');
  assert.equal(fileSize(1258291), '1,2 MB');
});

test('áudio do WhatsApp pede cópia M4A só no iPhone', () => {
  assert.equal(needsM4a('audio/ogg', 'ios'), true);
  assert.equal(needsM4a('AUDIO/OGG', 'ios'), true);
  assert.equal(needsM4a('audio/ogg', 'android'), false);
  assert.equal(needsM4a('audio/mpeg', 'ios'), false);
  assert.equal(needsM4a(null, 'ios'), false);
});

test('nome do arquivo no cache não sai da pasta', () => {
  assert.equal(cacheName({ id: 5, media_name: 'boleto março.pdf' }), '5-boleto março.pdf');
  assert.equal(cacheName({ id: 6, media_name: '../../etc/passwd' }), '6-_.._etc_passwd');
  assert.equal(cacheName({ id: 7, media_name: '' }), '7-arquivo-7');
  assert.equal(cacheName({ id: 8, media_name: '...' }), '8-arquivo');
});

test('setores para nova conversa e linha do ERP', async () => {
  const { mySectors, erpLine, phoneDigits } = await import('../src/lib/format.js');
  const sectors = [{ id: 1, name: 'Financeiro' }, { id: 2, name: 'Administrativo' }, { id: 3, name: 'Manutenção' }];
  assert.deepEqual(mySectors({ sectors, user: { supervisor: true } }).map((s) => s.id), [1, 2, 3]);
  assert.deepEqual(mySectors({ sectors, user: { agent_sectors: [3], manager_sectors: ['1'] } }).map((s) => s.id), [1, 3]);
  assert.deepEqual(mySectors(null), []);
  assert.equal(erpLine('{"condominio":"Residencial Jardins","unidade":"Bloco A 101"}'), 'Residencial Jardins · Bloco A 101');
  assert.equal(erpLine(null), '');
  assert.equal(erpLine('não é json'), '');
  assert.equal(phoneDigits('(31) 99999-0000'), '31999990000');
  assert.equal(phoneDigits('9999-0000'), null);
});

test('localização e figurinha como no WhatsApp', () => {
  const loc = locationParts('-19.9191,-43.9386\nPraça da Liberdade — Belo Horizonte');
  assert.equal(loc.place, 'Praça da Liberdade — Belo Horizonte');
  assert.equal(loc.coords, '-19.91910, -43.93860');
  assert.equal(loc.url, 'https://www.google.com/maps?q=-19.9191,-43.9386');
  assert.equal(locationParts('-19.9,-43.9').place, 'Localização');
  assert.equal(locationParts('texto qualquer'), null);
  assert.equal(locationParts(''), null);
  assert.equal(isSticker('image', 'image/webp', null), true);
  assert.equal(isSticker('image', 'image/webp', 'legenda'), false);
  assert.equal(isSticker('image', 'image/jpeg', null), false);
});

test('negrito do WhatsApp, menção com nome e citação', () => {
  assert.deepEqual(waBold('*Djalma:*\nOlá'), [{ text: 'Djalma:', bold: true }, { text: '\nOlá', bold: false }]);
  assert.deepEqual(waBold('valor 2*3*4'), [{ text: 'valor 2*3*4', bold: false }]);
  assert.deepEqual(waBold(''), []);
  assert.equal(mentionNames('Oi @5531966665555 e @5531900000000', { 5531966665555: 'Marina' }), 'Oi @Marina e @5531900000000');
  assert.equal(quotePreview('-19.9,-43.9\nPortaria'), '📍 Portaria');
  assert.equal(quotePreview('texto'), 'texto');
});
