import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef } from 'react';

// 3-R15: on a live event, or every 30 s while Echo isn't connected (or Reverb isn't configured), the page reloads its own
// props (Inertia partial reload: state, scroll and focus stay, so an open editor keeps its text).

export const POLL_MS = 30_000;
/** How often a deferred reload checks whether the page is free again. */
export const RESUME_MS = 250;
/** Events within this long of the first one (a bulk edit sends many) make one reload. */
export const EVENT_MS = 500;

export type Connection = { connected: () => boolean; stop: () => void };
export type Connect = (channel: string, onEvent: () => void) => Connection;

/**
 * Reload on each event from `channel` and on a 30 s poll while not connected. While `paused()` (a drag), reloads wait and
 * then run once, and a hidden tab counts as paused (no polling in the background; one reload when it is shown again);
 * a burst of events within EVENT_MS makes one reload; events during a reload in flight make one more after it. `alwaysPoll`: the page also shows data no channel
 * announces (a dashboard's personal widgets), so the 30 s poll stays on while connected. Returns the cleanup.
 */
export function liveReload(channel: string | string[] | null, reload: (done: () => void) => void, paused: () => boolean, connect: Connect | null, alwaysPoll = false): () => void {
    let busy = false;
    let pending = false;
    let burst: ReturnType<typeof setTimeout> | undefined;
    const hidden = () => typeof document !== 'undefined' && document.visibilityState === 'hidden';
    const isPaused = () => paused() || hidden();
    const fire = () => {
        if (busy || isPaused()) return void (pending = true);
        busy = true;
        pending = false;
        reload(() => {
            busy = false;
            if (pending) fire();
        });
    };
    // Several channels (a dashboard's projects) fire the same reload; live only while all of them are subscribed.
    const onEvent = () => void (burst ??= setTimeout(() => ((burst = undefined), fire()), EVENT_MS));
    const connections = connect ? [channel ?? []].flat().map((c) => connect(c, onEvent)) : [];
    const live = () => !alwaysPoll && connections.length > 0 && connections.every((c) => c.connected());
    const poll = setInterval(() => live() || fire(), POLL_MS);
    const resume = setInterval(() => pending && !busy && !isPaused() && fire(), RESUME_MS);
    // Shown again: a polling page may have missed changes since its last poll, so it reloads (via `resume`, which waits out a
    // drag). A live page's events while hidden are already pending.
    const onVisible = () => void (!hidden() && !live() && (pending = true));
    if (typeof document !== 'undefined') document.addEventListener('visibilitychange', onVisible);

    return () => {
        clearInterval(poll);
        clearInterval(resume);
        clearTimeout(burst);
        if (typeof document !== 'undefined') document.removeEventListener('visibilitychange', onVisible);
        connections.forEach((c) => c.stop());
    };
}

type EchoChannel = { subscribed(cb: () => void): unknown; error(cb: (e: unknown) => void): unknown };

/**
 * Live only while the socket is up and the channel's subscription succeeded: a refused or failed channel auth leaves the
 * socket connected, and the page must keep polling then. Pusher resubscribes after a reconnect, firing these again.
 */
export function subscription(socketUp: () => boolean, channel: EchoChannel, stop: () => void): Connection {
    let subscribed = false;
    channel.subscribed(() => (subscribed = true));
    channel.error(() => (subscribed = false));
    return { connected: () => subscribed && socketUp(), stop };
}

/** Echo is loaded only when Reverb is configured, so a page without it never fetches pusher-js and only polls. */
// `?.`: under node --test there is no import.meta.env.
const echoConnect: Connect | null = import.meta.env?.VITE_REVERB_APP_KEY
    ? (channel, onEvent) => {
          let live: Connection | null = null;
          let stopped = false;
          import('./echo').then(({ subscribe }) => {
              if (!stopped) live = subscribe(channel, onEvent);
          });
          return {
              connected: () => live?.connected() ?? false,
              stop: () => {
                  stopped = true;
                  live?.stop();
              },
          };
      }
    : null;

/** Keep this page's `only` props live from the private `channel` (null: poll only). `paused` defers reloads, e.g. while dragging. */
export function useLiveReload(channel: string | string[] | null, only: string[], opts: { paused?: () => boolean; alwaysPoll?: boolean } = {}): void {
    const paused = useRef(opts.paused);
    paused.current = opts.paused;
    const props = only.join(',');
    const channels = Array.isArray(channel) ? channel.join('|') : channel;
    const alwaysPoll = opts.alwaysPoll ?? false;

    useEffect(
        () =>
            liveReload(
                channels ? channels.split('|') : null,
                (done) => router.reload({ only: props.split(','), onFinish: done }),
                () => paused.current?.() ?? false,
                echoConnect,
                alwaysPoll,
            ),
        [channels, props, alwaysPoll],
    );
}

/** The 3-R14 channel of a project in the page's workspace. */
export function useProjectChannel(projectId: number): string | null {
    const workspace = usePage().props.workspace;
    return workspace ? `workspace.${workspace.id}.project.${projectId}` : null;
}
