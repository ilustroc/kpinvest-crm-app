import { $, escapeHtml, ready } from '../../core/dom';
import { notify } from '../../core/toast';
import { checkAuthResponse, toSafeInternalUrl } from '../../core/http';
import {
    collectUnseenNotificationEvents,
    notificationEventKey,
} from './notification-events.js';

const POLL_INTERVAL_MS = 60_000;
const NOTIFICATION_SOUND_URL = '/assets/sounds/notification.mp3';

let notificationAudio = null;
let queuedSounds = 0;
let soundPlaying = false;
let audioUnlocked = false;

function getNotificationAudio() {
    if (notificationAudio) return notificationAudio;

    notificationAudio = new Audio(NOTIFICATION_SOUND_URL);
    notificationAudio.volume = 0.35;
    notificationAudio.preload = 'auto';
    notificationAudio.addEventListener('ended', () => {
        soundPlaying = false;
        drainNotificationSoundQueue();
    });
    notificationAudio.addEventListener('error', () => {
        queuedSounds = 0;
        soundPlaying = false;
    });

    return notificationAudio;
}

function drainNotificationSoundQueue() {
    if (soundPlaying || queuedSounds < 1) return;

    const audio = getNotificationAudio();
    queuedSounds -= 1;
    soundPlaying = true;
    audio.currentTime = 0;

    audio.play()
        .then(() => {
            audioUnlocked = true;
        })
        .catch(() => {
            // No acumulamos sonidos que el navegador haya bloqueado.
            queuedSounds = 0;
            soundPlaying = false;
        });
}

function playNotificationSound() {
    try {
        queuedSounds += 1;
        drainNotificationSoundQueue();
    } catch (error) {
        // Si el archivo no existe o el navegador bloquea audio, no rompemos la campanita.
    }
}

function unlockNotificationAudio() {
    if (audioUnlocked || soundPlaying) return;

    try {
        const audio = getNotificationAudio();
        const previousVolume = audio.volume;
        audio.volume = 0;

        audio.play()
            .then(() => {
                audio.pause();
                audio.currentTime = 0;
                audio.volume = previousVolume;
                soundPlaying = false;
                audioUnlocked = true;
            })
            .catch(() => {
                audio.volume = previousVolume;
            });
    } catch (_) {
        // El navegador decidirá si permite el siguiente sonido real.
    }
}

function notificationIcon(module) {
    if (module === 'cna') {
        return '<path d="M4 7.5 12 13l8-5.5M5 6h14a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1Z" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>';
    }

    return '<path d="M8 7h8M8 11h8M8 15h5M6 3h9l3 3v15H6V3Z" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>';
}

function readStoredJson(key, fallback = []) {
    try {
        return JSON.parse(localStorage.getItem(key) || JSON.stringify(fallback));
    } catch (_) {
        return fallback;
    }
}

function writeStorage(key, value) {
    try {
        localStorage.setItem(key, value);
    } catch (_) {
        // El almacenamiento puede estar deshabilitado por privacidad.
    }
}

function showDesktopNotification(notification) {
    if (!document.hidden || !('Notification' in window) || Notification.permission !== 'granted') return;

    const desktop = new Notification(notification.title || 'KP INVEST CRM', {
        body: notification.message || 'Tienes una nueva notificación.',
        tag: notification.id || `${notification.module}:${notification.entity_id}:${notification.estado}`,
        renotify: false,
        icon: '/favicon.ico',
    });

    desktop.onclick = () => {
        window.focus();
        const url = toSafeInternalUrl(notification.action_url);
        if (url && url !== '#') window.location.href = url;
        desktop.close();
    };
}

function setupNotifications(root) {
    const toggle = $('[data-notifications-toggle]', root);
    const panel = $('[data-notifications-panel]', root);
    const list = $('[data-notifications-list]', root);
    const empty = $('[data-notifications-empty]', root);
    const loading = $('[data-notifications-loading]', root);
    const badge = $('[data-notifications-count]', root);
    const markAllButton = $('[data-notifications-mark-all]', root);
    const summary = $('[data-notifications-summary]', root);

    if (!toggle || !panel || !list || !empty || !badge || root.dataset.inited === '1') return;

    root.dataset.inited = '1';

    const csrf = root.dataset.csrf || document.querySelector('meta[name="csrf-token"]')?.content || '';
    const userId = String(root.dataset.userId || 'guest');
    const countStorageKey = `kp_notifications_unread_count:${userId}`;
    const seenStorageKey = `kp_notifications_seen:${userId}`;
    const eventLockName = `kp-notifications-events:${userId}`;
    const seen = new Set(readStoredJson(seenStorageKey).map(String));
    let currentItems = [];
    let pendingActionCount = 0;
    let pollingBaselineReady = false;

    const request = (url, options = {}) => fetch(url, {
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...(options.method && options.method !== 'GET' ? { 'X-CSRF-TOKEN': csrf } : {}),
        },
        ...options,
    }).then((response) => {
        if (!checkAuthResponse(response)) throw new Error('Session expired');
        if (!response.ok) throw new Error(`HTTP ${response.status}`);
        return response.json();
    });

    const synchronizeSeen = (ids = []) => {
        ids.map(String).filter(Boolean).forEach((id) => seen.add(id));
    };

    const markSeenSilently = (items = []) => {
        const stored = readStoredJson(seenStorageKey).map(String);
        const result = collectUnseenNotificationEvents(items, [...stored, ...seen]);

        seen.clear();
        synchronizeSeen(result.seenIds);
        writeStorage(seenStorageKey, JSON.stringify(result.seenIds));
    };

    const claimEvent = async (notification) => {
        const claim = () => {
            const stored = readStoredJson(seenStorageKey).map(String);
            const result = collectUnseenNotificationEvents([notification], [...stored, ...seen]);

            synchronizeSeen(result.seenIds);

            if (!result.unseen.length) return false;

            writeStorage(seenStorageKey, JSON.stringify(result.seenIds));

            return true;
        };

        if (navigator.locks?.request) {
            return navigator.locks.request(eventLockName, claim);
        }

        return claim();
    };

    const updateBadge = (count) => {
        const unread = Number(count || 0);

        if (unread > 0) {
            badge.textContent = unread > 9 ? '9+' : String(unread);
            badge.classList.remove('hidden');
        } else {
            badge.textContent = '';
            badge.classList.add('hidden');
        }

        writeStorage(countStorageKey, String(unread));

        if (summary) {
            summary.textContent = `${unread} ${unread === 1 ? 'no leída' : 'no leídas'} · ${pendingActionCount} ${pendingActionCount === 1 ? 'acción pendiente' : 'acciones pendientes'}`;
        }
    };

    const updateCounts = (data = {}) => {
        pendingActionCount = Number(data.pending_action_count || 0);
        updateBadge(data.unread_count);
    };

    const currentBadgeCount = () => {
        if (badge.classList.contains('hidden')) return 0;
        if (badge.textContent === '9+') return 9;

        return Number(badge.textContent || 0);
    };

    const markAsRead = (id) => {
        const template = root.dataset.markUrlTemplate;
        if (!template || !id) return Promise.resolve();

        return request(template.replace('__ID__', encodeURIComponent(id)), { method: 'POST' })
            .then((data) => {
                updateCounts(data);
                currentItems = currentItems.map((item) => item.id === id ? { ...item, is_read: true } : item);
                if (!panel.classList.contains('hidden')) render(currentItems);
            });
    };

    const normalizeRealtimeNotification = (notification = {}) => ({
        id: notification.id || notification.notification_id || '',
        type: notification.type || '',
        module: notification.module || '',
        entity_id: notification.entity_id || null,
        numdoc: notification.numdoc || notification.dni || '',
        dni: notification.numdoc || notification.dni || '',
        cliente: notification.cliente || '',
        estado: notification.estado || '',
        title: notification.title || 'Nueva notificacion',
        message: notification.message || '',
        action_label: notification.action_label || 'Abrir',
        action_url: notification.action_url || '',
        created_by: notification.created_by || null,
        created_by_name: notification.created_by_name || null,
        read_at: null,
        created_at: new Date().toISOString(),
        created_at_label: 'Ahora',
        is_read: false,
        action_required: Boolean(notification.action_required ?? String(notification.type || '').endsWith('_action_required')),
    });

    const render = (items = []) => {
        currentItems = items;

        if (!items.length) {
            list.innerHTML = '';
            empty.classList.remove('hidden');
            return;
        }

        empty.classList.add('hidden');
        list.innerHTML = items.map((item) => {
            const meta = [
                item.module ? escapeHtml(item.module) : null,
                (item.numdoc || item.dni) ? `Doc. ${escapeHtml(item.numdoc || item.dni)}` : null,
                item.estado ? escapeHtml(item.estado) : null,
            ].filter(Boolean);

            return `
            <article class="rounded-lg border border-kp-border bg-white p-3 ${item.is_read ? 'opacity-75' : 'shadow-[0_1px_2px_rgba(16,24,40,0.04)]'}">
                <div class="flex gap-3">
                    <div class="mt-0.5 inline-flex size-8 shrink-0 items-center justify-center rounded-lg ${item.is_read ? 'bg-slate-100 text-kp-muted' : 'bg-kp-primary-soft text-kp-primary-ink'}">
                        <svg class="size-4" viewBox="0 0 24 24" fill="none" aria-hidden="true">${notificationIcon(item.module)}</svg>
                    </div>
                    <div class="min-w-0 flex-1">
                        <div class="flex items-start justify-between gap-2">
                            <h3 class="text-[13px] font-semibold leading-5 text-kp-ink">${escapeHtml(item.title)}</h3>
                            <span class="shrink-0 text-[10px] text-kp-muted">${escapeHtml(item.created_at_label || '')}</span>
                        </div>
                        <p class="mt-1 text-[12px] leading-5 text-kp-muted">${escapeHtml(item.message)}</p>
                        ${meta.length ? `
                            <div class="mt-2 flex flex-wrap items-center gap-2 text-[10px] font-semibold uppercase tracking-[0.04em] text-kp-muted">
                                ${meta.map((value) => `<span>${value}</span>`).join('')}
                            </div>
                        ` : ''}
                        ${item.type?.endsWith('_action_required') ? `
                            <span class="mt-2 inline-flex rounded-full px-2 py-0.5 text-[10px] font-semibold ${item.action_required ? 'bg-amber-50 text-amber-700' : 'bg-slate-100 text-slate-500'}">
                                ${item.action_required ? 'Acción pendiente' : 'Etapa resuelta'}
                            </span>
                        ` : ''}
                        ${item.action_url ? `
                            <button
                                type="button"
                                class="mt-3 inline-flex rounded-md border border-kp-border px-2.5 py-1 text-[11px] font-semibold ${item.action_required ? 'text-kp-secondary hover:bg-kp-secondary-soft' : 'text-slate-500 hover:bg-slate-50'} kp-focus"
                                data-notification-open
                                data-id="${escapeHtml(item.id)}"
                                data-url="${escapeHtml(item.action_url)}"
                            >
                                ${escapeHtml(item.action_label || 'Abrir')}
                            </button>
                        ` : ''}
                    </div>
                </div>
            </article>
        `;
        }).join('<div class="h-2"></div>');

        list.querySelectorAll('[data-notification-open]').forEach((button) => {
            button.addEventListener('click', () => {
                const url = toSafeInternalUrl(button.dataset.url);
                markAsRead(button.dataset.id).finally(() => {
                    if (url && url !== '#') window.location.href = url;
                });
            });
        });
    };

    const setLoading = (isLoading) => {
        loading?.classList.toggle('hidden', !isLoading);
    };

    const loadCount = () => {
        if (!root.dataset.countUrl) return;
        request(root.dataset.countUrl)
            .then((data) => updateCounts(data))
            .catch(() => {});
    };

    const announceNotification = async (notification) => {
        if (!await claimEvent(notification)) return false;

        notify(notification.title || 'Nueva notificación', 'info');
        playNotificationSound();
        showDesktopNotification(notification);

        return true;
    };

    const announceNotifications = async (notifications) => {
        // La API entrega primero los más recientes; anunciamos en orden cronológico.
        for (const notification of [...notifications].reverse()) {
            await announceNotification(notification);
        }
    };

    const pollNotifications = ({ announceNew = false, renderItems = false, showLoading = false } = {}) => {
        if (!root.dataset.listUrl) return Promise.resolve();
        if (showLoading) setLoading(true);

        return request(root.dataset.listUrl)
            .then(async (data) => {
                const items = data.notifications || [];

                updateCounts(data);

                if (!pollingBaselineReady) {
                    markSeenSilently(items);
                    pollingBaselineReady = true;
                } else if (announceNew) {
                    await announceNotifications(items);
                } else {
                    markSeenSilently(items);
                }

                currentItems = items;
                if (renderItems) render(items);
            })
            .catch(() => {
                if (!renderItems) return;

                list.innerHTML = '<div class="rounded-md bg-red-50 px-3 py-2 text-sm font-bold text-red-700">No se pudieron cargar las notificaciones.</div>';
                empty.classList.add('hidden');
            })
            .finally(() => {
                if (showLoading) setLoading(false);
            });
    };

    const prependRealtimeNotification = (notification) => {
        const item = normalizeRealtimeNotification(notification);
        const eventKey = notificationEventKey(item);

        if (eventKey) {
            currentItems = currentItems.filter((current) => notificationEventKey(current) !== eventKey);
        }

        currentItems = [item, ...currentItems].slice(0, 15);

        if (!panel.classList.contains('hidden')) {
            render(currentItems);
        }

        return item;
    };

    const subscribeRealtime = async () => {
        const reverbKey = import.meta.env.VITE_REVERB_APP_KEY;

        if (!userId || !reverbKey) {
            return;
        }

        try {
            const { getEcho } = await import('../../core/echo');
            const echo = getEcho();

            if (!echo) {
                return;
            }

            echo.private(`App.Models.User.${userId}`)
                .notification((notification) => {
                    const item = prependRealtimeNotification(notification);

                    updateBadge(currentBadgeCount() + 1);
                    announceNotification(item);
                    loadCount();
                });

            const connection = echo.connector?.pusher?.connection;
            connection?.bind('connected', () => pollNotifications({ announceNew: true }));
            connection?.bind('unavailable', () => pollNotifications({ announceNew: true }));
            connection?.bind('failed', () => pollNotifications({ announceNew: true }));
        } catch (error) {
            // Reverb is optional here; fetch remains the safe fallback.
        }
    };

    const openPanel = () => {
        panel.classList.remove('hidden');
        toggle.setAttribute('aria-expanded', 'true');
        pollNotifications({ renderItems: true, showLoading: true });
    };

    const closePanel = () => {
        panel.classList.add('hidden');
        toggle.setAttribute('aria-expanded', 'false');
    };

    toggle.addEventListener('click', () => {
        unlockNotificationAudio();

        if ('Notification' in window && Notification.permission === 'default') {
            Notification.requestPermission().catch(() => {});
        }

        if (panel.classList.contains('hidden')) {
            openPanel();
        } else {
            closePanel();
        }
    });

    markAllButton?.addEventListener('click', () => {
        request(root.dataset.markAllUrl, { method: 'POST' })
            .then((data) => {
                updateCounts(data);
                return pollNotifications({ renderItems: true, showLoading: true });
            })
            .catch(() => {});
    });

    document.addEventListener('click', (event) => {
        if (!root.contains(event.target)) closePanel();
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') closePanel();
    });

    document.addEventListener('pointerdown', unlockNotificationAudio, { once: true });
    document.addEventListener('keydown', unlockNotificationAudio, { once: true });

    pollNotifications();
    subscribeRealtime();

    window.setInterval(() => pollNotifications({ announceNew: true }), POLL_INTERVAL_MS);

    window.addEventListener('storage', (event) => {
        if (event.key === countStorageKey && event.newValue !== null) {
            updateBadge(Number(event.newValue || 0));
        }

        if (event.key === seenStorageKey && event.newValue !== null) {
            synchronizeSeen(readStoredJson(seenStorageKey).map(String));
        }
    });

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
            pollNotifications({
                announceNew: true,
                renderItems: !panel.classList.contains('hidden'),
                showLoading: !panel.classList.contains('hidden'),
            });
        }
    });
}

ready(() => {
    document.querySelectorAll('[data-module="notifications-bell"]').forEach(setupNotifications);
});
