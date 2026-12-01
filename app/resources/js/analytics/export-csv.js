// Keep the same headers, UTF-8 BOM, CRLF rows and spreadsheet escaping in every CSV export.
export function resultCsv(result) {
    const cell = value => {
        let text = String(value ?? '');
        if (typeof value === 'string' && /^[=+\-@]/.test(text)) text = "'" + text;
        return '"' + text.replaceAll('"', '""') + '"';
    };
    const rows = [result.columns.map(column => cell(column.label)).join(','),
        ...result.rows.map(row => result.columns.map(column => cell(row[column.key])).join(','))];
    return '\uFEFF' + rows.join('\r\n');
}
