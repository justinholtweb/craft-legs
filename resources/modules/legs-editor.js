/**
 * Legs — the grid editor.
 *
 * One editor for both places a grid is edited: the table screen and an inline Legs field on an
 * entry. It edits the same JSON document the PHP side reads and writes (`TableData`), so nothing
 * about the format is duplicated in a second shape here.
 *
 * Plain DOM, no framework: the `legs:grid` Vue control (`grid-control.js`) mounts it into an
 * element, hands it the value, and passes every change back up as the control's value.
 *
 * Cells are `contenteditable` rather than inputs, which buys three things at once: rich text in a
 * cell without a second editor, native paste of formatted content, and — the important one — a
 * paste event that can see a whole spreadsheet on the clipboard and expand it into the grid
 * instead of dropping it into one cell.
 */

const UNDO_LIMIT = 60;

function h(tag, attrs = {}, children = []) {
    const el = document.createElement(tag);

    Object.keys(attrs).forEach((key) => {
        const value = attrs[key];

        if (key === 'class') {
            el.className = value;
        } else if (key === 'text') {
            el.textContent = value;
        } else if (key === 'html') {
            el.innerHTML = value;
        } else if (value !== null && value !== false && value !== undefined) {
            el.setAttribute(key, value === true ? '' : value);
        }
    });

    children.forEach((child) => child && el.appendChild(child));

    return el;
}

export function columnName(index) {
    let name = '';
    index += 1;

    while (index > 0) {
        const remainder = (index - 1) % 26;
        name = String.fromCharCode(65 + remainder) + name;
        index = Math.floor((index - 1) / 26);
    }

    return name;
}

/** Parses a spreadsheet paste: tab-delimited, with quoted cells for embedded tabs/newlines. */
export function parseDelimited(text, delimiter) {
    const rows = [];
    let row = [];
    let cell = '';
    let quoted = false;

    for (let i = 0; i < text.length; i++) {
        const char = text[i];

        if (quoted) {
            if (char === '"') {
                if (text[i + 1] === '"') {
                    cell += '"';
                    i++;
                } else {
                    quoted = false;
                }
            } else {
                cell += char;
            }
            continue;
        }

        if (char === '"' && cell === '') {
            quoted = true;
        } else if (char === delimiter) {
            row.push(cell);
            cell = '';
        } else if (char === '\n') {
            row.push(cell);
            rows.push(row);
            row = [];
            cell = '';
        } else if (char !== '\r') {
            cell += char;
        }
    }

    if (cell !== '' || row.length) {
        row.push(cell);
        rows.push(row);
    }

    return rows;
}

export function sniffDelimiter(text) {
    const sample = text.split('\n').slice(0, 10);
    let best = '\t';
    let bestScore = -1;

    ['\t', ',', ';', '|'].forEach((delimiter) => {
        const counts = sample.map((line) => line.split(delimiter).length - 1);
        const max = Math.max(...counts);

        if (max === 0) {
            return;
        }

        const consistent = counts.every((count) => count === counts[0]);
        const score = max * (consistent ? 10 : 1);

        if (score > bestScore) {
            bestScore = score;
            best = delimiter;
        }
    });

    return best;
}

/**
 * Squares the grid up, exactly as `TableData::normalize()` does on the PHP side. Both ends
 * enforce it because both ends are entry points: the editor must never *show* a ragged grid, and
 * the server must never *store* one, whatever posted it.
 */
export function normalize(state) {
    state = state && typeof state === 'object' ? state : {};
    let cells = Array.isArray(state.cells) ? state.cells : [];

    const colCount = cells.reduce((max, row) => Math.max(max, Array.isArray(row) ? row.length : 0), 0) || 1;

    if (!cells.length) {
        cells = [['']];
    }

    cells = cells.map((row) => {
        row = Array.isArray(row) ? row.slice() : [];

        while (row.length < colCount) {
            row.push('');
        }

        return row.slice(0, colCount).map((cell) => (typeof cell === 'string' ? cell : String(cell ?? '')));
    });

    // Plain objects, whatever came in: an empty PHP array arrives as `[]`.
    const plain = (item) => (item && typeof item === 'object' && !Array.isArray(item) ? { ...item } : {});

    const columns = (Array.isArray(state.columns) ? state.columns.slice(0, colCount) : []).map(plain);
    while (columns.length < colCount) {
        columns.push({});
    }

    const rows = (Array.isArray(state.rows) ? state.rows.slice(0, cells.length) : []).map(plain);
    while (rows.length < cells.length) {
        rows.push({});
    }

    const headerRows = Math.min(Math.max(0, parseInt(state.headerRows, 10) || 0), cells.length);
    const footerRows = Math.min(Math.max(0, parseInt(state.footerRows, 10) || 0), cells.length - headerRows);

    const merges = (Array.isArray(state.merges) ? state.merges : []).filter((merge) => merge
        && (merge.rowspan > 1 || merge.colspan > 1)
        && merge.row + merge.rowspan <= cells.length
        && merge.col + merge.colspan <= colCount);

    return { cells, columns, rows, headerRows, footerRows, merges };
}

export class Editor {
    /**
     * @param {HTMLElement} root
     * @param {{value?: object, pro?: boolean, readOnly?: boolean, labels?: object, onChange?: function}} options
     */
    constructor(root, options = {}) {
        this.root = root;
        this.isPro = !!options.pro;
        this.readOnly = !!options.readOnly;
        this.labels = options.labels || {};
        this.onChange = options.onChange || (() => {});
        this.state = normalize(options.value);
        this.undoStack = [];
        this.redoStack = [];
        this.selectedRow = null;
        this.selectedCol = null;
        this.focus = { row: 0, col: 0 };

        this.build();
        this.render(false);
    }

    label(key, fallback) {
        return this.labels[key] || fallback;
    }

    /** Takes a value from outside (an undo of the whole form, a copied value), unless it is ours. */
    setValue(value) {
        const next = normalize(value);

        if (JSON.stringify(next) === JSON.stringify(this.state)) {
            return;
        }

        this.state = next;
        this.render(false);
    }

    write() {
        this.onChange(JSON.parse(JSON.stringify(this.state)));
    }

    snapshot() {
        this.undoStack.push(JSON.stringify(this.state));

        if (this.undoStack.length > UNDO_LIMIT) {
            this.undoStack.shift();
        }

        this.redoStack.length = 0;
    }

    undo() {
        if (!this.undoStack.length) {
            return;
        }

        this.redoStack.push(JSON.stringify(this.state));
        this.state = normalize(JSON.parse(this.undoStack.pop()));
        this.render();
    }

    redo() {
        if (!this.redoStack.length) {
            return;
        }

        this.undoStack.push(JSON.stringify(this.state));
        this.state = normalize(JSON.parse(this.redoStack.pop()));
        this.render();
    }

    build() {
        this.root.classList.add('legs-editor');
        this.toolbar = h('div', { class: 'legs-editor-toolbar', role: 'toolbar', 'aria-label': this.label('toolbar', 'Grid') });
        this.scroll = h('div', { class: 'legs-editor-scroll' });
        this.status = h('span', { class: 'legs-editor-status', 'aria-live': 'polite' });
        this.footer = h('div', { class: 'legs-editor-footer' }, [
            h('span', { class: 'legs-editor-hint', text: this.label('hint', 'Tab / Enter move · paste a spreadsheet into any cell to fill the grid') }),
            h('span', { class: 'legs-spacer' }),
            this.status,
        ]);

        if (!this.readOnly) {
            [
                ['rowAbove', 'Row above', () => this.insertRow(this.focus.row, 'above')],
                ['rowBelow', 'Row below', () => this.insertRow(this.focus.row, 'below')],
                ['columnLeft', 'Column left', () => this.insertColumn(this.focus.col, 'left')],
                ['columnRight', 'Column right', () => this.insertColumn(this.focus.col, 'right')],
                ['deleteRow', 'Delete row', () => this.deleteRow(this.selectedRow ?? this.focus.row)],
                ['deleteColumn', 'Delete column', () => this.deleteColumn(this.selectedCol ?? this.focus.col)],
                ['headerRow', 'Header row', () => this.toggleHeader()],
                ['footerRow', 'Footer row', () => this.toggleFooter()],
                ['transpose', 'Transpose', () => this.transpose()],
                ['pasteData', 'Paste data…', () => this.openPaste()],
                ['undo', 'Undo', () => this.undo()],
                ['redo', 'Redo', () => this.redo()],
            ].forEach(([key, fallback, action]) => {
                const button = h('button', { type: 'button', class: 'legs-editor-button', text: this.label(key, fallback) });
                button.addEventListener('click', (event) => {
                    event.preventDefault();
                    action();
                });
                this.toolbar.appendChild(button);
            });
        }

        this.root.replaceChildren(this.toolbar, this.scroll, this.footer);
    }

    render(notify = true) {
        const state = this.state;
        const colCount = state.cells[0].length;

        const table = h('table', { class: 'legs-editor-grid' });
        const headRow = h('tr', {}, [h('th', { class: 'legs-corner' })]);

        for (let c = 0; c < colCount; c++) {
            const th = h('th', {
                class: 'legs-colhead' + (this.selectedCol === c ? ' is-selected' : ''),
                text: columnName(c),
                scope: 'col',
            });
            th.addEventListener('click', () => {
                this.selectedCol = this.selectedCol === c ? null : c;
                this.selectedRow = null;
                this.render(false);
            });
            headRow.appendChild(th);
        }

        table.appendChild(h('thead', {}, [headRow]));
        const tbody = h('tbody');

        state.cells.forEach((row, r) => {
            const classes = ['legs-editor-row'];

            if (r < state.headerRows) classes.push('is-header');
            if (state.footerRows > 0 && r >= state.cells.length - state.footerRows) classes.push('is-footer');
            if (state.rows[r] && state.rows[r].hidden) classes.push('is-hidden');

            const tr = h('tr', { class: classes.join(' ') });
            const rowHead = h('th', {
                class: 'legs-rowhead' + (this.selectedRow === r ? ' is-selected' : ''),
                text: String(r + 1),
                scope: 'row',
            });
            rowHead.addEventListener('click', () => {
                this.selectedRow = this.selectedRow === r ? null : r;
                this.selectedCol = null;
                this.render(false);
            });
            tr.appendChild(rowHead);

            row.forEach((cell, c) => {
                if (this.isCovered(r, c)) {
                    return;
                }

                const merge = this.mergeAt(r, c);
                const td = h('td', {
                    colspan: merge && merge.colspan > 1 ? merge.colspan : null,
                    rowspan: merge && merge.rowspan > 1 ? merge.rowspan : null,
                });

                td.appendChild(h('div', {
                    class: 'legs-editor-cell' + (cell.trim().charAt(0) === '=' ? ' is-formula' : ''),
                    contenteditable: this.readOnly ? 'false' : 'true',
                    'aria-label': columnName(c) + (r + 1),
                    'data-row': r,
                    'data-col': c,
                    html: cell,
                }));
                tr.appendChild(td);
            });

            tbody.appendChild(tr);
        });

        table.appendChild(tbody);
        this.scroll.replaceChildren(table);

        this.bindCells();
        this.status.textContent = `${state.cells.length} × ${colCount}`;

        if (notify) {
            this.write();
        }
    }

    bindCells() {
        if (this.readOnly) {
            return;
        }

        this.scroll.querySelectorAll('.legs-editor-cell').forEach((cell) => {
            const row = parseInt(cell.getAttribute('data-row'), 10);
            const col = parseInt(cell.getAttribute('data-col'), 10);

            cell.addEventListener('focus', () => {
                this.focus = { row, col };
            });

            cell.addEventListener('input', () => {
                // Text edits do not re-render: rebuilding the table under a caret would move it
                // to the start of the cell on every keystroke.
                this.state.cells[row][col] = cell.innerHTML;
                this.write();
            });

            cell.addEventListener('blur', () => {
                cell.classList.toggle('is-formula', cell.textContent.trim().charAt(0) === '=');
            });

            cell.addEventListener('keydown', (event) => {
                if (event.key === 'Tab') {
                    event.preventDefault();
                    this.move(row, col, event.shiftKey ? -1 : 1, 0);
                } else if (event.key === 'Enter' && !event.shiftKey) {
                    event.preventDefault();
                    this.move(row, col, 0, 1);
                } else if ((event.metaKey || event.ctrlKey) && event.key === 'z') {
                    event.preventDefault();
                    event.stopPropagation();
                    if (event.shiftKey) {
                        this.redo();
                    } else {
                        this.undo();
                    }
                }
            });

            cell.addEventListener('paste', (event) => {
                const text = (event.clipboardData || window.clipboardData).getData('text/plain');

                if (!text || (!text.includes('\t') && !text.includes('\n'))) {
                    return;
                }

                // A multi-cell paste means the grid, not the cell.
                event.preventDefault();
                this.snapshot();
                const clean = text.replace(/\r\n/g, '\n').replace(/\n+$/, '');
                this.pasteGrid(row, col, parseDelimited(clean, sniffDelimiter(clean)));
            });
        });
    }

    move(row, col, dx, dy) {
        const colCount = this.state.cells[0].length;
        const next = { row: row + dy, col: col + dx };

        if (next.col >= colCount) {
            next.col = 0;
            next.row += 1;
        } else if (next.col < 0) {
            next.col = colCount - 1;
            next.row -= 1;
        }

        // Tabbing off the last cell grows the table, which is how a spreadsheet behaves and how
        // an author expects to add a row without reaching for the toolbar.
        if (next.row >= this.state.cells.length) {
            this.snapshot();
            this.state.cells.push(new Array(colCount).fill(''));
            this.state.rows.push({});
            this.render();
        }

        if (next.row < 0) {
            return;
        }

        const target = this.scroll.querySelector(`.legs-editor-cell[data-row="${next.row}"][data-col="${next.col}"]`);

        if (target) {
            target.focus();
            const selection = window.getSelection();
            const range = document.createRange();
            range.selectNodeContents(target);
            range.collapse(false);
            selection.removeAllRanges();
            selection.addRange(range);
        }
    }

    pasteGrid(row, col, rows) {
        const state = this.state;
        const neededCols = col + Math.max(...rows.map((r) => r.length));
        const neededRows = row + rows.length;

        while (state.cells.length < neededRows) {
            state.cells.push([]);
            state.rows.push({});
        }

        state.cells = state.cells.map((existing) => {
            const copy = existing.slice();
            while (copy.length < neededCols) {
                copy.push('');
            }
            return copy;
        });

        while (state.columns.length < neededCols) {
            state.columns.push({});
        }

        rows.forEach((cells, r) => {
            cells.forEach((value, c) => {
                state.cells[row + r][col + c] = value;
            });
        });

        this.state = normalize(state);
        this.render();
    }

    insertRow(index, where) {
        this.snapshot();
        const at = where === 'above' ? index : index + 1;
        const colCount = this.state.cells[0].length;
        this.state.cells.splice(at, 0, new Array(colCount).fill(''));
        this.state.rows.splice(at, 0, {});

        if (at < this.state.headerRows) {
            this.state.headerRows++;
        }

        this.state = normalize(this.state);
        this.render();
    }

    insertColumn(index, where) {
        this.snapshot();
        const at = where === 'left' ? index : index + 1;
        this.state.cells.forEach((row) => row.splice(at, 0, ''));
        this.state.columns.splice(at, 0, {});
        this.state = normalize(this.state);
        this.render();
    }

    deleteRow(index) {
        if (this.state.cells.length <= 1) {
            return;
        }

        this.snapshot();
        this.state.cells.splice(index, 1);
        this.state.rows.splice(index, 1);

        if (index < this.state.headerRows) {
            this.state.headerRows--;
        }

        this.selectedRow = null;
        this.state = normalize(this.state);
        this.render();
    }

    deleteColumn(index) {
        if (this.state.cells[0].length <= 1) {
            return;
        }

        this.snapshot();
        this.state.cells.forEach((row) => row.splice(index, 1));
        this.state.columns.splice(index, 1);
        this.selectedCol = null;
        this.state = normalize(this.state);
        this.render();
    }

    toggleHeader() {
        this.snapshot();
        this.state.headerRows = this.state.headerRows ? 0 : 1;
        this.state = normalize(this.state);
        this.render();
    }

    toggleFooter() {
        this.snapshot();
        this.state.footerRows = this.state.footerRows ? 0 : 1;
        this.state = normalize(this.state);
        this.render();
    }

    transpose() {
        this.snapshot();
        const cells = this.state.cells;
        const transposed = [];

        for (let c = 0; c < cells[0].length; c++) {
            transposed.push(cells.map((row) => row[c]));
        }

        this.state = normalize({ cells: transposed, headerRows: this.state.headerRows, footerRows: 0 });
        this.render();
    }

    /** A native dialog: no Garnish in the Craft 6 control panel, and none needed. */
    openPaste() {
        const textarea = h('textarea', {
            class: 'legs-editor-paste',
            rows: 10,
            'aria-label': this.label('pasteData', 'Paste data'),
            placeholder: this.label('pastePlaceholder', 'Paste CSV or spreadsheet data here…'),
        });
        const checkbox = h('input', { type: 'checkbox', checked: true });
        const replace = h('label', { class: 'legs-editor-replace' }, [
            checkbox,
            document.createTextNode(' ' + this.label('replaceAll', 'Replace the whole table')),
        ]);
        const cancel = h('button', { type: 'button', class: 'legs-editor-button', text: this.label('cancel', 'Cancel') });
        const submit = h('button', { type: 'button', class: 'legs-editor-button is-primary', text: this.label('import', 'Import') });
        const dialog = h('dialog', { class: 'legs-editor-dialog', 'aria-label': this.label('pasteData', 'Paste data') }, [
            h('h2', { text: this.label('pasteData', 'Paste data') }),
            textarea,
            replace,
            h('div', { class: 'legs-editor-dialog-buttons' }, [cancel, submit]),
        ]);

        const close = () => {
            dialog.close();
            dialog.remove();
        };

        cancel.addEventListener('click', close);
        dialog.addEventListener('cancel', (event) => {
            event.preventDefault();
            close();
        });
        submit.addEventListener('click', () => {
            const text = textarea.value.replace(/\r\n/g, '\n').replace(/\n+$/, '');

            if (text) {
                this.snapshot();
                const rows = parseDelimited(text, sniffDelimiter(text));

                if (checkbox.checked) {
                    this.state = normalize({ cells: rows, headerRows: this.state.headerRows });
                    this.render();
                } else {
                    this.pasteGrid(this.focus.row, this.focus.col, rows);
                }
            }

            close();
        });

        document.body.appendChild(dialog);
        dialog.showModal();
        textarea.focus();
    }

    mergeAt(row, col) {
        return this.state.merges.find((merge) => merge.row === row && merge.col === col) || null;
    }

    isCovered(row, col) {
        return this.state.merges.some((merge) => {
            if (merge.row === row && merge.col === col) {
                return false;
            }

            return row >= merge.row && row < merge.row + merge.rowspan
                && col >= merge.col && col < merge.col + merge.colspan;
        });
    }
}
