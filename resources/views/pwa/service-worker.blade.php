const config = {!! \Illuminate\Support\Js::from($config) !!};

const VERSION = '{{ $config['version'] }}';
const OFFLINE_URL = '{{ $config['offline_url'] }}';
const STATIC_CACHE = config.cache_names.static;
const IMAGE_CACHE = config.cache_names.images;
const CACHE_PREFIX = config.cache_prefix;
const PRECACHE_URLS = config.precache_urls;
const STATIC_ASSET_PATH_PREFIXES = config.static_asset_path_prefixes;
const STABLE_IMAGE_PATH_PREFIXES = config.stable_image_path_prefixes;
const ACTIVE_CACHE_NAMES = Object.values(config.cache_names);
const FIREBASE_MESSAGING_CONFIG = config.firebase_messaging;
const DEBUG_LOGGING_ENABLED = config.debug_logging === true;
const DEFAULT_PUSH_NOTIFICATION_ICON = '/pwa/icons/icon-192.png';
const DEFAULT_PUSH_NOTIFICATION_BADGE = '/pwa/icons/icon-maskable-192.png';
const RECENT_PUSH_MESSAGE_TTL_MS = 30 * 1000;
const PUSH_DEDUP_CACHE = 'soamco-push-dedup-v1';
const PUSH_DEDUP_URL_PREFIX = '/__push-dedup__/';
let firebaseMessaging = null;
let firebaseMessagingInitialized = false;
const recentlyHandledPushMessages = new Map();
const inFlightPushReservations = new Map();

// All badge writes (push and foreground requests) are coordinated in this worker.
let badgeRequestVersion = 0;
let badgeWrites = Promise.resolve();

async function syncInboxBadge() {
    const version = ++badgeRequestVersion;

    if (typeof self.navigator?.setAppBadge !== 'function' ||
        typeof self.navigator?.clearAppBadge !== 'function' || !config.notification_inbox_url) {
        return;
    }

    try {
        const url = new URL(config.notification_inbox_url, self.location.origin);
        if (url.origin !== self.location.origin) {
            return;
        }
        const response = await fetch(url.href, {
            credentials: 'same-origin',
            cache: 'no-store',
            redirect: 'error',
            headers: { Accept: 'application/json' },
        });
        if (!response.ok || response.redirected) {
            return;
        }
        const { unread_count: count } = await response.json();
        if (!Number.isSafeInteger(count) || count < 0) {
            return;
        }
        badgeWrites = badgeWrites.then(async () => {
            if (version !== badgeRequestVersion) {
                return;
            }
            if (count === 0) {
                await self.navigator.clearAppBadge();
            } else {
                await self.navigator.setAppBadge(count);
            }
        }).catch(() => {});
        await badgeWrites;
    } catch {
        // Badge failures must not affect notification delivery or display.
    }
}

function pushSwInfo(message, context) {
    if (!DEBUG_LOGGING_ENABLED) {
        return;
    }

    if (typeof context === 'undefined') {
        console.info(message);

        return;
    }

    console.info(message, context);
}

function pushSwWarn(message, context) {
    void context;
    console.warn(message);
}

try {
    if (self.navigator?.onLine !== false && hasValidFirebaseConfig(FIREBASE_MESSAGING_CONFIG ?? {})) {
    self.importScripts('https://www.gstatic.com/firebasejs/12.12.0/firebase-app-compat.js');
    self.importScripts('https://www.gstatic.com/firebasejs/12.12.0/firebase-messaging-compat.js');
    }
} catch (error) {
    pushSwWarn('[push-sw] optional SDK unavailable; offline navigation remains active', error);
}

self.addEventListener('install', (event) => {
    event.waitUntil(
        (async () => {
            const cache = await caches.open(STATIC_CACHE);

            await Promise.allSettled(PRECACHE_URLS.filter((url) => url !== OFFLINE_URL).map(async (url) => {
                const response = await fetch(new Request(new URL(url, self.location.origin), { credentials: 'omit', cache: 'no-store' }));

                if (!response.redirected && response.ok && isCacheableResponse(response)) {
                    await cache.put(url, response);
                }
            }));
            self.skipWaiting();
        })(),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        (async () => {
            if ('navigationPreload' in self.registration) {
                try {
                    await self.registration.navigationPreload.disable();
                } catch (error) {
                    pushSwInfo(
                        '[push-sw] navigation preload skipped',
                        error instanceof Error ? error.message : error,
                    );
                }
            }

            const cacheNames = await caches.keys();

            await Promise.all(
                cacheNames
                    .filter(
                        (cacheName) =>
                            cacheName.startsWith(CACHE_PREFIX) &&
                            !ACTIVE_CACHE_NAMES.includes(cacheName),
                    )
                    .map((cacheName) => caches.delete(cacheName)),
            );

            await claimClientsWhenActive();
        })(),
    );
});

self.addEventListener('message', (event) => {
    if (event.data?.type === 'SYNC_INBOX_BADGE') {
        event.waitUntil(syncInboxBadge());
    }

    if (event.data?.type === 'SKIP_WAITING') {
        self.skipWaiting();
    }
});

self.addEventListener('fetch', (event) => {
    const { request } = event;

    if (request.method !== 'GET') {
        return;
    }

    const url = new URL(request.url);

    if (url.origin !== self.location.origin) {
        return;
    }

    if (request.mode === 'navigate') {
        event.respondWith(handleNavigationRequest(event));

        return;
    }

    if (isStaticAssetRequest(url.pathname)) {
        event.respondWith(cacheFirst(request, STATIC_CACHE));

        return;
    }

    if (isStableImageRequest(request, url.pathname)) {
        event.respondWith(handleStableImageRequest(event));

        return;
    }

    event.respondWith(fetch(new Request(request, { cache: 'no-store' })));
});

function isStaticAssetRequest(pathname) {
    return STATIC_ASSET_PATH_PREFIXES.some((prefix) =>
        pathname.startsWith(prefix),
    );
}

function isStableImageRequest(request, pathname) {
    if (request.destination !== 'image') {
        return false;
    }

    return STABLE_IMAGE_PATH_PREFIXES.some((prefix) =>
        pathname.startsWith(prefix),
    );
}

function unavailableNavigation(kind) {
    const html = {!! \Illuminate\Support\Js::from(file_get_contents(public_path('offline.html'))) !!};

    return new Response(html.replace('<html lang="it">', `<html lang="it" data-network-state="${kind}">`), {
        status: 503,
        headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' },
    });
}

async function handleNavigationRequest(event) {
    if (self.navigator?.onLine === false) {
        return unavailableNavigation('offline');
    }
    const controller = new AbortController();
    let timer;
    try {
        const response = await Promise.race([
            fetch(new Request(event.request, { cache: 'no-store', signal: controller.signal })),
            new Promise((_, reject) => {
                timer = setTimeout(() => { controller.abort(); reject(new Error('Navigation timed out')); }, 8000);
            }),
        ]);
        if (response.status >= 500 && !response.headers.has('Retry-After')) {
            return unavailableNavigation('server');
        }

        return response;
    } catch {
        return unavailableNavigation(self.navigator?.onLine === false ? 'offline' : 'network');
    } finally {
        clearTimeout(timer);
    }
}

async function handleStableImageRequest(event) {
    const cache = await caches.open(IMAGE_CACHE);
    const cachedResponse = await cache.match(event.request);

    const networkResponsePromise = fetch(event.request)
        .then(async (response) => {
            if (isCacheableResponse(response)) {
                await cache.put(event.request, response.clone());
            }

            return response;
        })
        .catch(() => null);

    if (cachedResponse && isCacheableResponse(cachedResponse)) {
        event.waitUntil(networkResponsePromise);

        return cachedResponse;
    }

    return (await networkResponsePromise) || Response.error();
}

async function cacheFirst(request, cacheName) {
    const cache = await caches.open(cacheName);
    const cachedResponse = await cache.match(request);

    if (cachedResponse && isCacheableResponse(cachedResponse)) {
        return cachedResponse;
    }

    const response = await fetch(request);

    if (isCacheableResponse(response)) {
        await cache.put(request, response.clone());
    }

    return response;
}

function isCacheableResponse(response) {
    const policy = response.headers.get('Cache-Control') || '';
    const contentType = response.headers.get('Content-Type') || '';

    return response.ok && response.type === 'basic' && !response.redirected
        && !/no-store|private/i.test(policy)
        && /^(text\/css|(?:application|text)\/(?:javascript|x-javascript)|image\/|font\/|application\/(?:font|x-font|vnd.ms-fontobject))/.test(contentType);

}

async function claimClientsWhenActive() {
    const activeWorker = self.registration.active;

    if (!activeWorker || activeWorker.scriptURL !== self.location.href) {
        pushSwInfo('[push-sw] clients claim skipped: worker not active', {
            activeScriptURL: activeWorker?.scriptURL ?? null,
            currentScriptURL: self.location.href,
        });

        return;
    }

    try {
        await self.clients.claim();
    } catch (error) {
        pushSwWarn(
            '[push-sw] clients claim failed',
            error instanceof Error ? error.message : error,
        );
    }
}

function hasValidFirebaseConfig(config) {
    return Object.keys(config).length > 0 && Object.values(config).every(
        (value) => typeof value === 'string' && value !== '',
    );
}

function pruneRecentlyHandledPushMessages(now) {
    for (const [key, expiresAt] of recentlyHandledPushMessages.entries()) {
        if (expiresAt <= now) {
            recentlyHandledPushMessages.delete(key);
        }
    }
}

function pruneInFlightPushReservations(now) {
    for (const [key, expiresAt] of inFlightPushReservations.entries()) {
        if (expiresAt <= now) {
            inFlightPushReservations.delete(key);
        }
    }
}

function pushDedupCacheUrl(deduplicationKey) {
    return `${PUSH_DEDUP_URL_PREFIX}${encodeURIComponent(deduplicationKey)}`;
}

async function readRecentPushDedupReservation(deduplicationKey, now) {
    try {
        const cache = await caches.open(PUSH_DEDUP_CACHE);
        const response = await cache.match(pushDedupCacheUrl(deduplicationKey));

        if (!response) {
            return null;
        }

        const reservation = await response.json();
        const expiresAt = Number(reservation?.expiresAt ?? 0);

        if (expiresAt <= now) {
            await cache.delete(pushDedupCacheUrl(deduplicationKey));

            return null;
        }

        return {
            expiresAt,
            source: String(reservation?.source ?? 'unknown'),
        };
    } catch (error) {
        pushSwWarn('[push-sw] dedup reservation read failed', {
            deduplicationKey,
            error,
        });

        return null;
    }
}

async function reserveRecentPushDedup(deduplicationKey, source, expiresAt) {
    try {
        const cache = await caches.open(PUSH_DEDUP_CACHE);

        await cache.put(
            pushDedupCacheUrl(deduplicationKey),
            new Response(
                JSON.stringify({
                    deduplicationKey,
                    source,
                    expiresAt,
                }),
                {
                    headers: {
                        'Content-Type': 'application/json',
                    },
                },
            ),
        );
    } catch (error) {
        pushSwWarn('[push-sw] dedup reservation write failed', {
            deduplicationKey,
            source,
            error,
        });
    }
}

async function clearRecentPushDedupReservation(deduplicationKey) {
    try {
        const cache = await caches.open(PUSH_DEDUP_CACHE);

        await cache.delete(pushDedupCacheUrl(deduplicationKey));
    } catch (error) {
        pushSwWarn('[push-sw] dedup reservation clear failed', {
            deduplicationKey,
            error,
        });
    }
}

function resolvePushNotificationIdentity(payload) {
    const notification = payload.notification ?? {};
    const url =
        payload.fcmOptions?.link || payload.data?.url || payload.data?.link || '/';
    const title =
        notification.title || payload.data?.title || 'Soamco Budget';
    const body = notification.body || payload.data?.body || '';
    const rawKey =
        payload.data?.broadcast_uuid ||
        payload.fcmMessageId ||
        payload.notification?.tag ||
        payload.data?.tag ||
        `${url}:${title}:${body}`;
    const deduplicationKey = String(rawKey).trim() || `${url}:${title}:${body}`;

    return {
        deduplicationKey,
        tag: `push:${deduplicationKey}`,
        url,
    };
}

function resolvePushDiagnosticBranch(source) {
    if (source === 'firebase-background-message') {
        return 'fcm-background';
    }

    if (source === 'service-worker-push') {
        return 'raw-push';
    }

    return source;
}

function buildPushDiagnosticContext(payload, source, overrides = {}) {
    const identity = resolvePushNotificationIdentity(payload);

    return {
        timestamp: new Date().toISOString(),
        branch: resolvePushDiagnosticBranch(source),
        deduplicationKey: identity.deduplicationKey,
        tag: identity.tag,
        broadcast_uuid: payload.data?.broadcast_uuid ?? null,
        fcmMessageId: payload.fcmMessageId ?? null,
        ...overrides,
    };
}

function buildNotificationPayload(payload) {
    const notification = payload.notification ?? {};
    const identity = resolvePushNotificationIdentity(payload);

    return {
        title:
            notification.title || payload.data?.title || 'Soamco Budget',
        options: {
            body: notification.body || payload.data?.body || '',
            icon: notification.icon || DEFAULT_PUSH_NOTIFICATION_ICON,
            badge: notification.badge || DEFAULT_PUSH_NOTIFICATION_BADGE,
            data: {
                url: identity.url,
                deduplicationKey: identity.deduplicationKey,
            },
            tag: identity.tag,
        },
    };
}

async function showNotificationFromPayload(payload, source) {
    const notificationPayload = buildNotificationPayload(payload);
    const { title, options } = notificationPayload;
    const deduplicationKey =
        String(options.data?.deduplicationKey || '').trim() || options.tag;
    const now = Date.now();
    const reservationExpiresAt = now + RECENT_PUSH_MESSAGE_TTL_MS;

    pruneRecentlyHandledPushMessages(now);
    pruneInFlightPushReservations(now);

    try {
        if (recentlyHandledPushMessages.get(deduplicationKey) > now) {
            pushSwInfo('[push-sw] duplicate notification skipped', {
                ...buildPushDiagnosticContext(payload, source, {
                    source,
                    deduplicationKey,
                    tag: options.tag,
                }),
                reason: 'recent-memory',
            });

            return;
        }

        if (inFlightPushReservations.get(deduplicationKey) > now) {
            pushSwInfo('[push-sw] duplicate notification skipped', {
                ...buildPushDiagnosticContext(payload, source, {
                    source,
                    deduplicationKey,
                    tag: options.tag,
                }),
                reason: 'in-flight-memory',
            });

            return;
        }

        inFlightPushReservations.set(deduplicationKey, reservationExpiresAt);

        const existingReservation = await readRecentPushDedupReservation(
            deduplicationKey,
            now,
        );

        if (existingReservation !== null) {
            inFlightPushReservations.delete(deduplicationKey);
            pushSwInfo('[push-sw] duplicate notification skipped', {
                ...buildPushDiagnosticContext(payload, source, {
                    source,
                    deduplicationKey,
                    tag: options.tag,
                }),
                reason: 'recent-cache',
                reservedBy: existingReservation.source,
            });

            return;
        }

        recentlyHandledPushMessages.set(deduplicationKey, reservationExpiresAt);
        await reserveRecentPushDedup(
            deduplicationKey,
            source,
            reservationExpiresAt,
        );
        pushSwInfo('[push-sw] notification handling reserved', {
            ...buildPushDiagnosticContext(payload, source, {
                source,
                deduplicationKey,
                tag: options.tag,
            }),
        });

        const existingNotifications = await self.registration.getNotifications({
            tag: options.tag,
        });

        if (existingNotifications.length > 0) {
            inFlightPushReservations.delete(deduplicationKey);
            pushSwInfo('[push-sw] duplicate notification skipped', {
                ...buildPushDiagnosticContext(payload, source, {
                    source,
                    deduplicationKey,
                    tag: options.tag,
                }),
                reason: 'existing-notification',
            });

            return;
        }

        await self.registration.showNotification(title, options);
        inFlightPushReservations.delete(deduplicationKey);

        pushSwInfo('[push-sw] notification shown', {
            ...buildPushDiagnosticContext(payload, source, {
                source,
                title,
                url: options.data?.url || '/',
                tag: options.tag,
                deduplicationKey,
            }),
            title,
        });
    } catch (error) {
        inFlightPushReservations.delete(deduplicationKey);
        recentlyHandledPushMessages.delete(deduplicationKey);
        await clearRecentPushDedupReservation(deduplicationKey);
        pushSwWarn('[push-sw] notification failed', {
            ...buildPushDiagnosticContext(payload, source, {
                source,
                deduplicationKey,
            }),
            error,
        });
    }
}

function initializeFirebaseMessaging(config) {
    if (typeof firebase === 'undefined' || firebaseMessagingInitialized || !hasValidFirebaseConfig(config)) {
        pushSwInfo('[push-sw] firebase messaging init skipped', {
            firebaseMessagingInitialized,
            hasValidFirebaseConfig: hasValidFirebaseConfig(config),
        });

        return;
    }

    firebase.initializeApp(config);
    firebaseMessaging = firebase.messaging();
    pushSwInfo('[push-sw] firebase messaging initialized');
    firebaseMessaging.onBackgroundMessage(async (payload) => {
        pushSwInfo('[push-sw] background payload received', {
            ...buildPushDiagnosticContext(
                payload,
                'firebase-background-message',
            ),
            payload,
        });
        await showNotificationFromPayload(payload, 'firebase-background-message');
    });

    firebaseMessagingInitialized = true;
}

function handlePushSubscriptionChange(event) {
    pushSwInfo('[push-sw] pushsubscriptionchange received', {
        hadOldSubscription: Boolean(event.oldSubscription),
    });

    event.waitUntil(
        Promise.all([self.registration.update(), notifySubscriptionChange()]),
    );
}

async function notifySubscriptionChange() {
    const windowClients = await self.clients.matchAll({
        type: 'window',
        includeUncontrolled: true,
    });

    windowClients.forEach((client) =>
        client.postMessage({ type: 'PUSH_SUBSCRIPTION_CHANGED' }),
    );
}

self.addEventListener('push', (event) => {
    if (typeof self.navigator?.setAppBadge === 'function') {
        event.waitUntil(syncInboxBadge());
    }

    // Firebase Messaging already owns the push event when it is configured.
    // Handling it here as well makes one FCM delivery produce two browser
    // notifications. The raw handler remains only as a no-Firebase fallback.
    if (firebaseMessagingInitialized) {
        pushSwInfo('[push-sw] raw push event delegated to Firebase Messaging');

        return;
    }

    let payload = null;

    try {
        payload = event.data?.json() ?? null;
    } catch (error) {
        pushSwWarn('[push-sw] push payload parse failed', error);
    }

    if (!payload) {
        pushSwInfo('[push-sw] push event received without JSON payload');

        return;
    }

    pushSwInfo('[push-sw] raw push event received', {
        ...buildPushDiagnosticContext(payload, 'service-worker-push'),
        payload,
    });
    event.waitUntil(showNotificationFromPayload(payload, 'service-worker-push'));
});

self.addEventListener('pushsubscriptionchange', handlePushSubscriptionChange);

self.addEventListener('notificationclick', (event) => {
    pushSwInfo('[push-sw] notification click received', event.notification.data ?? {});
    event.notification.close();

    const targetUrl = event.notification.data?.url || '/';

    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clients) => {
            const matchingClient = clients.find((client) => client.url === targetUrl);

            if (matchingClient) {
                return matchingClient.focus();
            }

            return self.clients.openWindow(targetUrl);
        }),
    );
});

try {
    initializeFirebaseMessaging(FIREBASE_MESSAGING_CONFIG ?? {});
} catch (error) {
    pushSwWarn('[push-sw] optional messaging initialization skipped', error);
}
