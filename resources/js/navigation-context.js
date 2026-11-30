const STORAGE_KEY = 'app:navigation-context';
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

function keyedElements(rootDocument) {
    const elements = Array.from(rootDocument.querySelectorAll('details, [id], [data-navigation-key]'));
    const details = elements.filter((element) => element.tagName === 'DETAILS');

    return elements.map((element) => {
        const customKey = element.getAttribute('data-navigation-key');
        const id = element.getAttribute('id');

        if (customKey) {
            return { element, key: `data:${hash(customKey)}` };
        }

        if (id) {
            return { element, key: `id:${hash(id)}` };
        }

        if (element.tagName !== 'DETAILS') {
            return null;
        }

        const name = element.getAttribute('name');

        if (name) {
            const groupIndex = details.filter((detail) => detail.getAttribute('name') === name).indexOf(element);

            return { element, key: `details:${hash(name)}:${groupIndex}` };
        }

        return { element, key: `details:index:${details.indexOf(element)}` };
    }).filter(Boolean);
}

function captureContext(rootWindow, rootDocument, form) {
    const keyed = keyedElements(rootDocument);
    const keysByElement = new Map(keyed.map(({ element, key }) => [element, key]));
    const openDetails = keyed
        .filter(({ element }) => element.tagName === 'DETAILS' && element.open)
        .map(({ key }) => key);
    const anchors = [];

    for (let element = form; element && element !== rootDocument.body; element = element.parentElement) {
        const key = keysByElement.get(element);

        if (key) {
            anchors.push({
                key,
                viewportTop: element.getBoundingClientRect().top,
            });
        }
    }

    return {
        savedAt: Date.now(),
        pageKey: pageKey(rootWindow.location),
        scrollX: rootWindow.scrollX,
        scrollY: rootWindow.scrollY,
        openDetails,
        anchors,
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

export function initializeNavigationContext(rootWindow = window, rootDocument = document) {
    rootDocument.addEventListener('submit', (event) => {
        const form = event.target;

        if (event.defaultPrevented || ! isEligibleForm(rootWindow, form)) {
            return;
        }

        rootWindow.sessionStorage.setItem(
            STORAGE_KEY,
            JSON.stringify(captureContext(rootWindow, rootDocument, form)),
        );
    });

    const restoreContext = () => {
        const serializedContext = rootWindow.sessionStorage.getItem(STORAGE_KEY);

        if (serializedContext === null) {
            return;
        }

        rootWindow.sessionStorage.removeItem(STORAGE_KEY);

        let context;

        try {
            context = JSON.parse(serializedContext);
        } catch (error) {
            if (error instanceof SyntaxError) {
                return;
            }

            throw error;
        }

        if (
            ! context
            || ! Number.isFinite(context.savedAt)
            || Date.now() - context.savedAt < 0
            || Date.now() - context.savedAt > MAX_CONTEXT_AGE
            || ! Number.isFinite(context.scrollX)
            || ! Number.isFinite(context.scrollY)
            || context.pageKey !== pageKey(rootWindow.location)
            || ! Array.isArray(context.openDetails)
            || ! Array.isArray(context.anchors)
        ) {
            return;
        }

        const keyed = keyedElements(rootDocument);
        const elementsByKey = new Map(keyed.map(({ element, key }) => [key, element]));
        const openDetails = new Set(context.openDetails);

        for (const { element, key } of keyed) {
            if (element.tagName === 'DETAILS') {
                element.open = openDetails.has(key);
            }
        }

        const anchor = context.anchors.find(({ key }) => elementsByKey.has(key));

        rootWindow.requestAnimationFrame(() => {
            if (anchor) {
                const element = elementsByKey.get(anchor.key);
                const documentTop = element.getBoundingClientRect().top + rootWindow.scrollY;

                rootWindow.scrollTo(context.scrollX, Math.max(0, documentTop - anchor.viewportTop));

                return;
            }

            rootWindow.scrollTo(context.scrollX, context.scrollY);
        });
    };

    rootWindow.addEventListener('pageshow', restoreContext, { once: true });

    if (rootDocument.readyState === 'complete') {
        restoreContext();
    }
}
