import test from 'node:test';
import assert from 'node:assert/strict';

import {
    formatPromesaMoneyOnBlur,
    normalizePromesaMoney,
} from '../../resources/js/modules/promesas/money.js';

test('formatea importes editables de promesas con miles y dos decimales', () => {
    assert.equal(formatPromesaMoneyOnBlur('14000'), '14,000.00');
    assert.equal(formatPromesaMoneyOnBlur('2500.5'), '2,500.50');
    assert.equal(formatPromesaMoneyOnBlur('1500000'), '1,500,000.00');
});

test('normaliza montos de promesas para el backend', () => {
    assert.equal(normalizePromesaMoney('14,000.00'), '14000.00');
    assert.equal(normalizePromesaMoney('2,500.5'), '2500.50');
});

test('rechaza montos inválidos sin relajar las reglas', () => {
    for (const invalid of ['', '0', '-1', 'texto', '1,2', '10.999']) {
        assert.equal(normalizePromesaMoney(invalid), null, invalid);
    }
});
