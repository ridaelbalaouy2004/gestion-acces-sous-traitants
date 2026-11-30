import assert from 'node:assert/strict';
import test from 'node:test';
import { initializeNavigationContext } from '../../resources/js/navigation-context.js';

class FakeStorage {
    constructor() {
        this.items = new Map();
    }

    getItem(key) {
        return this.items.get(key) ?? null;
    }

    setItem(key, value) {
        this.items.set(key, value);
    }

    removeItem(key) {
        this.items.delete(key);
    }
}

function fakeElement(tagName, { attributes = {}, parentElement = null, top = 0 } = {}) {
    return {
        tagName,
        attributes,
        parentElement,
        top,
        open: false,
        dataset: {},
        method: 'GET',
        action: '',
        getAttribute(name) {
            return this.attributes[name] ?? null;
        },
        getBoundingClientRect() {
            return { top: this.top };
        },
    };
}

function fakeEnvironment({ href, storage = new FakeStorage(), elements = [], scrollX = 0, scrollY = 0 }) {
    const listeners = {};
    const document = {
        body: fakeElement('BODY'),
        elements,
        readyState: 'loading',
        addEventListener(type, callback) {
            listeners[type] = callback;
        },
        querySelectorAll() {
            return this.elements;
        },
    };
    const window = {
        location: { href },
        scrollX,
        scrollY,
        sessionStorage: storage,
        listeners: {},
        addEventListener(type, callback) {
            this.listeners[type] = callback;
        },
        requestAnimationFrame(callback) {
            callback();
        },
        scrollTo(x, y) {
            this.scrollX = x;
            this.scrollY = y;
        },
    };

    return { document, listeners, storage, window };
}

test('restores open sections and the scroll anchor after a same-page mutation redirect', () => {
    const href = 'http://localhost/resources?search=teams&page=2';
    const source = fakeEnvironment({ href, scrollX: 40, scrollY: 500 });
    const sourceSection = fakeElement('DETAILS', {
        attributes: { name: 'resource-sections-42' },
        parentElement: source.document.body,
        top: 120,
    });
    const form = fakeElement('FORM', { parentElement: sourceSection });
    form.method = 'POST';
    form.action = 'http://localhost/resources';
    sourceSection.open = true;
    source.document.elements = [sourceSection];

    initializeNavigationContext(source.window, source.document);
    source.listeners.submit({ target: form, defaultPrevented: false });

    const destination = fakeEnvironment({
        href,
        storage: source.storage,
    });
    const destinationSection = fakeElement('DETAILS', {
        attributes: { name: 'resource-sections-42' },
        parentElement: destination.document.body,
        top: 320,
    });
    destination.document.elements = [destinationSection];

    initializeNavigationContext(destination.window, destination.document);
    destination.window.listeners.pageshow();

    assert.equal(destinationSection.open, true);
    assert.equal(destination.window.scrollX, 40);
    assert.equal(destination.window.scrollY, 200);
    assert.equal(destination.storage.getItem('app:navigation-context'), null);
});

test('falls back to the saved scroll position when the submitted element no longer exists', () => {
    const source = fakeEnvironment({
        href: 'http://localhost/resources?status=pending',
        scrollY: 410,
    });
    const section = fakeElement('DETAILS', {
        attributes: { name: 'resource-sections-42' },
        parentElement: source.document.body,
        top: 100,
    });
    const form = fakeElement('FORM', { parentElement: section });
    form.method = 'DELETE';
    form.action = 'http://localhost/resources/42';
    source.document.elements = [section];

    initializeNavigationContext(source.window, source.document);
    source.listeners.submit({ target: form, defaultPrevented: false });

    const destination = fakeEnvironment({
        href: 'http://localhost/resources?status=pending',
        storage: source.storage,
    });

    initializeNavigationContext(destination.window, destination.document);
    destination.window.listeners.pageshow();

    assert.equal(destination.window.scrollY, 410);
});

test('does not save context for cancelled, read-only, excluded, or external forms', () => {
    const environment = fakeEnvironment({ href: 'http://localhost/resources' });
    const form = fakeElement('FORM');
    form.action = 'http://localhost/resources';

    initializeNavigationContext(environment.window, environment.document);

    form.method = 'GET';
    environment.listeners.submit({ target: form, defaultPrevented: false });

    form.method = 'POST';
    environment.listeners.submit({ target: form, defaultPrevented: true });

    form.dataset.preserveNavigation = 'false';
    environment.listeners.submit({ target: form, defaultPrevented: false });

    delete form.dataset.preserveNavigation;
    form.action = 'https://external.example/resources';
    environment.listeners.submit({ target: form, defaultPrevented: false });

    assert.equal(environment.storage.getItem('app:navigation-context'), null);
});

test('discards pending context when the destination page differs', () => {
    const source = fakeEnvironment({ href: 'http://localhost/resources', scrollY: 500 });
    const form = fakeElement('FORM');
    form.method = 'POST';
    form.action = 'http://localhost/resources';

    initializeNavigationContext(source.window, source.document);
    source.listeners.submit({ target: form, defaultPrevented: false });

    const destination = fakeEnvironment({
        href: 'http://localhost/resources/created',
        storage: source.storage,
    });

    initializeNavigationContext(destination.window, destination.document);
    destination.window.listeners.pageshow();

    assert.equal(destination.window.scrollY, 0);
    assert.equal(destination.storage.getItem('app:navigation-context'), null);
});
