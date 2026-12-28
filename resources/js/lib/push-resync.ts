export const PUSH_RESYNC_INTERVAL_MS = 6 * 60 * 60 * 1000;
export const PUSH_RESYNC_RETRY_MS = 5 * 60 * 1000;
export const PUSH_SUBSCRIPTION_CHANGED_MESSAGE = 'PUSH_SUBSCRIPTION_CHANGED';

/**
 * Repeats the push registration sync while the app stays open: desktop tabs and
 * installed apps can live for days without a full page load.
 */
export function watchPushRegistration(
    synchronize: () => Promise<{ status: string }>,
): void {
    let nextRunAt = Date.now() + PUSH_RESYNC_INTERVAL_MS;
    let running = false;
    let pending = false;

    const run = async (force: boolean): Promise<void> => {
        if (running) {
            pending ||= force;

            return;
        }

        if (!force && Date.now() < nextRunAt) {
            return;
        }

        running = true;
        nextRunAt = Date.now() + PUSH_RESYNC_INTERVAL_MS;

        try {
            if ((await synchronize()).status === 'failed') {
                nextRunAt = Date.now() + PUSH_RESYNC_RETRY_MS;
            }
        } catch {
            nextRunAt = Date.now() + PUSH_RESYNC_RETRY_MS;
        } finally {
            running = false;
        }

        if (pending) {
            pending = false;
            await run(true);
        }
    };

    const runWhenVisible = (): void => {
        if (document.visibilityState === 'visible') {
            void run(false);
        }
    };

    document.addEventListener('visibilitychange', runWhenVisible);
    window.addEventListener('focus', runWhenVisible);
    navigator.serviceWorker?.addEventListener('message', (event) => {
        if (event.data?.type === PUSH_SUBSCRIPTION_CHANGED_MESSAGE) {
            void run(true);
        }
    });
}
