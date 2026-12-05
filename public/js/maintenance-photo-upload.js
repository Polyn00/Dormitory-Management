(() => {
    const uploader = document.querySelector('[data-maintenance-upload]');
    if (!uploader) return;

    const input = uploader.querySelector('input[type="file"]');
    const tile = uploader.querySelector('.maintenance-upload-tile');
    const preview = uploader.querySelector('[data-maintenance-preview]');
    const image = preview.querySelector('img');
    const menu = preview.querySelector('details');
    const menuTrigger = menu.querySelector('summary');
    const status = uploader.querySelector('.maintenance-upload-status');
    const replacement = document.createElement('input');
    replacement.type = 'file';
    replacement.accept = input.accept;
    replacement.hidden = true;
    uploader.append(replacement);
    let previewUrl;

    function renderPhoto(file) {
        if (previewUrl) URL.revokeObjectURL(previewUrl);
        previewUrl = file ? URL.createObjectURL(file) : null;
        if (file) image.src = previewUrl;
        else image.removeAttribute('src');
        tile.hidden = Boolean(file);
        preview.hidden = !file;
        input.tabIndex = file ? -1 : 0;
    }

    function selectPhoto(picker) {
        const [file] = picker.files;
        if (!file) return;
        if (file.size === 0 || file.size > Number(uploader.dataset.maxBytes)) {
            status.textContent = 'Choose a nonempty photo up to 2 MB.';
        } else if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
            status.textContent = 'Choose a JPG, PNG, or WebP photo.';
        } else {
            if (picker === replacement) input.files = replacement.files;
            renderPhoto(file);
            status.textContent = 'Photo attached.';
            menuTrigger.focus();
            return;
        }
        picker.value = '';
    }

    input.addEventListener('change', () => selectPhoto(input));
    replacement.addEventListener('change', () => selectPhoto(replacement));
    uploader.querySelector('[data-photo-replace]').addEventListener('click', () => {
        menu.open = false;
        menuTrigger.focus();
        replacement.value = '';
        replacement.click();
    });
    uploader.querySelector('[data-photo-remove]').addEventListener('click', () => {
        input.value = '';
        replacement.value = '';
        menu.open = false;
        renderPhoto(null);
        status.textContent = 'Photo removed.';
        input.focus();
    });
    document.addEventListener('click', event => {
        if (menu.open && !menu.contains(event.target)) menu.open = false;
    });
    menu.addEventListener('keydown', event => {
        if (event.key === 'Escape' && menu.open) {
            menu.open = false;
            menuTrigger.focus();
        }
    });
})();
