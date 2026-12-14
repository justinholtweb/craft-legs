/**
 * Legs — the grid control (`legs:grid`).
 *
 * A Vue component without a build step: an ES module that imports `vue` from the control panel's
 * own import map (Craft shares it so plugin code runs on the CP's Vue instance) and renders with
 * `h()`. Registered by `resources/js/legs-cp.js`.
 *
 * The contract is the one Craft's own controls use. Props: `control` (`props`, `mode`, `path`),
 * `value`, `editable`, `invalid`, `required`. It emits `update:value` with the grid document —
 * `{cells, headerRows, footerRows, columns, rows, merges}`.
 *
 * The editor itself is plain DOM (`legs-editor.js`); this only mounts it and keeps the value in
 * step both ways.
 */

import { defineComponent, h, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Editor } from './legs-editor.js';

export default defineComponent({
    name: 'LegsGridControl',
    props: {
        control: { type: Object, required: true },
        value: { default: null },
        label: { type: String, default: null },
        editable: { type: Boolean, default: true },
        invalid: { type: Boolean, default: false },
        required: { type: Boolean, default: false },
    },
    emits: ['update:value'],
    setup(props, { emit }) {
        const host = ref(null);
        let editor = null;
        let last = null;

        const config = () => props.control?.props ?? {};
        const readOnly = () => !props.editable || (props.control?.mode ?? 'editable') !== 'editable';

        onMounted(() => {
            editor = new Editor(host.value, {
                value: props.value,
                pro: !!config().pro,
                readOnly: readOnly(),
                labels: config().labels ?? {},
                onChange(value) {
                    last = JSON.stringify(value);
                    emit('update:value', value, 'typing');
                },
            });
        });

        // A value from outside — the form reset, a pasted field value, Compare — replaces the
        // grid. Our own echoes are ignored, so the caret survives typing.
        watch(() => props.value, (value) => {
            if (editor && JSON.stringify(value) !== last) {
                editor.setValue(value);
            }
        }, { deep: true });

        onBeforeUnmount(() => {
            editor = null;
        });

        return () => h('div', {
            ref: host,
            class: ['legs-editor', props.invalid ? 'is-invalid' : null],
            'data-legs-editor': '',
        });
    },
});
