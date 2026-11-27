/* P2-3: mastery summary/recalculate for the lesson sidebar. */
(function () {
    'use strict';

    function token() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    function paint(root, data) {
        var score = root.querySelector('[data-mastery-score]');
        var label = root.querySelector('[data-mastery-label]');
        var detail = root.querySelector('[data-mastery-detail]');
        var ring = root.querySelector('.lms-ring');

        if (score) { score.textContent = data.score === null ? '—' : String(data.score); }
        if (ring) { ring.style.setProperty('--lms-progress', (data.score || 0) + '%'); }
        if (label) {
            label.textContent = data.score === null
                ? 'Оценка ещё не рассчитана'
                : (data.passed ? 'Зачтено — Bumi доволен' : 'Пока не зачтено — попробуйте ещё раз');
        }
        if (detail) {
            detail.textContent = 'Порог: ' + data.threshold + ' | Уроков: '
                + data.completed + '/' + data.required + ' | Подсказок Bumi: ' + data.hints;
        }
    }

    function request(url, options) {
        return fetch(url, Object.assign({
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': token()
            }
        }, options || {})).then(function (response) {
            if (!response.ok) { throw new Error('HTTP ' + response.status); }
            return response.json();
        });
    }

    document.querySelectorAll('[data-lms-mastery]').forEach(function (root) {
        var url = root.dataset.masteryUrl;
        var action = root.dataset.masteryAction;
        var button = root.querySelector('[data-mastery-recalc]');

        if (url) {
            request(url).then(function (data) { paint(root, data); }).catch(function () { /* leave placeholder */ });
        }

        if (button && action) {
            button.addEventListener('click', function () {
                button.disabled = true;
                request(action, { method: 'POST' })
                    .then(function (data) { paint(root, data); })
                    .catch(function () {
                        var detail = root.querySelector('[data-mastery-detail]');
                        if (detail) { detail.textContent = 'Не удалось обновить оценку'; }
                    })
                    .then(function () { button.disabled = false; });
            });
        }
    });
}());
