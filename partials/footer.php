<script>
const hamburgerBtn = document.getElementById('hamburgerBtn');
const slideMenu = document.getElementById('slideMenu');
const closeMenu = document.getElementById('closeMenu');
const menuOverlay = document.getElementById('menuOverlay');

if (hamburgerBtn && slideMenu && closeMenu && menuOverlay) {

    function openMenu() {
        slideMenu.classList.add('open');
        menuOverlay.classList.add('show');
        hamburgerBtn.setAttribute('aria-expanded', 'true');
    }

    function hideMenu() {
        slideMenu.classList.remove('open');
        menuOverlay.classList.remove('show');   
        hamburgerBtn.setAttribute('aria-expanded', 'false');
    }

    hamburgerBtn.addEventListener('click', openMenu);
    closeMenu.addEventListener('click', hideMenu);
    menuOverlay.addEventListener('click', hideMenu);

    document.addEventListener('keydown', function(event) {
        if (event.key === 'Escape') {
            hideMenu();
        }
    });
}
</script>

    </main>
</div>

<script src="/dormitorysystem/public/js/dashboard.js"></script>

</body>
</html>
