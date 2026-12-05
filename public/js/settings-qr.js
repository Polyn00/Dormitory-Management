(() => {
    const editor = document.querySelector('[data-qr-editor]');
    if (!editor) return;

    const add = editor.querySelector('[data-qr-add]');
    const preview = editor.querySelector('[data-qr-preview]');
    const image = preview.querySelector('img');
    const menu = preview.querySelector('details');
    const picker = editor.querySelector('[data-qr-picker]');
    const upload = editor.querySelector('[data-qr-file]');
    const remove = editor.querySelector('[data-qr-removal]');
    const status = editor.querySelector('[data-qr-status]');
    const hasSavedQr = image.hasAttribute('src');
    let previewUrl;

    function openPicker() {
        picker.value = '';
        picker.click();
    }

    function stage(file) {
        const files = new DataTransfer();
        if (file) files.items.add(file);
        upload.files = files.files;
        remove.checked = !file && hasSavedQr;
        if (previewUrl) URL.revokeObjectURL(previewUrl);
        previewUrl = file ? URL.createObjectURL(file) : null;
        if (previewUrl) image.src = previewUrl;
        else image.removeAttribute('src');
        preview.hidden = !file;
        add.hidden = !!file;
        upload.dispatchEvent(new Event('change', {bubbles: true}));
    }

    add.addEventListener('click', openPicker);
    editor.querySelector('[data-qr-replace]').addEventListener('click', () => {
        menu.open = false;
        menu.querySelector('summary').focus();
        openPicker();
    });
    editor.querySelector('[data-qr-remove]').addEventListener('click', () => {
        menu.open = false;
        stage(null);
        status.textContent = hasSavedQr ? 'Save Changes to remove the QR code.' : 'Selected QR code removed.';
        add.focus();
    });
    picker.addEventListener('change', () => {
        const file = picker.files[0];
        if (!file) return;
        if (!file.size || file.size > Number(editor.dataset.maxBytes)) {
            status.textContent = 'Choose an image up to 2 MB.';
            return;
        }
        if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) {
            status.textContent = 'Choose a JPG, PNG, or WebP image.';
            return;
        }
        stage(file);
        status.textContent = 'QR code ready to save.';
        menu.querySelector('summary').focus();
    });
    document.addEventListener('click', event => {
        if (menu.open && !menu.contains(event.target)) menu.open = false;
    });
    menu.addEventListener('keydown', event => {
        if (event.key === 'Escape' && menu.open) {
            menu.open = false;
            menu.querySelector('summary').focus();
        }
    });
})();
