import { $, $$ } from '../../core/dom.js';

const CNA_MAX_AMOUNT = 999999999.99;
const CNA_MONEY_ERROR = 'Ingresa un monto mayor que cero, sin negativos y con máximo dos decimales.';

function groupThousands(integer) {
    return integer.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
}

function caretAfterSemanticCharacters(value, semanticCount) {
    if (semanticCount === 0) return 0;

    let seen = 0;

    for (let index = 0; index < value.length; index += 1) {
        if (/[\d.]/.test(value[index])) seen += 1;
        if (seen === semanticCount) return index + 1;
    }

    return value.length;
}

function editableMoneyParts(value, strictGrouping = false) {
    const raw = String(value ?? '').trim();

    if (raw === '') return { empty: true };

    if (strictGrouping && raw.includes(',') && !/^\d{1,3}(?:,\d{3})*(?:\.\d{0,2})?$/.test(raw)) {
        return null;
    }

    const plain = raw.replaceAll(',', '');

    if (!/^\d*(?:\.\d{0,2})?$/.test(plain)) return null;

    const hasDecimalPoint = plain.includes('.');
    const [rawInteger = '', decimal = ''] = plain.split('.');
    const integer = (rawInteger || '0').replace(/^0+(?=\d)/, '');

    return {
        empty: false,
        integer,
        decimal,
        hasDecimalPoint,
    };
}

export function formatCnaMoneyEdit(value, caret = String(value ?? '').length, strictGrouping = false) {
    const raw = String(value ?? '');
    const parts = editableMoneyParts(raw, strictGrouping);

    if (!parts) return { value: raw, caret, valid: false };
    if (parts.empty) return { value: '', caret: 0, valid: true };

    const semanticCount = raw.slice(0, caret).replace(/[^\d.]/g, '').length;
    const formatted = `${groupThousands(parts.integer)}${parts.hasDecimalPoint ? `.${parts.decimal}` : ''}`;

    return {
        value: formatted,
        caret: caretAfterSemanticCharacters(formatted, semanticCount),
        valid: true,
    };
}

export function normalizeCnaMoneyForBackend(value) {
    const raw = String(value ?? '').trim();

    if (raw === '') return null;
    if (raw.includes(',') && !/^\d{1,3}(?:,\d{3})*(?:\.\d{0,2})?$/.test(raw)) return null;

    const plain = raw.replaceAll(',', '');

    if (!/^\d+(?:\.\d{0,2})?$/.test(plain)) return null;

    const amount = Number(plain);

    if (!Number.isFinite(amount) || amount <= 0 || amount > CNA_MAX_AMOUNT) return null;

    const [rawInteger, decimal = ''] = plain.split('.');
    const integer = rawInteger.replace(/^0+(?=\d)/, '');

    return `${integer}.${decimal.padEnd(2, '0')}`;
}

export function formatCnaMoneyOnBlur(value) {
    const raw = String(value ?? '').trim();

    if (raw === '') return '';

    const normalized = normalizeCnaMoneyForBackend(raw);

    if (!normalized) return null;

    const [integer, decimal] = normalized.split('.');

    return `${groupThousands(integer)}.${decimal}`;
}

function setupMoneyInput(root) {
    const input = $('[data-cna-money-input]', root);

    if (!input) return;

    const form = input.closest('form');
    const validate = () => {
        const value = input.value.trim();
        const valid = value === '' || normalizeCnaMoneyForBackend(value) !== null;

        input.setCustomValidity(valid ? '' : CNA_MONEY_ERROR);

        return valid;
    };

    input.addEventListener('input', (event) => {
        const caret = input.selectionStart ?? input.value.length;
        const result = formatCnaMoneyEdit(input.value, caret, event.inputType === 'insertFromPaste');

        if (result.valid) {
            input.value = result.value;
            input.setSelectionRange(result.caret, result.caret);
        }

        validate();
    });

    input.addEventListener('blur', () => {
        const formatted = formatCnaMoneyOnBlur(input.value);

        if (formatted !== null) input.value = formatted;

        validate();
    });

    form?.addEventListener('submit', (event) => {
        const normalized = normalizeCnaMoneyForBackend(input.value);

        if (!normalized) {
            event.preventDefault();
            validate();
            input.reportValidity();

            return;
        }

        input.value = normalized;
    });

    const initialValue = formatCnaMoneyOnBlur(input.value);

    if (initialValue !== null) input.value = initialValue;

    validate();
}

function hiddenOperation(operation) {
    const input = document.createElement('input');

    input.type = 'hidden';
    input.name = 'operaciones[]';
    input.value = operation;

    return input;
}

export function setupCnaForm(root) {
    setupMoneyInput(root);

    const buttons = $$('.genCnaBtn', root);
    const operationsHidden = $('#cnaOpsHidden', root);
    const accountInput = $('#cnaCuentaInput', root);
    const oldSelection = $('#cnaOldSelection', root);

    const rows = () => $$('#tblCuentas tbody tr', root);
    const rowOperation = (row) => row?.dataset.oper || row?.querySelector('.genCnaBtn')?.dataset.oper || '';

    const populate = (button) => {
        const operation = button.dataset.oper || '';
        let account = button.dataset.cuenta || button.closest('tr')?.dataset.cuenta || '';

        if (!account && operation) {
            const row = rows().find((item) => rowOperation(item) === operation);
            account = row?.dataset.cuenta || row?.querySelector('.genCnaBtn')?.dataset.cuenta || '';
        }

        if (accountInput) accountInput.value = account;

        const accountOperations = rows()
            .filter((row) => (row.dataset.cuenta || '') === account)
            .map((row) => rowOperation(row))
            .filter(Boolean);
        const unique = [...new Set(accountOperations.length ? accountOperations : [operation].filter(Boolean))];

        if (operationsHidden) {
            operationsHidden.innerHTML = '';
            unique.forEach((item) => operationsHidden.appendChild(hiddenOperation(item)));
        }
    };

    buttons.forEach((button) => {
        button.addEventListener('click', () => populate(button));
    });

    if (oldSelection) {
        let oldOperations = [];

        try {
            oldOperations = JSON.parse(oldSelection.dataset.operaciones || '[]');
        } catch (_) {
            oldOperations = [];
        }

        const firstOperation = (Array.isArray(oldOperations) ? oldOperations : [])
            .map((value) => String(value || '').trim())
            .find(Boolean);

        if (firstOperation) {
            const row = rows().find((item) => rowOperation(item) === firstOperation);
            const button = row?.querySelector('.genCnaBtn');

            if (button) populate(button);
        }
    }
}
