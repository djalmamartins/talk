// Divisão da tela no tablet (rodar: npm test).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { isWide, listWidth, WIDE_MIN } from '../src/lib/split.js';

test('celular não divide a tela; tablet divide', () => {
  assert.equal(isWide(390), false); // iPhone
  assert.equal(isWide(430), false); // iPhone grande
  assert.equal(isWide(744), false); // iPad mini em pé fica com a tela cheia
  assert.equal(isWide(WIDE_MIN), true);
  assert.equal(isWide(820), true); // iPad Air em pé
  assert.equal(isWide(1366), true); // iPad Pro deitado
  assert.equal(isWide(800), true); // tablet Android comum em pé
});

test('largura da lista fica entre 340 e 420', () => {
  assert.equal(listWidth(768), 340);
  assert.equal(listWidth(1000), 380);
  assert.equal(listWidth(1366), 420);
});
