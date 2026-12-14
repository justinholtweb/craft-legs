/**
 * Legs — the table picker.
 *
 * `openPicker()` puts a dialog on screen listing the library and resolves with the chosen table
 * plus any presentation overrides for this embed only — or null when the author cancels. The
 * CKEditor plugin calls it.
 *
 * Clicking a table inserts it straight away — the common case should not cost a second click.
 * The gear opens the overrides pane for the case where this one appearance differs.
 *
 * Plain DOM on a native <dialog>: no Garnish in the Craft 6 control panel, and none needed. The
 * list and every string in it come from `legs/embeds/tables`, so this file carries no dictionary.
 */

import { getCpUrl, http } from '@craftcms/cp';

let cache = null;

async function fetchTables() {
    if (!cache) {
        const { data } = await http.get(getCpUrl('legs/embeds/tables'));
        cache = data;
    }

    return cache;
}

function el(tag, attrs = {}, children = []) {
    const node = document.createElement(tag);

    Object.keys(attrs).forEach((key) => {
        const value = attrs[key];

        if (key === 'text') {
            node.textContent = value;
        } else if (key === 'class') {
            node.className = value;
        } else if (value !== null && value !== false && value !== undefined) {
            node.setAttribute(key, value === true ? '' : value);
        }
    });

    children.forEach((child) => child && node.appendChild(child));

    return node;
}

/** `{compact: true, perPage: 10}` → `compact,perPage=10`, matching RenderOptions::parseEmbedOptions(). */
export function toEmbedOptions(overrides = {}) {
    return Object.keys(overrides).map((name) => {
        const value = overrides[name];

        if (value === true) return name;
        if (value === false) return `!${name}`;

        return `${name}=${value}`;
    }).join(',');
}

function optionsPane(data, table, onInsert) {
    const overrides = {};
    const pane = el('div', { class: 'legs-picker-options' });

    pane.appendChild(el('p', { class: 'legs-picker-meta', text: data.labels.inherit }));

    data.options.forEach((option) => {
        if (option.pro && !data.isPro) {
            return;
        }

        const row = el('label', { class: 'legs-picker-option' });

        if (option.type === 'number') {
            const number = el('input', { type: 'number', min: '1', placeholder: '25' });
            number.addEventListener('input', () => {
                if (number.value === '') {
                    delete overrides[option.name];
                } else {
                    overrides[option.name] = parseInt(number.value, 10);
                }
            });
            row.append(el('span', { text: option.label }), number);
        } else {
            // Three states, because "leave it alone" is the default and is not the same as
            // "off": an unchecked box would otherwise silently override the table.
            const select = el('select');
            [['', '—'], ['1', data.labels.on], ['0', data.labels.off]].forEach(([value, text]) => {
                select.appendChild(el('option', { value, text }));
            });
            select.addEventListener('change', () => {
                if (select.value === '') {
                    delete overrides[option.name];
                } else {
                    overrides[option.name] = select.value === '1';
                }
            });
            row.append(el('span', { text: option.label }), select);
        }

        pane.appendChild(row);
    });

    const insert = el('button', { type: 'button', class: 'legs-editor-button is-primary', text: data.labels.insert });
    insert.addEventListener('click', () => onInsert(table, overrides));
    pane.appendChild(el('div', { class: 'legs-picker-actions' }, [insert]));

    return pane;
}

/**
 * @returns {Promise<{table: object, overrides: object}|null>}
 */
export function openPicker() {
    return new Promise((resolve) => {
        const heading = el('h2', { class: 'legs-picker-heading', text: '…' });
        const list = el('div', { class: 'legs-picker-list is-loading', 'aria-busy': 'true' });
        const cancel = el('button', { type: 'button', class: 'legs-editor-button', text: '…' });
        const dialog = el('dialog', { class: 'legs-picker' }, [
            el('div', { class: 'legs-picker-body' }, [heading, list]),
            el('div', { class: 'legs-picker-footer' }, [cancel]),
        ]);

        let settled = false;

        const finish = (result) => {
            if (settled) return;
            settled = true;
            dialog.close();
            dialog.remove();
            resolve(result);
        };

        cancel.addEventListener('click', () => finish(null));
        dialog.addEventListener('cancel', (event) => {
            event.preventDefault();
            finish(null);
        });
        dialog.addEventListener('click', (event) => {
            // A click on the backdrop lands on the dialog itself.
            if (event.target === dialog) finish(null);
        });

        document.body.appendChild(dialog);
        dialog.showModal();

        const insert = (table, overrides) => finish({ table, overrides: overrides || {} });

        fetchTables().then((data) => {
            heading.textContent = data.labels.title;
            dialog.setAttribute('aria-label', data.labels.title);
            cancel.textContent = data.labels.cancel;
            list.classList.remove('is-loading');
            list.removeAttribute('aria-busy');

            if (!data.tables.length) {
                const link = data.newTableUrl
                    ? el('a', { href: data.newTableUrl, text: data.labels.createOne })
                    : null;
                list.replaceChildren(el('p', {}, [document.createTextNode(data.labels.empty + ' '), link]));

                return;
            }

            list.replaceChildren();

            data.tables.forEach((table) => {
                const choose = el('button', { type: 'button', class: 'legs-picker-item' }, [
                    el('span', { class: 'legs-picker-title', text: table.title }),
                    el('span', { class: 'legs-picker-meta', text: `${table.handle} · ${table.size}` }),
                ]);
                choose.addEventListener('click', () => insert(table));

                const gear = el('button', {
                    type: 'button',
                    class: 'legs-picker-gear',
                    title: data.labels.options,
                    'aria-label': `${data.labels.options}: ${table.title}`,
                    text: '⚙',
                });
                gear.addEventListener('click', () => {
                    heading.textContent = table.title;
                    list.replaceChildren(optionsPane(data, table, insert));
                });

                list.appendChild(el('div', { class: 'legs-picker-row' }, [choose, gear]));
            });

            list.querySelector('button')?.focus();
        }).catch(() => {
            list.classList.remove('is-loading');
            list.textContent = 'Couldn’t load tables.';
        });
    });
}

/** Called when the library changes, so a picker opened later does not show a stale list. */
export function clearCache() {
    cache = null;
}
