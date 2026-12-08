const STORAGE_KEY = 'app:navigation-context';
const SCROLL_POSITION_STORAGE_PREFIX = 'app:scroll-position:';
const MAX_CONTEXT_AGE = 30 * 60 * 1000;
const MUTATING_METHODS = new Set(['POST', 'PUT', 'PATCH', 'DELETE']);

function hash(value) {
    let result = 2166136261;

    for (let index = 0; index < value.length; index += 1) {
        result = Math.imul(result ^ value.charCodeAt(index), 16777619);
    }

    return (result >>> 0).toString(36);
}

function pageKey(location) {
    const url = new URL(location.href);

    return hash(`${url.pathname}${url.search}`);
}

function scrollPositionStorageKey(location) {
    return `${SCROLL_POSITION_STORAGE_PREFIX}${pageKey(location)}`;
}

function navigationType(rootWindow) {
    const navigationEntry = rootWindow.performance?.getEntriesByType?.('navigation')?.[0];

    if (navigationEntry?.type) {
        return navigationEntry.type;
    }

    return rootWindow.performance?.navigation?.type === 1 ? 'reload' : null;
}

function setManualScrollRestoration(rootWindow) {
    if (rootWindow.history && rootWindow.history.scrollRestoration !== undefined) {
        rootWindow.history.scrollRestoration = 'manual';
    }
}

function restoreNativeScrollRestoration(rootWindow) {
    if (rootWindow.history?.scrollRestoration === 'manual') {
        rootWindow.history.scrollRestoration = 'auto';
    }
}

function keyedDetails(rootDocument) {
    const details = Array.from(rootDocument.querySelectorAll('details'));

    return details.map((element, index) => {
        const customKey = element.getAttribute('data-navigation-key');
        const id = element.getAttribute('id');

        if (customKey) {
            return { element, key: `data:${hash(customKey)}` };
        }

        if (id) {
            return { element, key: `id:${hash(id)}` };
        }

        const name = element.getAttribute('name');

        if (name) {
            const groupIndex = details.filter((detail) => detail.getAttribute('name') === name).indexOf(element);

            return { element, key: `details:${hash(name)}:${groupIndex}` };
        }

        return { element, key: `details:index:${index}` };
    });
}

function captureContext(rootWindow, rootDocument) {
    const openDetails = keyedDetails(rootDocument)
        .filter(({ element }) => element.open)
        .map(({ key }) => key);

    return {
        savedAt: Date.now(),
        pageKey: pageKey(rootWindow.location),
        scrollX: rootWindow.scrollX,
        scrollY: rootWindow.scrollY,
        openDetails,
    };
}

function isEligibleForm(rootWindow, form) {
    if (
        form.tagName !== 'FORM'
        || form.dataset?.preserveNavigation === 'false'
        || ! MUTATING_METHODS.has(String(form.method || 'GET').toUpperCase())
    ) {
        return false;
    }

    return new URL(form.action || rootWindow.location.href, rootWindow.location.href).origin
        === new URL(rootWindow.location.href).origin;
}

function parseStoredValue(serializedValue) {
    try {
        return JSON.parse(serializedValue);
    } catch (error) {
        if (error instanceof SyntaxError) {
            return null;
        }

        throw error;
    }
}

function isRecentPosition(position) {
    if (
        ! position
        || ! Number.isFinite(position.savedAt)
        || Date.now() - position.savedAt < 0
        || Date.now() - position.savedAt > MAX_CONTEXT_AGE
        || ! Number.isFinite(position.scrollX)
        || ! Number.isFinite(position.scrollY)
    ) {
        return false;
    }

    return true;
}

function restoreScrollPosition(rootWindow, position) {
    rootWindow.requestAnimationFrame(() => {
        if (rootWindow.scrollX !== position.scrollX || rootWindow.scrollY !== position.scrollY) {
            rootWindow.scrollTo(position.scrollX, position.scrollY);
        }

        restoreNativeScrollRestoration(rootWindow);
    });
}

function restoreOpenDetails(rootDocument, context) {
    const details = keyedDetails(rootDocument);
    const openDetails = new Set(context.openDetails);

    for (const { element, key } of details) {
        element.open = openDetails.has(key);
    }
}

export function initializeNavigationContext(rootWindow = window, rootDocument = document) {
    const storage = rootWindow.sessionStorage;
    const isReload = navigationType(rootWindow) === 'reload';

    if (isReload || storage.getItem(STORAGE_KEY) !== null) {
        setManualScrollRestoration(rootWindow);
    }

    rootDocument.addEventListener('submit', (event) => {
        const form = event.target;

        if (event.defaultPrevented || ! isEligibleForm(rootWindow, form)) {
            return;
        }

        setManualScrollRestoration(rootWindow);
        storage.setItem(
            STORAGE_KEY,
            JSON.stringify(captureContext(rootWindow, rootDocument)),
        );
    });

    const savePagePosition = () => {
        storage.setItem(
            scrollPositionStorageKey(rootWindow.location),
            JSON.stringify({
                savedAt: Date.now(),
                scrollX: rootWindow.scrollX,
                scrollY: rootWindow.scrollY,
            }),
        );
    };

    let saveScheduled = false;
    const savePagePositionAfterScroll = () => {
        if (saveScheduled) {
            return;
        }

        saveScheduled = true;
        rootWindow.requestAnimationFrame(() => {
            saveScheduled = false;
            savePagePosition();
        });
    };

    rootWindow.addEventListener('scroll', savePagePositionAfterScroll, { passive: true });
    rootWindow.addEventListener('pagehide', savePagePosition);

    let restorationStarted = false;
    const restoreContext = () => {
        if (restorationStarted) {
            return;
        }

        restorationStarted = true;
        const serializedContext = storage.getItem(STORAGE_KEY);

        if (serializedContext !== null) {
            storage.removeItem(STORAGE_KEY);
            const context = parseStoredValue(serializedContext);

            if (
                isRecentPosition(context)
                && Array.isArray(context.openDetails)
            ) {
                if (context.pageKey === pageKey(rootWindow.location)) {
                    restoreOpenDetails(rootDocument, context);
                }

                restoreScrollPosition(rootWindow, context);

                return;
            }
        }

        if (! isReload) {
            restoreNativeScrollRestoration(rootWindow);

            return;
        }

        const positionKey = scrollPositionStorageKey(rootWindow.location);
        const serializedPosition = storage.getItem(positionKey);

        if (serializedPosition === null) {
            restoreNativeScrollRestoration(rootWindow);

            return;
        }

        const position = parseStoredValue(serializedPosition);

        if (! isRecentPosition(position)) {
            storage.removeItem(positionKey);
            restoreNativeScrollRestoration(rootWindow);

            return;
        }

        restoreScrollPosition(rootWindow, position);
    };

    rootWindow.addEventListener('pageshow', restoreContext, { once: true });

    if (rootDocument.readyState === 'complete') {
        restoreContext();
    }
}
