/**
 * Legs — control panel bootstrap, loaded on every CP page.
 *
 * A classic script (Craft emits plugin scripts as `<script defer>`), so it registers the grid
 * control with the CP's Vue app and leaves the component itself to an ES module loaded on demand.
 * That module imports `vue` through the CP's import map, which is why Legs needs no build step on
 * Craft 6 either.
 *
 * Published as `…/js/legs-cp.js`; the modules sit beside it under `…/modules/`. The `?v=`
 * cache-buster Craft adds to this script is carried over to them, so a new release is never
 * served from an old module.
 */
(function () {
    'use strict';

    var script = document.currentScript;

    if (!script || !window.Cp || typeof window.Cp.booting !== 'function') {
        return;
    }

    var self = new URL(script.src, window.location.href);

    function moduleUrl(file) {
        var url = new URL('../modules/' + file, self);
        url.search = self.search;

        return url.href;
    }

    window.Legs = window.Legs || {};
    window.Legs.moduleUrl = moduleUrl;

    window.Cp.booting(function (app) {
        app.$components.register('legs:grid', function () {
            return import(moduleUrl('grid-control.js'));
        });
    });
})();
