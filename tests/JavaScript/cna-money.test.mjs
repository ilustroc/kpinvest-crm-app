import test from 'node:test';
import assert from 'node:assert/strict';

import {
    formatCnaMoneyEdit,
    formatCnaMoneyOnBlur,
    normalizeCnaMoneyForBackend,
} from '../../resources/js/modules/cna/form.js';

test('formatea miles y completa dos decimales al perder el foco', () => {
    assert.equal(formatCnaMoneyOnBlur('14000'), '14,000.00');
    assert.equal(formatCnaMoneyOnBlur('1500.5'), '1,500.50');
    assert.equal(formatCnaMoneyOnBlur('1250000.75'), '1,250,000.75');
});

test('normaliza el valor visual antes de enviarlo al backend', () => {
    assert.equal(normalizeCnaMoneyForBackend('14,000.00'), '14000.00');
    assert.equal(normalizeCnaMoneyForBackend('1,500.5'), '1500.50');
    assert.equal(normalizeCnaMoneyForBackend('00014000'), '14000.00');
});

test('rechaza ceros negativos texto agrupaciones incorrectas y decimales excesivos', () => {
    for (const invalid of ['', '0', '0.00', '-1.00', 'monto', '1,2', '10.999', '1000000000.00']) {
        assert.equal(normalizeCnaMoneyForBackend(invalid), null, invalid);
    }
});

test('inserta separadores mientras se escribe y conserva la posición semántica del cursor', () => {
    assert.deepEqual(formatCnaMoneyEdit('14000', 5), {
        value: '14,000',
        caret: 6,
        valid: true,
    });
    assert.deepEqual(formatCnaMoneyEdit('1500.5', 6), {
        value: '1,500.5',
        caret: 7,
        valid: true,
    });
});

test('conserva un valor inválido para que la validación lo muestre sin transformarlo', () => {
    assert.deepEqual(formatCnaMoneyEdit('1,2', 3, true), {
        value: '1,2',
        caret: 3,
        valid: false,
    });
    assert.equal(formatCnaMoneyOnBlur('texto'), null);
});
