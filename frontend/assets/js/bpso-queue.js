document.addEventListener('DOMContentLoaded', () => {
    const queue = document.querySelector('.bpso-online-queue');
    if (!queue) return;

    const search = queue.querySelector('#bpsoQueueSearch');
    const filters = [...queue.querySelectorAll('[data-bpso-filter]')];
    const concernFilters = [...queue.querySelectorAll('[data-bpso-concern-filter]')];
    const rows = [...queue.querySelectorAll('#bpsoQueueRows tr[data-bpso-state]')];
    const empty = queue.querySelector('#bpsoQueueNoResults');
    let selected = 'all';
    let selectedConcern = 'all';

    const update = () => {
        const query = search.value.trim().toLocaleLowerCase();
        let visible = 0;
        rows.forEach((row) => {
            const matches = (selected === 'all' || row.dataset.bpsoState === selected)
                && (selectedConcern === 'all' || row.dataset.bpsoConcern === selectedConcern)
                && (query === '' || row.dataset.bpsoSearch.includes(query));
            row.hidden = !matches;
            if (matches) visible++;
        });
        if (empty) empty.hidden = visible !== 0;
    };

    filters.forEach((button) => button.addEventListener('click', () => {
        selected = button.dataset.bpsoFilter;
        filters.forEach((item) => item.setAttribute('aria-pressed', String(item === button)));
        update();
    }));
    concernFilters.forEach((button) => button.addEventListener('click', () => {
        selectedConcern = button.dataset.bpsoConcernFilter;
        concernFilters.forEach((item) => item.setAttribute('aria-pressed', String(item === button)));
        update();
    }));
    search.addEventListener('input', update);
});
