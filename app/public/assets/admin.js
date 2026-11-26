(() => {
    const counter = document.getElementById('new-selected-count');
    const syncCount = () => {
        if (!counter) {
            return;
        }
        const picker = document.querySelector('[data-picker="new"]');
        counter.textContent = picker ? picker.querySelectorAll('input[type="checkbox"]:checked').length : 0;
    };
    document.querySelectorAll('[data-picker="new"] input[type="checkbox"]').forEach((box) => {
        box.addEventListener('change', syncCount);
    });
    document.querySelector('[data-select-all="new"]')?.addEventListener('click', () => {
        document.querySelectorAll('[data-picker="new"] input[type="checkbox"]').forEach((box) => {
            box.checked = true;
        });
        syncCount();
    });
    document.querySelector('[data-select-none="new"]')?.addEventListener('click', () => {
        document.querySelectorAll('[data-picker="new"] input[type="checkbox"]').forEach((box) => {
            box.checked = false;
        });
        syncCount();
    });
    syncCount();
})();
