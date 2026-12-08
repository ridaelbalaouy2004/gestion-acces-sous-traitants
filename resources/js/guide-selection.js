export function initializeGuideSelection({
    recipientCheckboxes,
    selectAllCheckbox,
    selectedCount,
    submitButton,
    guideAvailable,
}) {
    const updateGuideSelection = () => {
        const selectedRecipients = recipientCheckboxes.filter((checkbox) => checkbox.checked).length;

        selectedCount.textContent = String(selectedRecipients);
        submitButton.disabled = selectedRecipients === 0 || !guideAvailable;
        selectAllCheckbox.checked = recipientCheckboxes.length > 0
            && selectedRecipients === recipientCheckboxes.length;
        selectAllCheckbox.indeterminate = selectedRecipients > 0
            && selectedRecipients < recipientCheckboxes.length;
    };

    recipientCheckboxes.forEach((checkbox) => {
        checkbox.addEventListener('change', updateGuideSelection);
    });

    selectAllCheckbox.addEventListener('change', () => {
        recipientCheckboxes.forEach((checkbox) => {
            checkbox.checked = selectAllCheckbox.checked;
        });

        updateGuideSelection();
    });

    updateGuideSelection();
}
