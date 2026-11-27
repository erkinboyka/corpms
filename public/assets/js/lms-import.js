/* P2-3: client-side hints only; the import services enforce the real limits. */
(function () {
    'use strict';

    function ready(fn) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn);
        } else {
            fn();
        }
    }

    ready(function () {
        var form = document.querySelector('[data-lms-import-form]');
        if (!form) { return; }

        var type = form.querySelector('[data-lms-import-type]');
        var file = form.querySelector('[data-lms-import-file]');
        var hint = form.querySelector('[data-lms-import-hint]');
        var submit = form.querySelector('[data-lms-import-submit]');

        function refresh() {
            if (!type || !file || !hint || !submit) { return; }
            var key = type.value === 'captivate' ? 'maxCaptivate' : 'maxScorm';
            var limitMb = Number(file.dataset[key] || 0);
            var sizeMb = file.files && file.files[0] ? file.files[0].size / (1024 * 1024) : 0;

            hint.textContent = 'Лимит ' + type.value.toUpperCase() + ': ' + limitMb + ' МБ'
                + (sizeMb ? ' | Выбран файл: ' + sizeMb.toFixed(1) + ' МБ' : '');
            submit.disabled = sizeMb > limitMb;
            file.setCustomValidity(sizeMb > limitMb ? 'Файл больше лимита ' + limitMb + ' МБ' : '');
        }

        if (type) { type.addEventListener('change', refresh); }
        if (file) { file.addEventListener('change', refresh); }
        refresh();
    });
}());
