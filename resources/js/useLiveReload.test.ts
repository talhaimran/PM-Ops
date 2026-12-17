import assert from 'node:assert/strict';
import test from 'node:test';
import { EVENT_MS, liveReload, POLL_MS, RESUME_MS, subscription, type Connect } from './useLiveReload.ts';

/** A reload that finishes at once, counting calls. */
function counter() {
    const calls = { n: 0 };
    return { calls, reload: (done: () => void) => (calls.n++, done()) };
}

/** A fake Echo: `send()` delivers an event; `up` says whether it is connected. */
function fakeEcho() {
    const state = { up: true, send: () => {}, stopped: false, channel: '' };
    const connect: Connect = (channel, onEvent) => {
        state.channel = channel;
        state.send = onEvent;
        return { connected: () => state.up, stop: () => void (state.stopped = true) };
    };
    return { state, connect };
}

test('without Echo it polls every 30 s', (t) => {
    t.mock.timers.enable({ apis: ['setInterval', 'setTimeout'] });
    const { calls, reload } = counter();
    const stop = liveReload('workspace.1.project.2', reload, () => false, null);

    t.mock.timers.tick(POLL_MS - 1);
    assert.equal(calls.n, 0);
    t.mock.timers.tick(1);
    assert.equal(calls.n, 1);
    t.mock.timers.tick(POLL_MS);
    assert.equal(calls.n, 2);
    stop();
    t.mock.timers.tick(POLL_MS * 3);
    assert.equal(calls.n, 2);
    assert.equal(POLL_MS, 30_000);
});

test('with no channel it only polls', (t) => {
    t.mock.timers.enable({ apis: ['setInterval', 'setTimeout'] });
    const { calls, reload } = counter();
    const echo = fakeEcho();
    liveReload(null, reload, () => false, echo.connect)();

    assert.equal(echo.state.channel, '');
    assert.equal(calls.n, 0);
});

test('connected, it stops polling and reloads on each event; dropped, it polls again', (t) => {
    t.mock.timers.enable({ apis: ['setInterval', 'setTimeout'] });
    const { calls, reload } = counter();
    const echo = fakeEcho();
    const stop = liveReload('user.7', reload, () => false, echo.connect);

    assert.equal(echo.state.channel, 'user.7');
    t.mock.timers.tick(POLL_MS * 3);
    assert.equal(calls.n, 0);
    echo.state.send();
    t.mock.timers.tick(EVENT_MS);
    assert.equal(calls.n, 1);

    echo.state.up = false;
    t.mock.timers.tick(POLL_MS);
    assert.equal(calls.n, 2);

    stop();
    assert.equal(echo.state.stopped, true);
});

test('while paused it defers, then reloads once', (t) => {
    t.mock.timers.enable({ apis: ['setInterval', 'setTimeout'] });
    const { calls, reload } = counter();
    const echo = fakeEcho();
    let dragging = true;
    const stop = liveReload('workspace.1.project.2', reload, () => dragging, echo.connect);

    echo.state.send();
    echo.state.send();
    t.mock.timers.tick(EVENT_MS + RESUME_MS * 4);
    assert.equal(calls.n, 0);

    dragging = false;
    t.mock.timers.tick(RESUME_MS);
    assert.equal(calls.n, 1);
    t.mock.timers.tick(RESUME_MS * 4);
    assert.equal(calls.n, 1);
    stop();
});

test('events during a reload in flight make one more reload after it, not one each', (t) => {
    t.mock.timers.enable({ apis: ['setInterval', 'setTimeout'] });
    let finish = () => {};
    let n = 0;
    const echo = fakeEcho();
    const stop = liveReload('workspace.1.project.2', (done) => (n++, (finish = done)), () => false, echo.connect);

    echo.state.send();
    t.mock.timers.tick(EVENT_MS);
    assert.equal(n, 1);
    echo.state.send();
    echo.state.send();
    t.mock.timers.tick(EVENT_MS);
    assert.equal(n, 1);
    finish();
    assert.equal(n, 2);
    finish();
    assert.equal(n, 2);
    stop();
});

/** A fake Echo private channel: `succeed()` / `fail()` fire its subscription callbacks. */
function fakeChannel() {
    const on: { ok?: () => void; error?: (e: unknown) => void } = {};
    const channel = {
        subscribed: (cb: () => void) => ((on.ok = cb), channel),
        error: (cb: (e: unknown) => void) => ((on.error = cb), channel),
    };
    return { channel, succeed: () => on.ok!(), fail: () => on.error!({ status: 403 }) };
}

test('a connected socket whose channel subscription fails keeps polling; a successful one stops', (t) => {
    t.mock.timers.enable({ apis: ['setInterval', 'setTimeout'] });
    const { calls, reload } = counter();
    const refused = fakeChannel();
    const stop = liveReload('workspace.1.project.2', reload, () => false, () => subscription(() => true, refused.channel, () => {}));

    refused.fail();
    t.mock.timers.tick(POLL_MS);
    assert.equal(calls.n, 1);
    stop();

    const accepted = fakeChannel();
    const stop2 = liveReload('workspace.1.project.2', reload, () => false, () => subscription(() => true, accepted.channel, () => {}));
    // Before the subscription is confirmed the page still polls.
    t.mock.timers.tick(POLL_MS);
    assert.equal(calls.n, 2);
    accepted.succeed();
    t.mock.timers.tick(POLL_MS * 3);
    assert.equal(calls.n, 2);
    // A later refusal (e.g. after a reconnect) brings polling back.
    accepted.fail();
    t.mock.timers.tick(POLL_MS);
    assert.equal(calls.n, 3);
    stop2();
});

test('several channels (a dashboard\'s projects) share one reload; polling stops only while every one is subscribed', (t) => {
    t.mock.timers.enable({ apis: ['setInterval', 'setTimeout'] });
    const { calls, reload } = counter();
    const ups: Record<string, boolean> = { a: true, b: true };
    const sends: Record<string, () => void> = {};
    const stopped: string[] = [];
    const connect: Connect = (channel, onEvent) => {
        sends[channel] = onEvent;
        return { connected: () => ups[channel], stop: () => void stopped.push(channel) };
    };
    const stop = liveReload(['a', 'b'], reload, () => false, connect);

    sends.b();
    t.mock.timers.tick(EVENT_MS);
    assert.equal(calls.n, 1);
    t.mock.timers.tick(POLL_MS);
    assert.equal(calls.n, 1);
    ups.b = false;
    t.mock.timers.tick(POLL_MS);
    assert.equal(calls.n, 2);
    stop();
    assert.deepEqual(stopped, ['a', 'b']);
});

test('alwaysPoll keeps polling while every channel is subscribed (data no channel announces)', (t) => {
    t.mock.timers.enable({ apis: ['setInterval', 'setTimeout'] });
    const { calls, reload } = counter();
    const { connect } = fakeEcho();
    const stop = liveReload(['a', 'b'], reload, () => false, connect, true);

    t.mock.timers.tick(POLL_MS);
    assert.equal(calls.n, 1);
    stop();
});

test('a burst of events makes one reload', (t) => {
    t.mock.timers.enable({ apis: ['setInterval', 'setTimeout'] });
    const { calls, reload } = counter();
    const echo = fakeEcho();
    const stop = liveReload('workspace.1.project.2', reload, () => false, echo.connect);

    for (let i = 0; i < 20; i++) echo.state.send();
    assert.equal(calls.n, 0);
    t.mock.timers.tick(EVENT_MS);
    assert.equal(calls.n, 1);
    stop();
});

/** A fake document whose `show()` / `hide()` change visibility and send `visibilitychange`. */
function fakeDocument() {
    const listeners: (() => void)[] = [];
    const doc = {
        visibilityState: 'hidden',
        addEventListener: (_: string, cb: () => void) => void listeners.push(cb),
        removeEventListener: (_: string, cb: () => void) => void listeners.splice(listeners.indexOf(cb), 1),
    };
    const set = (state: string) => ((doc.visibilityState = state), listeners.forEach((cb) => cb()));
    (globalThis as { document?: unknown }).document = doc;
    return { doc, listeners, show: () => set('visible'), hide: () => set('hidden'), remove: () => delete (globalThis as { document?: unknown }).document };
}

test('a tab hidden for less than a poll reloads once when shown again', (t) => {
    t.mock.timers.enable({ apis: ['setInterval', 'setTimeout'] });
    const { calls, reload } = counter();
    const page = fakeDocument();
    try {
        const stop = liveReload(null, reload, () => false, null);
        t.mock.timers.tick(POLL_MS / 3);
        page.show();
        t.mock.timers.tick(RESUME_MS);
        assert.equal(calls.n, 1);
        stop();
        assert.equal(page.listeners.length, 0);
    } finally {
        page.remove();
    }
});

test('a live connected tab does not reload just for being shown (its events while hidden are already queued)', (t) => {
    t.mock.timers.enable({ apis: ['setInterval', 'setTimeout'] });
    const { calls, reload } = counter();
    const echo = fakeEcho();
    const page = fakeDocument();
    try {
        const stop = liveReload('user.7', reload, () => false, echo.connect);
        t.mock.timers.tick(POLL_MS / 3);
        page.show();
        t.mock.timers.tick(RESUME_MS * 4);
        assert.equal(calls.n, 0);
        page.hide();
        echo.state.send();
        t.mock.timers.tick(EVENT_MS);
        page.show();
        t.mock.timers.tick(RESUME_MS);
        assert.equal(calls.n, 1);
        stop();
    } finally {
        page.remove();
    }
});

test('a hidden tab does not poll; shown again, it reloads once', (t) => {
    t.mock.timers.enable({ apis: ['setInterval', 'setTimeout'] });
    const { calls, reload } = counter();
    const page = fakeDocument();
    const doc = { document: page.doc };
    try {
        const stop = liveReload(null, reload, () => false, null);
        t.mock.timers.tick(POLL_MS * 3);
        assert.equal(calls.n, 0);
        doc.document.visibilityState = 'visible';
        t.mock.timers.tick(RESUME_MS);
        assert.equal(calls.n, 1);
        t.mock.timers.tick(RESUME_MS * 4);
        assert.equal(calls.n, 1);
        stop();
    } finally {
        page.remove();
    }
});
