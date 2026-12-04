    <footer class="public-footer">
        <a href="<?= public_escape($publicHomeHref) ?>">DormEase</a>
        <span>Comfortable student accommodation and support.</span>
        <?php if (!empty($showPublicFooterContact) && isset($publicContactSettings) && public_has_contact($publicContactSettings)): ?>
            <div class="public-footer-contact"><?php public_render_contact_details($publicContactSettings); ?></div>
        <?php endif; ?>
    </footer>
</body>
</html>
