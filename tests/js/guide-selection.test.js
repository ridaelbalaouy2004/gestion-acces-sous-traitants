import assert from 'node:assert/strict';
import test from 'node:test';
import { initializeGuideSelection } from '../../resources/js/guide-selection.js';

class FakeControl {
    constructor() {
        this.checked = false;
        this.disabled = false;
        this.indeterminate = false;
        this.textContent = '';
        this.listeners = new Map();
    }

    addEventListener(event, listener) {
        this.listeners.set(event, listener);
    }

    dispatch(event) {
        this.listeners.get(event)?.();
    }
}

test('updates the count and bulk controls as recipients are selected', () => {
    const recipientCheckboxes = [new FakeControl(), new FakeControl()];
    const selectAllCheckbox = new FakeControl();
    const selectedCount = new FakeControl();
    const submitButton = new FakeControl();

    initializeGuideSelection({
        recipientCheckboxes,
        selectAllCheckbox,
        selectedCount,
        submitButton,
        guideAvailable: true,
    });

    assert.equal(selectedCount.textContent, '0');
    assert.equal(submitButton.disabled, true);

    recipientCheckboxes[0].checked = true;
    recipientCheckboxes[0].dispatch('change');

    assert.equal(selectedCount.textContent, '1');
    assert.equal(submitButton.disabled, false);
    assert.equal(selectAllCheckbox.indeterminate, true);

    selectAllCheckbox.checked = true;
    selectAllCheckbox.dispatch('change');

    assert.equal(recipientCheckboxes.every((checkbox) => checkbox.checked), true);
    assert.equal(selectedCount.textContent, '2');
    assert.equal(selectAllCheckbox.checked, true);
    assert.equal(selectAllCheckbox.indeterminate, false);

    selectAllCheckbox.checked = false;
    selectAllCheckbox.dispatch('change');

    assert.equal(recipientCheckboxes.some((checkbox) => checkbox.checked), false);
    assert.equal(selectedCount.textContent, '0');
    assert.equal(submitButton.disabled, true);
});

test('keeps sending disabled when the shared Guide is unavailable', () => {
    const recipientCheckboxes = [new FakeControl()];
    const selectAllCheckbox = new FakeControl();
    const selectedCount = new FakeControl();
    const submitButton = new FakeControl();

    initializeGuideSelection({
        recipientCheckboxes,
        selectAllCheckbox,
        selectedCount,
        submitButton,
        guideAvailable: false,
    });

    recipientCheckboxes[0].checked = true;
    recipientCheckboxes[0].dispatch('change');

    assert.equal(selectedCount.textContent, '1');
    assert.equal(submitButton.disabled, true);
});
