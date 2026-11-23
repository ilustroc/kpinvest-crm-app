export const NOTIFICATION_EVENT_HISTORY_LIMIT = 100;

export function notificationEventKey(notification = {}) {
    const persistedId = notification.id || notification.notification_id;

    if (persistedId) return String(persistedId);

    const fallback = [
        notification.type,
        notification.module,
        notification.entity_id,
        notification.estado,
    ].map((value) => String(value ?? '').trim());

    return fallback.some(Boolean) ? fallback.join(':') : '';
}

export function collectUnseenNotificationEvents(notifications, seenIds = [], limit = NOTIFICATION_EVENT_HISTORY_LIMIT) {
    const seen = new Set(seenIds.map(String));
    const unseen = [];

    notifications.forEach((notification) => {
        const key = notificationEventKey(notification);

        if (!key || seen.has(key)) return;

        seen.add(key);
        unseen.push(notification);
    });

    return {
        unseen,
        seenIds: [...seen].slice(-limit),
    };
}
