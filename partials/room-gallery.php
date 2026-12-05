<div class="room-photo-gallery" data-room-gallery>
    <button class="room-gallery-main" type="button" data-gallery-open aria-label="Enlarge room photograph">
        <img src="<?= public_escape($galleryPhotos[0]['src']) ?>" alt="<?= public_escape($galleryPhotos[0]['alt']) ?>" data-gallery-main-image>
        <span class="image-disclosure" data-gallery-disclosure <?= $galleryPhotos[0]['illustrative'] ? '' : 'hidden' ?>>Illustrative photo</span>
        <span class="gallery-enlarge-label"><?= public_contact_icon('zoom') ?> Enlarge photo</span>
    </button>
    <?php if (count($galleryPhotos) > 1): ?>
    <div class="room-gallery-thumbnails" role="group" aria-label="Room photographs">
        <?php foreach ($galleryPhotos as $index => $photo): ?>
            <button
                class="room-gallery-thumbnail<?= $index === 0 ? ' active' : '' ?>"
                type="button"
                data-gallery-thumbnail
                data-src="<?= public_escape($photo['src']) ?>"
                data-alt="<?= public_escape($photo['alt']) ?>"
                data-illustrative="<?= $photo['illustrative'] ? 'true' : 'false' ?>"
                aria-label="Show room photo <?= $index + 1 ?><?= $photo['illustrative'] ? ', illustrative' : '' ?>"
                aria-pressed="<?= $index === 0 ? 'true' : 'false' ?>">
                <img src="<?= public_escape($photo['src']) ?>" alt="" loading="lazy">
            </button>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <dialog class="room-gallery-lightbox" data-gallery-lightbox aria-label="Enlarged room photograph">
        <button class="room-gallery-close" type="button" data-gallery-close aria-label="Close enlarged photograph">×</button>
        <img src="<?= public_escape($galleryPhotos[0]['src']) ?>" alt="<?= public_escape($galleryPhotos[0]['alt']) ?>" data-gallery-lightbox-image>
        <span class="image-disclosure" data-gallery-disclosure <?= $galleryPhotos[0]['illustrative'] ? '' : 'hidden' ?>>Illustrative photo</span>
    </dialog>
</div>
<script>
document.querySelectorAll('[data-room-gallery]').forEach((gallery) => {
    const mainImage = gallery.querySelector('[data-gallery-main-image]');
    const lightbox = gallery.querySelector('[data-gallery-lightbox]');
    const lightboxImage = gallery.querySelector('[data-gallery-lightbox-image]');
    const thumbnails = gallery.querySelectorAll('[data-gallery-thumbnail]');

    thumbnails.forEach((thumbnail) => {
        thumbnail.addEventListener('click', () => {
            mainImage.src = thumbnail.dataset.src;
            mainImage.alt = thumbnail.dataset.alt;
            lightboxImage.src = thumbnail.dataset.src;
            lightboxImage.alt = thumbnail.dataset.alt;
            gallery.querySelectorAll('[data-gallery-disclosure]').forEach((label) => {
                label.hidden = thumbnail.dataset.illustrative !== 'true';
            });
            thumbnails.forEach((item) => {
                const active = item === thumbnail;
                item.classList.toggle('active', active);
                item.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
        });
    });

    gallery.querySelector('[data-gallery-open]').addEventListener('click', () => lightbox.showModal());
    gallery.querySelector('[data-gallery-close]').addEventListener('click', () => lightbox.close());
    lightbox.addEventListener('click', (event) => {
        if (event.target === lightbox) lightbox.close();
    });
});
</script>
