export const resultValueText = value => value === null || value === undefined ? '—' : typeof value === 'object' ? JSON.stringify(value) : String(value);

const dateLabels = new Map();

export function rememberDateLabels(labels) {
    if (!labels || typeof labels !== 'object' || Array.isArray(labels)) return;
    for (const [value, label] of Object.entries(labels)) if (typeof label === 'string') dateLabels.set(value, label);
}

export const dateValueText = value => value == null ? resultValueText(value) : dateLabels.get(String(value)) ?? resultValueText(value);

// The server formats date columns with the installed Jalali package. Keep raw
// values intact for sorting, filters, drill contexts and stable category keys.
export function columnValueText(column, value) {
    if (value === null || value === undefined) return resultValueText(value);
    if (column?.type === 'date' && column.display_values && typeof column.display_values === 'object' && !Array.isArray(column.display_values) && Object.hasOwn(column.display_values, String(value))) {
        const formatted = column.display_values[String(value)];
        if (typeof formatted === 'string') return formatted;
    }
    if (column?.type === 'boolean') return [true, 1, '1', 'true'].includes(value) ? 'بله' : 'خیر';
    return resultValueText(value);
}
