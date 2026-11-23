import test from 'node:test';
import assert from 'node:assert/strict';

import {
    collectUnseenNotificationEvents,
    notificationEventKey,
} from '../../resources/js/modules/layout/notification-events.js';

test('usa el identificador persistente como clave única de la notificación', () => {
    assert.equal(notificationEventKey({ id: 'notification-101', entity_id: 7 }), 'notification-101');
    assert.equal(notificationEventKey({ notification_id: 'broadcast-202' }), 'broadcast-202');
});

test('la carga inicial puede sembrar eventos antiguos sin anunciarlos nuevamente', () => {
    const initial = [{ id: 'old-1' }, { id: 'old-2' }];
    const seeded = collectUnseenNotificationEvents(initial, []);
    const afterReload = collectUnseenNotificationEvents(initial, seeded.seenIds);

    assert.deepEqual(seeded.seenIds, ['old-1', 'old-2']);
    assert.deepEqual(afterReload.unseen, []);
});

test('polling y Reverb anuncian una sola vez cada identificador nuevo', () => {
    const firstPoll = collectUnseenNotificationEvents([{ id: 'new-1' }], ['old-1']);
    const repeatedByReverb = collectUnseenNotificationEvents([{ id: 'new-1' }], firstPoll.seenIds);
    const secondPoll = collectUnseenNotificationEvents([{ id: 'new-2' }, { id: 'new-1' }], repeatedByReverb.seenIds);

    assert.deepEqual(firstPoll.unseen.map(({ id }) => id), ['new-1']);
    assert.deepEqual(repeatedByReverb.unseen, []);
    assert.deepEqual(secondPoll.unseen.map(({ id }) => id), ['new-2']);
});

test('deduplica también el identificador alternativo cuando el broadcast no incluye id', () => {
    const event = {
        type: 'cna_action_required',
        module: 'cna',
        entity_id: 55,
        estado: 'pendiente',
    };
    const first = collectUnseenNotificationEvents([event], []);
    const duplicate = collectUnseenNotificationEvents([event], first.seenIds);

    assert.equal(first.unseen.length, 1);
    assert.equal(duplicate.unseen.length, 0);
});
