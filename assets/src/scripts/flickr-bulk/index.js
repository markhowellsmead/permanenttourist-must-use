(function () {
    const config = window.ptFlickrBulkConfig;
    const startButton = document.querySelector('[data-pt-flickr-bulk-start]');
    const stopButton = document.querySelector('[data-pt-flickr-bulk-stop]');
    const progress = document.querySelector('[data-pt-flickr-bulk-progress]');
    const selectAll = document.querySelector('[data-pt-flickr-bulk-select-all]');

    if (!config || !config.endpoint || !config.nonce || !startButton || !stopButton || !progress || !selectAll) {
        return;
    }

    const table = selectAll.closest('table');
    let running = false;
    let stopRequested = false;

    const checkboxes = () => Array.from(table.querySelectorAll('[data-pt-flickr-bulk-select]:not(:disabled)'));
    const checkedRows = () =>
        checkboxes()
            .filter(checkbox => checkbox.checked)
            .map(checkbox => checkbox.closest('[data-pt-flickr-bulk-row]'));

    const updateControls = () => {
        const available = checkboxes();
        const checked = available.filter(checkbox => checkbox.checked).length;

        startButton.disabled = running || checked === 0;
        startButton.textContent = checked ? `Convert ${checked} selected` : 'Convert selected shortcodes';
        selectAll.disabled = running || available.length === 0;
        selectAll.checked = available.length > 0 && checked === available.length;
        selectAll.indeterminate = checked > 0 && checked < available.length;
        available.forEach(checkbox => (checkbox.disabled = running));
    };

    const setStatus = (row, text, colour = '') => {
        const cell = row.querySelector('[data-pt-flickr-bulk-status]');
        cell.textContent = text;
        cell.style.color = colour;
    };

    const showPreview = (row, url) => {
        if (!url) {
            return;
        }

        const image = document.createElement('img');
        image.src = url;
        image.alt = '';
        image.loading = 'lazy';
        image.style.cssText = 'display: block; max-width: 150px; max-height: 100px; height: auto;';
        row.querySelector('[data-pt-flickr-bulk-preview]').replaceChildren(image);
    };

    const convert = async row => {
        const response = await fetch(config.endpoint, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-WP-Nonce': config.nonce,
            },
            body: JSON.stringify({
                post_id: Number(row.dataset.postId),
                attributes: JSON.parse(row.dataset.attributes),
            }),
        });

        let result = {};

        try {
            result = await response.json();
        } catch (error) {
            // The server didn't return JSON, e.g. after a PHP fatal error or a timeout.
        }

        if (!response.ok) {
            throw new Error(result.message || `The server returned an error (${response.status}).`);
        }

        return result;
    };

    selectAll.addEventListener('change', () => {
        checkboxes().forEach(checkbox => (checkbox.checked = selectAll.checked));
        updateControls();
    });

    // WordPress's own list table script also toggles the checkboxes without
    // firing change events, so update after any click in the table.
    table.addEventListener('click', () => setTimeout(updateControls));
    table.addEventListener('change', updateControls);

    startButton.addEventListener('click', async () => {
        const rows = checkedRows();

        if (!rows.length) {
            return;
        }

        running = true;
        stopRequested = false;
        stopButton.hidden = false;
        stopButton.disabled = false;
        updateControls();

        let converted = 0;
        let failed = 0;

        for (const [index, row] of rows.entries()) {
            if (stopRequested) {
                break;
            }

            progress.textContent = `Converting ${index + 1} of ${rows.length}…`;
            setStatus(row, 'Converting…');

            const checkbox = row.querySelector('[data-pt-flickr-bulk-select]');

            try {
                const result = await convert(row);
                converted++;
                // A converted shortcode can't be converted again.
                checkbox.checked = false;
                checkbox.removeAttribute('data-pt-flickr-bulk-select');
                checkbox.disabled = true;
                setStatus(row, `Converted (media library entry ${result.attachment_id})`, '#007017');
                showPreview(row, result.thumbnail_url);
            } catch (error) {
                failed++;
                setStatus(row, `Failed: ${error.message}`, '#b32d2e');
            }
        }

        const summary = `${converted} converted, ${failed} failed.`;
        progress.textContent = stopRequested ? `Stopped. ${summary}` : `Finished. ${summary}`;
        running = false;
        stopButton.hidden = true;
        updateControls();
    });

    stopButton.addEventListener('click', () => {
        stopRequested = true;
        stopButton.disabled = true;
        progress.textContent = 'Stopping after the current shortcode…';
    });

    updateControls();
})();
