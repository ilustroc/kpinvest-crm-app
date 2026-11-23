export function normalizePromesaMoney(value) {
    const raw = String(value ?? '').trim();

    if (raw === '') return null;
    if (raw.includes(',') && !/^\d{1,3}(?:,\d{3})*(?:\.\d{0,2})?$/.test(raw)) return null;

    const plain = raw.replaceAll(',', '');

    if (!/^\d+(?:\.\d{0,2})?$/.test(plain)) return null;

    const [rawInteger, decimal = ''] = plain.split('.');
    const integer = rawInteger.replace(/^0+(?=\d)/, '');

    if (integer.length > 16 || !/[1-9]/.test(`${integer}${decimal}`)) return null;

    return `${integer}.${decimal.padEnd(2, '0')}`;
}

export function formatPromesaMoneyOnBlur(value) {
    const raw = String(value ?? '').trim();

    if (raw === '') return '';

    const normalized = normalizePromesaMoney(raw);

    if (!normalized) return null;

    const [integer, decimal] = normalized.split('.');

    return `${integer.replace(/\B(?=(\d{3})+(?!\d))/g, ',')}.${decimal}`;
}
