(() => {
    document.querySelectorAll('[data-review-table]').forEach((section) => {
        const table = section.querySelector('tbody');
        if (!table) return;

        const rows = Array.from(table.rows);
        const search = section.querySelector('[data-review-search]');
        const filter = section.querySelector('[data-review-filter]');
        const previous = section.querySelector('[data-review-prev]');
        const next = section.querySelector('[data-review-next]');
        const pageLabel = section.querySelector('[data-review-page]');
        let page = 1;
        const pageSize = 5;

        const update = () => {
            const query = search?.value.trim().toLocaleLowerCase() || '';
            const filterValue = filter?.value || '';
            const matching = rows.filter((row) => {
                const textMatches = query === '' || row.textContent.toLocaleLowerCase().includes(query);
                const filterMatches = filterValue === ''
                    || (row.dataset.issueType || '') === filterValue;
                return textMatches && filterMatches;
            });
            const pageCount = Math.max(1, Math.ceil(matching.length / pageSize));
            page = Math.min(page, pageCount);
            const start = (page - 1) * pageSize;
            const visible = new Set(matching.slice(start, start + pageSize));
            rows.forEach((row) => { row.hidden = !visible.has(row); });
            if (pageLabel) pageLabel.textContent = matching.length === 0
                ? 'No matching records'
                : `Page ${page} of ${pageCount} · ${matching.length} record${matching.length === 1 ? '' : 's'}`;
            if (previous) previous.disabled = page <= 1;
            if (next) next.disabled = page >= pageCount;
        };

        search?.addEventListener('input', () => { page = 1; update(); });
        filter?.addEventListener('change', () => { page = 1; update(); });
        previous?.addEventListener('click', () => { page -= 1; update(); });
        next?.addEventListener('click', () => { page += 1; update(); });
        update();
    });

    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-review-details]');
        if (!button) return;
        const detailText = (button.dataset.reviewDetails || '').trim();
        if (!detailText) return;
        const dialog = document.getElementById('admin-review-details-dialog');
        if (!dialog) return;
        const title = dialog.querySelector('[data-review-detail-title]');
        const copy = dialog.querySelector('[data-review-detail-copy]');
        if (title) title.textContent = button.dataset.reviewTitle || 'Record details';
        if (copy) copy.textContent = detailText;
        window.openDormEaseDialog(dialog);
    });

    document.getElementById('admin-review-details-dialog')?.addEventListener('close', () => {
        const dialog = document.getElementById('admin-review-details-dialog');
        const title = dialog?.querySelector('[data-review-detail-title]');
        const copy = dialog?.querySelector('[data-review-detail-copy]');
        if (title) title.textContent = 'Record details';
        if (copy) copy.textContent = '';
    });
})();
