(function () {
    'use strict';

    var root = document.querySelector('[data-mobile-checkin]');
    if (!root) {
        return;
    }

    var config = {};
    try {
        config = JSON.parse(root.getAttribute('data-config') || '{}');
    } catch (error) {
        config = {};
    }

    var endpoint = config.endpoint || '/attendance/mobile-check-in';
    var syncTag = config.syncTag || 'corpms-mobile-checkin';
    var geofenceEnabled = config.geofenceEnabled === true;
    var DB_NAME = 'corpms-mobile-checkin';
    var STORE = 'queue';
    var flushing = false;
    var geo = { lat: null, lng: null, accuracy: null };

    var statusNode = root.querySelector('[data-status]');
    var queueList = document.querySelector('[data-queue-list]');
    var queueEmpty = document.querySelector('[data-queue-empty]');
    var queueCount = document.querySelector('[data-queue-count]');
    var flushButton = document.querySelector('[data-flush]');
    var connectionNode = document.querySelector('[data-connection]');
    var timeInput = root.querySelector('[data-event-time]');

    function setStatus(text) {
        if (statusNode) {
            statusNode.textContent = text || '';
        }
    }

    function csrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? (meta.getAttribute('content') || '') : '';
    }

    function openDb() {
        return new Promise(function (resolve, reject) {
            if (!('indexedDB' in window)) {
                reject(new Error('IndexedDB unavailable'));
                return;
            }
            var request = indexedDB.open(DB_NAME, 1);
            request.onupgradeneeded = function () {
                var db = request.result;
                if (!db.objectStoreNames.contains(STORE)) {
                    db.createObjectStore(STORE, { keyPath: 'event_uuid' });
                }
            };
            request.onsuccess = function () { resolve(request.result); };
            request.onerror = function () { reject(request.error); };
        });
    }

    function runStore(mode, handler) {
        return openDb().then(function (db) {
            return new Promise(function (resolve, reject) {
                var tx = db.transaction(STORE, mode);
                var store = tx.objectStore(STORE);
                var result;
                try {
                    result = handler(store);
                } catch (error) {
                    reject(error);
                    return;
                }
                tx.oncomplete = function () {
                    db.close();
                    resolve(result && typeof result.result !== 'undefined' ? result.result : result);
                };
                tx.onerror = function () {
                    db.close();
                    reject(tx.error);
                };
                tx.onabort = function () {
                    db.close();
                    reject(tx.error);
                };
            });
        });
    }

    function putItem(item) {
        return runStore('readwrite', function (store) { return store.put(item); });
    }

    function allItems() {
        return runStore('readonly', function (store) { return store.getAll(); });
    }

    function deleteItem(uuid) {
        return runStore('readwrite', function (store) { return store.delete(uuid); });
    }

    function uuid() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return 'mob-' + window.crypto.randomUUID();
        }
        return 'mob-' + Date.now() + '-' + Math.random().toString(36).slice(2);
    }

    function renderQueue(items) {
        if (queueCount) {
            queueCount.textContent = String(items.length);
        }
        if (queueEmpty) {
            queueEmpty.hidden = items.length > 0;
        }
        if (flushButton) {
            flushButton.hidden = items.length === 0;
        }
        if (!queueList) {
            return;
        }
        queueList.hidden = items.length === 0;
        queueList.textContent = '';
        items.forEach(function (item) {
            var li = document.createElement('li');
            li.className = 'list-group-item d-flex justify-content-between align-items-center';
            var label = document.createElement('span');
            label.textContent = (item.direction === 'out' ? 'OUT' : 'IN') + ' · ' + item.timestamp;
            var hint = document.createElement('small');
            hint.className = 'text-secondary';
            hint.textContent = item.event_uuid.slice(0, 12);
            li.appendChild(label);
            li.appendChild(hint);
            queueList.appendChild(li);
        });
    }

    function refreshQueue() {
        return allItems().then(function (items) {
            renderQueue(items || []);
            return items || [];
        }).catch(function () {
            renderQueue([]);
            return [];
        });
    }

    function captureLocation() {
        if (!geofenceEnabled || !navigator.geolocation) {
            return Promise.resolve();
        }

        geo = { lat: null, lng: null, accuracy: null };

        return new Promise(function (resolve) {
            navigator.geolocation.getCurrentPosition(function (position) {
                geo = {
                    lat: position.coords.latitude,
                    lng: position.coords.longitude,
                    accuracy: position.coords.accuracy
                };
                resolve();
            }, function () {
                setStatus('Геолокация недоступна — отметка может получить статус конфликта.');
                resolve();
            }, { enableHighAccuracy: true, timeout: 7000, maximumAge: 60000 });
        });
    }

    function payloadFromForm() {
        var directionInput = root.querySelector('input[name="direction"]:checked');
        var rawTime = timeInput && timeInput.value ? timeInput.value : '';
        var occurredAt = rawTime ? new Date(rawTime) : new Date();

        return {
            event_uuid: uuid(),
            direction: directionInput ? directionInput.value : 'in',
            timestamp: occurredAt.toISOString(),
            lat: geo.lat,
            lng: geo.lng,
            accuracy: geo.accuracy
        };
    }

    function send(item) {
        return fetch(endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken()
            },
            body: JSON.stringify(item)
        });
    }

    function flush() {
        if (flushing) {
            return Promise.resolve();
        }
        flushing = true;

        return allItems().then(function (items) {
            var queue = items || [];
            var index = 0;

            function next() {
                if (index >= queue.length) {
                    return Promise.resolve();
                }
                var item = queue[index++];

                return send(item).then(function (response) {
                    // 403/422 — финальный отказ сервера, повтор не имеет смысла.
                    // 419 (истёк CSRF) и 5xx оставляем в очереди для следующей попытки.
                    if (response.ok || response.status === 403 || response.status === 422) {
                        return deleteItem(item.event_uuid).then(function () {
                            setStatus(response.ok ? 'Отметка отправлена.' : 'Отметка отклонена сервером.');
                            return next();
                        });
                    }
                    setStatus('Отправка будет повторена позже.');
                    return Promise.resolve();
                }).catch(function () {
                    setStatus('Нет сети — отметка осталась в очереди.');
                    return Promise.resolve();
                });
            }

            return next();
        }).catch(function () {
            setStatus('Не удалось прочитать локальную очередь.');
        }).then(function () {
            flushing = false;
            return refreshQueue();
        });
    }

    var form = root.querySelector('[data-checkin-form]');
    if (form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            captureLocation().then(function () {
                var item = payloadFromForm();

                return putItem(item).then(function () {
                    setStatus('Отметка сохранена локально.');
                    return refreshQueue();
                }).then(function () {
                    if (navigator.onLine) {
                        return flush();
                    }
                    if ('serviceWorker' in navigator && navigator.serviceWorker.ready) {
                        return navigator.serviceWorker.ready.then(function (registration) {
                            if (registration.sync && typeof registration.sync.register === 'function') {
                                return registration.sync.register(syncTag).catch(function () {});
                            }
                            return null;
                        }).catch(function () {});
                    }
                    return null;
                });
            }).catch(function () {
                setStatus('Не удалось сохранить отметку в браузере.');
            });
        });
    }

    if (flushButton) {
        flushButton.addEventListener('click', function () { flush(); });
    }

    window.addEventListener('online', function () {
        if (connectionNode) {
            connectionNode.textContent = 'Сеть доступна';
        }
        flush();
    });

    window.addEventListener('offline', function () {
        if (connectionNode) {
            connectionNode.textContent = 'Офлайн — отметки копятся локально';
        }
    });

    if (connectionNode) {
        connectionNode.textContent = navigator.onLine ? 'Сеть доступна' : 'Офлайн — отметки копятся локально';
    }

    // Service worker просит открытую страницу сбросить очередь после sync.
    if ('serviceWorker' in navigator && navigator.serviceWorker.addEventListener) {
        navigator.serviceWorker.addEventListener('message', function (event) {
            if (event.data && event.data.type === 'corpms:flush-mobile-checkin') {
                flush();
            }
        });
    }

    if (timeInput && !timeInput.value) {
        var now = new Date();
        var local = new Date(now.getTime() - now.getTimezoneOffset() * 60000);
        timeInput.value = local.toISOString().slice(0, 16);
    }

    refreshQueue();
})();
