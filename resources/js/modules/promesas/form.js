import { $, $$ } from '../../core/dom.js';
import { formatMoney } from '../../core/money.js';
import { notify } from '../../core/toast.js';
import { formatCnaMoneyEdit } from '../cna/form.js';
import { formatPromesaMoneyOnBlur, normalizePromesaMoney } from './money.js';

const PROMESA_MONEY_ERROR = 'Ingresa un monto mayor que cero y con máximo dos decimales.';

function getTodayLimaString() {
    return new Intl.DateTimeFormat('en-CA', {
        timeZone: 'America/Lima',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(new Date());
}

function numberValue(value) {
    const parsed = parseFloat(String(value ?? '').replace(/[^\d,.-]/g, '').replaceAll(',', ''));

    return Number.isNaN(parsed) ? 0 : parsed;
}

function fixed(value) {
    return (Math.round((Number(value) || 0) * 100) / 100).toFixed(2);
}

function displayMoney(value) {
    return formatMoney(value, 'PEN');
}

function bindMoneyInput(input) {
    if (!input || input.dataset.moneyInited === '1') return;

    input.dataset.moneyInited = '1';

    const validate = () => {
        const value = input.value.trim();
        const valid = value === '' || normalizePromesaMoney(value) !== null;
        input.setCustomValidity(valid ? '' : PROMESA_MONEY_ERROR);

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
        const formatted = formatPromesaMoneyOnBlur(input.value);
        if (formatted !== null) input.value = formatted;
        validate();
    });

    const initial = formatPromesaMoneyOnBlur(input.value);
    if (initial !== null) input.value = initial;
    validate();
}

function addMonthsNoOverflow(base, months) {
    const date = new Date(base);
    const day = date.getDate();

    date.setMonth(date.getMonth() + months);

    if (date.getDate() !== day) {
        date.setDate(0);
    }

    return date;
}

function createHidden(name, value) {
    const input = document.createElement('input');

    input.type = 'hidden';
    input.name = name;
    input.value = String(value || '');

    return input;
}

export function setupPromesaForm(root) {
    const typeSelect = $('#tipoPropuesta', root);
    const conventionBox = $('#formConvenio', root);
    const cancelBox = $('#formCancelacion', root);
    const error = $('#cvErr', root);
    const quotaCount = $('#cvNro', root);
    const total = $('#cvTotal', root);
    const quotaAmount = $('#cvCuota', root);
    const startDate = $('#cvFechaIni', root);
    const generate = $('#cvGen', root);
    const table = $('#tblCrono', root);
    const tableBody = table?.querySelector('tbody');
    const sumNode = $('#cvSuma', root);
    const diffNode = $('#cvDiff', root);
    const scheduleCount = $('#cvScheduleCount', root);
    const hidden = $('#cvHidden', root);
    const form = $('#formPropuesta', root);
    const submitButton = form?.querySelector('button[type="submit"]');
    const balloonInput = $('#cronBalon', root);
    const balloonHint = $('#hintBalon', root);
    const selectAll = $('#chkAll', root);
    const operationChecks = $$('.chkOp', root);
    const proposalButton = $('#btnPropuesta', root);
    const selectionCount = $('#selCount', root);
    const operationsHidden = $('#opsHidden', root);
    const phoneInput = $('#telefonoPropuesta', root);
    const cancelDateInput = $('#fechaPagoCancel', root);
    const todayLima = getTodayLimaString();
    const staticMoneyInputs = $$('[data-promesa-money]', root);

    staticMoneyInputs.forEach(bindMoneyInput);

    if (phoneInput) {
        phoneInput.setAttribute('maxlength', '9');
        phoneInput.setAttribute('minlength', '9');
        phoneInput.setAttribute('pattern', '^9[0-9]{8}$');
        phoneInput.setAttribute('inputmode', 'numeric');
        phoneInput.setAttribute('title', 'El teléfono debe tener exactamente 9 dígitos y comenzar con 9');
        phoneInput.addEventListener('input', () => {
            phoneInput.value = phoneInput.value.replace(/\D/g, '').slice(0, 9);
        });
    }

    if (startDate) {
        startDate.setAttribute('min', todayLima);
        startDate.addEventListener('change', () => {
            if (startDate.value && startDate.value < getTodayLimaString()) {
                notify('La fecha inicial no puede ser anterior a la fecha actual.', 'warning');
                startDate.value = getTodayLimaString();
            }
        });
    }

    if (cancelDateInput) {
        cancelDateInput.setAttribute('min', todayLima);
        cancelDateInput.addEventListener('change', () => {
            if (cancelDateInput.value && cancelDateInput.value < getTodayLimaString()) {
                notify('La fecha límite de pago no puede ser anterior a la fecha actual.', 'warning');
                cancelDateInput.value = getTodayLimaString();
            }
        });
    }

    const selectedOperations = () => operationChecks
        .filter((input) => input.checked && !input.disabled)
        .map((input) => input.value)
        .filter(Boolean);

    function isConventionType() {
        const type = String(typeSelect?.value || '').toLowerCase();

        return type === 'convenio' || type === 'convenio_balon';
    }

    function refreshSelection() {
        const selected = selectedOperations();

        if (selectionCount) selectionCount.textContent = String(selected.length);
        if (proposalButton) proposalButton.disabled = selected.length === 0;

        return selected;
    }

    function setRequired(selector, active) {
        const element = root.querySelector(selector);

        if (!element) return;

        if (active) {
            element.setAttribute('required', 'required');
        } else {
            element.removeAttribute('required');
        }
    }

    function rowStates() {
        return Array.from(tableBody?.querySelectorAll('tr') || []).map((row) => ({
            date: row.querySelector('.cr-fecha')?.value || '',
            amount: row.querySelector('.cr-monto')?.value || '',
        }));
    }

    function updateScheduleMeta() {
        const rows = Array.from(tableBody?.querySelectorAll('tr') || []);
        const type = String(typeSelect?.value || '').toLowerCase();
        const isBalloonType = type === 'convenio_balon';
        const ballonRow = rows.length;

        if (scheduleCount) {
            scheduleCount.textContent = `${rows.length} ${rows.length === 1 ? 'cuota' : 'cuotas'}`;
        }

        if (balloonInput) {
            balloonInput.value = isBalloonType && ballonRow > 0 ? String(ballonRow) : '';
        }

        if (balloonHint) {
            balloonHint.classList.toggle('hidden', !isBalloonType);
        }

        rows.forEach((row, index) => {
            const badge = row.querySelector('.cr-tipo');

            if (!badge) return;

            const isBalloon = isBalloonType && index === ballonRow - 1;

            badge.textContent = isBalloon ? 'Balón' : 'Regular';
            badge.className = isBalloon
                ? 'cr-tipo inline-flex rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[10px] font-semibold text-amber-700'
                : 'cr-tipo inline-flex rounded-full border border-slate-200 bg-slate-50 px-2 py-0.5 text-[10px] font-medium text-slate-500';
        });
    }

    function recalc() {
        if (!tableBody) return;

        const rows = Array.from(tableBody.querySelectorAll('tr'));
        const conventionTotal = numberValue(total?.value);
        const convention = isConventionType();
        let sum = 0;

        if (hidden) hidden.innerHTML = '';

        rows.forEach((row) => {
            const date = row.querySelector('.cr-fecha')?.value || '';
            const amount = row.querySelector('.cr-monto')?.value || '';

            sum += numberValue(amount);

            hidden?.appendChild(createHidden('cron_fecha[]', date));
            hidden?.appendChild(createHidden('cron_monto[]', normalizePromesaMoney(amount) ?? amount));
        });

        if (sumNode) sumNode.textContent = displayMoney(sum);

        const ok = !convention || Math.abs(sum - conventionTotal) <= 0.01;

        if (submitButton) submitButton.disabled = convention ? !ok : false;
        if (sumNode) sumNode.classList.toggle('text-red-700', convention && !ok);

        if (error) {
            error.classList.toggle('hidden', !convention || ok);
        }

        if (diffNode) {
            if (!convention) {
                diffNode.textContent = 'Disponible al seleccionar un convenio.';
                diffNode.className = 'text-[10.5px] font-medium text-kp-muted';
            } else if (conventionTotal <= 0) {
                diffNode.textContent = 'Captura el monto convenio para validar el cronograma.';
                diffNode.className = 'text-[10.5px] font-medium text-kp-muted';
            } else {
                const difference = sum - conventionTotal;

                if (Math.abs(difference) <= 0.01) {
                    diffNode.textContent = 'Coincide con el monto convenio.';
                    diffNode.className = 'text-[10.5px] font-medium text-kp-success-ink';
                } else if (difference > 0) {
                    diffNode.textContent = `Excedente: ${displayMoney(difference)}`;
                    diffNode.className = 'text-[10.5px] font-medium text-red-700';
                } else {
                    diffNode.textContent = `Faltante: ${displayMoney(Math.abs(difference))}`;
                    diffNode.className = 'text-[10.5px] font-medium text-red-700';
                }
            }
        }

        updateScheduleMeta();
    }

    function renderRows(count, preserve = true) {
        if (!tableBody) return;

        const rows = Math.max(1, parseInt(count || '1', 10));
        const previous = preserve ? rowStates() : [];
        const currentToday = getTodayLimaString();

        tableBody.innerHTML = '';

        for (let index = 1; index <= rows; index += 1) {
            const row = document.createElement('tr');
            const previousRow = previous[index - 1] || {};

            row.innerHTML = `
                <td class="whitespace-nowrap border-t border-kp-border px-3 py-2 text-center text-[12px] font-medium tabular-nums text-slate-500">${String(index).padStart(2, '0')}</td>
                <td class="whitespace-nowrap border-t border-kp-border px-3 py-2">
                    <input type="date" min="${currentToday}" class="cr-fecha h-8 w-full min-w-[150px] rounded-md border border-kp-border bg-white px-2.5 text-[12px] text-kp-ink shadow-[0_1px_1px_rgba(16,24,40,0.02)] transition hover:border-slate-300 kp-focus">
                </td>
                <td class="whitespace-nowrap border-t border-kp-border px-3 py-2">
                    <div class="relative min-w-[110px]">
                        <span class="pointer-events-none absolute left-2.5 top-1/2 -translate-y-1/2 text-[10px] font-semibold text-slate-400">S/</span>
                        <input type="text" inputmode="decimal" autocomplete="off" class="cr-monto h-8 w-full rounded-md border border-kp-border bg-white pl-7 pr-2 text-right text-[12px] tabular-nums text-kp-ink shadow-[0_1px_1px_rgba(16,24,40,0.02)] transition hover:border-slate-300 kp-focus">
                    </div>
                </td>
                <td class="whitespace-nowrap border-t border-kp-border px-3 py-2 text-center">
                    <span class="cr-tipo inline-flex rounded-full border border-slate-200 bg-slate-50 px-2 py-0.5 text-[10px] font-medium text-slate-500">Regular</span>
                </td>
            `;

            const dateInput = row.querySelector('.cr-fecha');
            const amountInput = row.querySelector('.cr-monto');

            if (dateInput) dateInput.value = previousRow.date || '';
            if (amountInput) {
                amountInput.value = previousRow.amount || '';
                bindMoneyInput(amountInput);
            }

            tableBody.appendChild(row);
        }

        updateScheduleMeta();
        recalc();
    }

    function applyTypeUi() {
        const type = String(typeSelect?.value || '').toLowerCase();
        const convention = type === 'convenio' || type === 'convenio_balon';

        conventionBox?.classList.toggle('hidden', !convention);
        cancelBox?.classList.toggle('hidden', convention);

        setRequired('[name="nro_cuotas"]', convention);
        setRequired('[name="monto_convenio"]', convention);
        setRequired('[name="fecha_pago_cancel"]', !convention);
        setRequired('[name="monto_cancel"]', !convention);

        if (convention) {
            if (tableBody && tableBody.children.length === 0) {
                renderRows(quotaCount?.value || 1, false);
            } else {
                recalc();
            }
        } else {
            if (error) error.classList.add('hidden');
            if (sumNode) sumNode.classList.remove('text-red-700');
            if (submitButton) submitButton.disabled = false;

            if (diffNode) {
                diffNode.textContent = 'Disponible al seleccionar un convenio.';
                diffNode.className = 'text-[10.5px] font-medium text-kp-muted';
            }

            updateScheduleMeta();
        }
    }

    function generateSchedule() {
        if (!tableBody) return;

        const currentToday = getTodayLimaString();
        if (startDate?.value && startDate.value < currentToday) {
            notify('La fecha inicial no puede ser anterior a la fecha actual.', 'warning');
            startDate.value = currentToday;
        }

        const rowsCount = Math.max(1, parseInt(quotaCount?.value || '1', 10));

        renderRows(rowsCount, true);

        const start = startDate?.value ? new Date(`${startDate.value}T00:00:00`) : null;
        const conventionTotal = numberValue(total?.value);
        const requestedQuota = numberValue(quotaAmount?.value);
        const rows = Array.from(tableBody.querySelectorAll('tr'));

        rows.forEach((row, index) => {
            const date = row.querySelector('.cr-fecha');
            const amount = row.querySelector('.cr-monto');

            if (start && date) {
                const targetDate = addMonthsNoOverflow(start, index);
                const ty = targetDate.getFullYear();
                const tm = String(targetDate.getMonth() + 1).padStart(2, '0');
                const td = String(targetDate.getDate()).padStart(2, '0');
                const dateStr = `${ty}-${tm}-${td}`;
                date.value = dateStr < currentToday ? currentToday : dateStr;
            }

            if (amount) {
                amount.value = formatPromesaMoneyOnBlur(
                    fixed(requestedQuota > 0 ? requestedQuota : conventionTotal / rows.length),
                );
            }
        });

        recalc();
    }

    function prepareProposalModal() {
        const selected = refreshSelection();

        if (operationsHidden) {
            operationsHidden.innerHTML = '';
            selected.forEach((operation) => {
                operationsHidden.appendChild(createHidden('operaciones[]', operation));
            });
        }

        total?.dispatchEvent(new Event('input'));
        applyTypeUi();
    }

    selectAll?.addEventListener('change', () => {
        operationChecks.forEach((input) => {
            if (!input.disabled) input.checked = selectAll.checked;
        });
        refreshSelection();
    });

    operationChecks.forEach((input) => {
        input.addEventListener('change', () => {
            const enabled = operationChecks.filter((item) => !item.disabled).length;
            const checked = operationChecks.filter((item) => item.checked && !item.disabled).length;

            if (enabled && selectAll) {
                selectAll.checked = checked === enabled;
            }

            refreshSelection();
        });
    });

    proposalButton?.addEventListener('click', prepareProposalModal);
    typeSelect?.addEventListener('change', applyTypeUi);
    generate?.addEventListener('click', generateSchedule);
    quotaCount?.addEventListener('change', () => renderRows(quotaCount.value, true));
    table?.addEventListener('change', (event) => {
        if (event.target.matches('.cr-fecha')) {
            const currentToday = getTodayLimaString();
            if (event.target.value && event.target.value < currentToday) {
                notify('Las fechas del cronograma no pueden ser anteriores a la fecha actual.', 'warning');
                event.target.value = currentToday;
                recalc();
            }
        }
    });
    table?.addEventListener('input', (event) => {
        if (event.target.matches('.cr-monto, .cr-fecha')) recalc();
    });
    total?.addEventListener('input', recalc);
    form?.addEventListener('submit', (event) => {
        const currentToday = getTodayLimaString();
        const type = String(typeSelect?.value || '').toLowerCase();
        const convention = type === 'convenio' || type === 'convenio_balon';

        const moneyInputs = [
            ...staticMoneyInputs,
            ...Array.from(tableBody?.querySelectorAll('.cr-monto') || []),
        ];
        const invalidMoneyInput = moneyInputs.find((input) => input.value.trim() !== '' && normalizePromesaMoney(input.value) === null);

        if (invalidMoneyInput) {
            event.preventDefault();
            event.stopPropagation();
            invalidMoneyInput.setCustomValidity(PROMESA_MONEY_ERROR);
            invalidMoneyInput.reportValidity();
            invalidMoneyInput.focus();
            return;
        }

        // 1. Validación estricta de teléfono: ^9[0-9]{8}$
        const phone = phoneInput?.value?.trim() || '';
        if (!/^9[0-9]{8}$/.test(phone)) {
            event.preventDefault();
            event.stopPropagation();
            notify('El teléfono debe tener exactamente 9 dígitos y comenzar con 9.', 'warning');
            phoneInput?.focus();
            return;
        }

        // 2. Validación de fechas para cancelación
        if (!convention) {
            const cancelDate = cancelDateInput?.value;
            if (cancelDate && cancelDate < currentToday) {
                event.preventDefault();
                event.stopPropagation();
                notify('La fecha límite de pago no puede ser anterior a la fecha actual.', 'warning');
                cancelDateInput?.focus();
                return;
            }

            moneyInputs.forEach((input) => {
                if (input.value.trim() !== '') input.value = normalizePromesaMoney(input.value);
            });
            return;
        }

        // 3. Validación de fechas para convenios (todas las cuotas, incluida cuota balón)
        const rows = tableBody ? Array.from(tableBody.querySelectorAll('tr')) : [];
        const pastDateRow = rows.find((row) => {
            const d = row.querySelector('.cr-fecha')?.value;
            return d && d < currentToday;
        });

        if (pastDateRow) {
            event.preventDefault();
            event.stopPropagation();
            notify('Las fechas del cronograma no pueden ser anteriores a la fecha actual.', 'warning');
            pastDateRow.querySelector('.cr-fecha')?.focus();
            return;
        }

        moneyInputs.forEach((input) => {
            if (input.value.trim() !== '') input.value = normalizePromesaMoney(input.value);
        });

        if (balloonInput) {
            const rowCount = rows.length || 0;
            balloonInput.value = type === 'convenio_balon' && rowCount ? String(rowCount) : '';
        }

        recalc();

        const conventionTotal = numberValue(total?.value);
        const sum = rows.reduce((carry, row) => carry + numberValue(row.querySelector('.cr-monto')?.value), 0);

        if (Math.abs(sum - conventionTotal) > 0.01) {
            event.preventDefault();
            event.stopPropagation();
            error?.classList.remove('hidden');
            sumNode?.classList.add('text-red-700');
            notify('No se puede guardar: el total del cronograma debe coincidir con el Monto convenio.', 'warning');
        }
    }, true);

    refreshSelection();
    applyTypeUi();
}
