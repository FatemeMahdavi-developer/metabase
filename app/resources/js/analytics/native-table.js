let searchIdentifier = 0;

function templateError(part) {
    return new Error('قالب جدول فیلامنت ناقص یا ناسازگار است: ' + part + '؛ قالب‌های Blade و فایل‌های build باید از یک نسخه باشند.');
}

// Fail with the exact template part instead of an unhelpful null-property error.
export function nativeTableNode(root, selector, part) {
    const node = root.querySelector(selector);
    if (!node) throw templateError(part + ' (' + selector + ')');
    return node;
}

// These nodes are rendered by Filament's Blade components once per workbench page.
export function nativeTablePart(name) {
    const template = document.getElementById('analytics-native-table-' + name);
    if (!template?.content?.firstElementChild) throw templateError('analytics-native-table-' + name);
    const root = template.content.firstElementChild.cloneNode(true);
    // Binding metadata belongs to our template, not the host component's markup.
    Object.assign(root.dataset, template.dataset);
    // Preserve Vendor markup while the client handles external query results.
    for (const node of [root, ...root.querySelectorAll('*')]) {
        if (node.classList.contains('animate-spin') && [...node.attributes].some(attr => attr.name.startsWith('wire:loading'))) { node.remove(); continue; }
        for (const attr of [...node.attributes]) if (attr.name.startsWith('wire:') || attr.name.startsWith('x-')) node.removeAttribute(attr.name);
    }
    return root;
}

export function nativeTableElement({ result, columns, rows, formatCell, settings = {}, search = null, sort = null, pagination = null, columnActions = false, rowAction = '', interactive = true }) {
    const root = nativeTablePart('shell');
    const toolbar = nativeTableNode(root, '.mb-native-table-toolbar', 'shell/search');
    if (search === null) toolbar.remove();
    else {
        const input = nativeTableNode(toolbar, 'input', 'shell/search/input');
        input.dataset.resultSearch = ''; input.value = search;
        input.id = 'analytics-result-search-' + ++searchIdentifier;
        const label = toolbar.querySelector('label');
        if (label) label.htmlFor = input.id;
    }
    const table = nativeTableNode(root, 'table', 'shell/table');
    table.classList.add('fi-ta-table');
    // Host overrides may omit empty sections. Restore semantic containers only;
    // headers, rows and cells still come from the host's Filament components.
    const head = table.tHead || table.createTHead();
    const headerRow = head.rows[0] || head.insertRow();
    const body = table.tBodies[0] || table.createTBody();
    headerRow.replaceChildren(...columns.map(column => {
        const direction = sort?.key === column.key ? (sort.direction === 1 ? 'asc' : 'desc') : 'none';
        const header = nativeTablePart('header-' + direction);
        const control = nativeTableNode(header, '[data-table-sort]', 'header-' + direction);
        control.dataset.tableSort = column.key;
        control.title = (columnActions ? 'عملیات ستون ' : 'مرتب‌سازی ') + column.label;
        control.setAttribute('aria-label', control.title);
        nativeTableNode(control, '[data-native-header-label]', 'header-' + direction + '/label').textContent = column.label;
        if (!interactive) {
            const label = document.createElement('span');
            label.textContent = column.label;
            control.replaceWith(label);
        }
        return header;
    }));
    body.replaceChildren(...rows.map(row => {
        const record = nativeTablePart('row');
        const index = result.rows.indexOf(row);
        if (rowAction) { record.dataset.action = rowAction; record.dataset.row = index; record.style.cursor = 'pointer'; }
        record.replaceChildren(...columns.map(column => {
            const cell = nativeTablePart('cell');
            cell.dataset.column = column.key;
            cell.dataset.rowIndex = index;
            cell.title = settings._cell_title?.(column.key) || '';
            const label = nativeTableNode(cell, '[data-native-cell-label]', 'cell/label');
            label.textContent = formatCell(row, column);
            if (column.type === 'number') cell.classList.add('mb-number');
            if (['number', 'date'].includes(column.type)) label.dir = 'ltr';
            return cell;
        }));
        return record;
    }));
    nativeTableNode(root, '.fi-ta-empty-state', 'shell/empty-state').hidden = rows.length > 0;
    if (pagination) root.append(pagination);
    return root;
}
