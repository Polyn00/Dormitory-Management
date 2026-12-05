(() => {
    const gallery = document.querySelector('[data-room-photos]');
    if (!gallery) return;

    const grid = gallery.querySelector('[data-photo-grid]');
    const add = gallery.querySelector('[data-photo-add]');
    const placeholder = gallery.querySelector('[data-photo-fallback]');
    const picker = gallery.querySelector('[data-photo-picker]');
    const upload = gallery.querySelector('[data-photo-files]');
    const fields = gallery.querySelector('[data-photo-fields]');
    const status = gallery.querySelector('[data-photo-status]');
    const template = gallery.querySelector('[data-photo-actions]');
    const limit = Number(gallery.dataset.max);
    const removed = new Set();
    const photos = [];
    let cover;
    let replacing;

    function hiddenField(name, value) {
        const field = document.createElement('input');
        field.type = 'hidden';
        field.name = name;
        field.value = value;
        fields.append(field);
    }

    function sync() {
        if (!photos.includes(cover)) cover = photos[0];
        placeholder.hidden = photos.length > 0;
        add.hidden = photos.length >= limit;
        const files = new DataTransfer();
        fields.replaceChildren();
        for (const id of removed) hiddenField('remove_photo_ids[]', id);
        for (const [position, photo] of photos.entries()) {
            photo.image.alt = 'Room photo ' + (position + 1);
            photo.menu.querySelector('summary').setAttribute('aria-label', 'Actions for room photo ' + (position + 1));
            photo.menu.querySelector('[data-action="cover"]').disabled = photo === cover;
            photo.badge.hidden = photo !== cover;
            if (photo.file) {
                const index = files.items.length;
                files.items.add(photo.file);
                if (photo.id) hiddenField('replace_photo_ids[' + index + ']', photo.id);
                else if (photo === cover) hiddenField('cover_upload_index', index);
            }
            if (photo === cover && photo.id) hiddenField('cover_photo_id', photo.id);
        }
        upload.files = files.files;
    }

    function chooseFiles(photo) {
        replacing = photo;
        picker.multiple = !photo;
        picker.value = '';
        picker.click();
    }

    function addTile(card) {
        const image = card.querySelector('img');
        const badge = document.createElement('span');
        badge.className = 'room-photo-tag';
        badge.textContent = 'Cover';
        const menu = template.content.firstElementChild.cloneNode(true);
        card.append(badge, menu);
        const photo = {card, image, badge, menu, id: card.dataset.photoId};
        photos.push(photo);
        if (card.dataset.cover === '1') cover = photo;

        menu.addEventListener('toggle', () => {
            if (!menu.open) return;
            for (const other of photos) {
                if (other !== photo) other.menu.open = false;
            }
        });
        menu.addEventListener('click', event => {
            const action = event.target.closest('[data-action]')?.dataset.action;
            if (!action) return;
            menu.open = false;
            if (action === 'cover') {
                cover = photo;
                sync();
                menu.querySelector('summary').focus();
                status.textContent = 'Cover selected. Save Changes to apply it.';
            } else if (action === 'replace') {
                menu.querySelector('summary').focus();
                chooseFiles(photo);
            } else {
                const position = photos.indexOf(photo);
                if (photo.id) removed.add(photo.id);
                if (photo.previewUrl) URL.revokeObjectURL(photo.previewUrl);
                photos.splice(position, 1);
                card.remove();
                sync();
                (photos[position] || photos[position - 1])?.menu.querySelector('summary').focus();
                if (photos.length === 0) add.focus();
                status.textContent = 'Photo removed from the preview. Save Changes to apply it.';
            }
        });
        return photo;
    }

    function preview(photo, file) {
        if (photo.previewUrl) URL.revokeObjectURL(photo.previewUrl);
        photo.file = file;
        photo.previewUrl = URL.createObjectURL(file);
        photo.image.src = photo.previewUrl;
    }

    for (const existing of grid.querySelectorAll('[data-photo-id]')) addTile(existing);
    sync();

    add.addEventListener('click', () => chooseFiles());
    picker.addEventListener('change', () => {
        const files = [...picker.files];
        if (files.length === 0) return;
        if (files.some(file => file.size === 0 || file.size > Number(gallery.dataset.maxBytes))) {
            status.textContent = 'Choose photos up to 2 MB each.';
            return;
        }
        if (files.some(file => !['image/jpeg', 'image/png', 'image/webp'].includes(file.type))) {
            status.textContent = 'Use JPG, PNG, or WebP photos.';
            return;
        }
        if (replacing) {
            preview(replacing, files[0]);
        } else {
            if (photos.length + files.length > limit) {
                status.textContent = 'Choose up to ' + (limit - photos.length) + ' more photos.';
                return;
            }
            for (const file of files) {
                const card = document.createElement('div');
                card.className = 'room-admin-photo-card';
                card.append(document.createElement('img'));
                grid.insertBefore(card, placeholder);
                preview(addTile(card), file);
            }
        }
        sync();
        if (add.hidden && !replacing) photos.at(-1).menu.querySelector('summary').focus();
        status.textContent = replacing ? 'Replacement ready to save.' : photos.length + ' of ' + limit + ' photos. Save Changes to apply.';
    });
    document.addEventListener('click', event => {
        for (const photo of photos) {
            if (photo.menu.open && !photo.menu.contains(event.target)) photo.menu.open = false;
        }
    });
    gallery.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        const menu = event.target.closest('.room-photo-menu[open]');
        if (menu) {
            event.preventDefault();
            event.stopPropagation();
            menu.open = false;
            menu.querySelector('summary').focus();
        }
    });
})();
