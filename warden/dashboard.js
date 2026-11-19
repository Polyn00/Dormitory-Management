
const hamburgerBtn = document.getElementById("hamburgerBtn");
const slideMenu = document.getElementById("slideMenu");
const menuOverlay = document.getElementById("menuOverlay");
const closeMenu = document.getElementById("closeMenu");

// OPEN MENU ONLY WHEN HAMBURGER IS CLICKED
function openMenu() {
    slideMenu.classList.add("active");
    menuOverlay.classList.add("active");

    hamburgerBtn.setAttribute("aria-expanded", "true");
}

// CLOSE MENU
function closeMenuFunction() {
    slideMenu.classList.remove("active");
    menuOverlay.classList.remove("active");

    hamburgerBtn.setAttribute("aria-expanded", "false");
}

// CLICK HAMBURGER
hamburgerBtn.addEventListener("click", openMenu);

// CLICK CLOSE BUTTON
closeMenu.addEventListener("click", closeMenuFunction);

// CLICK OUTSIDE MENU
menuOverlay.addEventListener("click", closeMenuFunction);
