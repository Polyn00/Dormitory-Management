
function initializeMenu() {
    const hamburgerBtn = document.getElementById("hamburgerBtn");
    const slideMenu = document.getElementById("slideMenu");
    const storageKey = "dormEase.sidebarOpen";

    if (hamburgerBtn && slideMenu) {
        function updateMenu(isOpen) {
            slideMenu.classList.toggle("open", isOpen);
            slideMenu.setAttribute("aria-hidden", String(!isOpen));
            hamburgerBtn.setAttribute("aria-expanded", String(isOpen));
            hamburgerBtn.setAttribute("aria-label", isOpen ? "Close menu" : "Open menu");
        }

        updateMenu(sessionStorage.getItem(storageKey) === "true");

        hamburgerBtn.addEventListener("click", function () {
            const isOpen = hamburgerBtn.getAttribute("aria-expanded") !== "true";
            sessionStorage.setItem(storageKey, String(isOpen));
            updateMenu(isOpen);
        });
    }
}

function initializeRecordActions() {
    const menu = document.getElementById("record-action-menu");
    const actionButtons = document.querySelectorAll(".record-actions-trigger");

    if (menu) {
        let activeButton = null;

        function closeMenu(returnFocus) {
            menu.classList.remove("is-open");
            menu.hidden = true;
            menu.style.removeProperty("left");
            menu.style.removeProperty("top");
            menu.style.removeProperty("visibility");

            if (activeButton) {
                activeButton.setAttribute("aria-expanded", "false");
                if (returnFocus) {
                    activeButton.focus();
                }
            }

            activeButton = null;
        }

        function positionMenu() {
            if (!activeButton || menu.hidden) {
                return;
            }

            const buttonRect = activeButton.getBoundingClientRect();
            if (
                buttonRect.bottom < 0
                || buttonRect.top > window.innerHeight
                || buttonRect.right < 0
                || buttonRect.left > document.documentElement.clientWidth
            ) {
                closeMenu(false);
                return;
            }

            menu.style.visibility = "hidden";
            const menuRect = menu.getBoundingClientRect();
            const viewportWidth = document.documentElement.clientWidth;
            const viewportHeight = window.innerHeight;
            const left = Math.max(
                8,
                Math.min(buttonRect.right - menuRect.width, viewportWidth - menuRect.width - 8)
            );
            let top = buttonRect.bottom + 6;

            if (top + menuRect.height > viewportHeight - 8) {
                top = buttonRect.top - menuRect.height - 6;
            }

            menu.style.left = left + "px";
            menu.style.top = Math.max(8, top) + "px";
            menu.style.visibility = "visible";
        }

        function openMenu(button) {
            if (activeButton === button && !menu.hidden) {
                closeMenu(false);
                return;
            }

            closeMenu(false);
            activeButton = button;
            button.setAttribute("aria-expanded", "true");

            menu.querySelectorAll("[data-record-action]").forEach(function (item) {
                const action = item.getAttribute("data-record-action");
                const url = button.getAttribute("data-url-" + action);
                item.hidden = !url;
                if (url) {
                    item.href = url;
                }
            });

            menu.hidden = false;
            menu.classList.add("is-open");
            positionMenu();
            const firstItem = menu.querySelector('[role="menuitem"]:not([hidden])');
            if (firstItem) {
                firstItem.focus();
            }
        }

        actionButtons.forEach(function (button) {
            button.addEventListener("click", function () {
                openMenu(button);
            });
        });

        menu.addEventListener("click", function (event) {
            if (event.target.closest("[data-record-action]")) {
                closeMenu(false);
            }
        });

        menu.addEventListener("keydown", function (event) {
            const items = Array.from(menu.querySelectorAll('[role="menuitem"]:not([hidden])'));
            const currentIndex = items.indexOf(document.activeElement);
            let nextIndex = currentIndex;

            if (event.key === "ArrowDown") {
                nextIndex = (currentIndex + 1) % items.length;
            } else if (event.key === "ArrowUp") {
                nextIndex = (currentIndex - 1 + items.length) % items.length;
            } else if (event.key === "Home") {
                nextIndex = 0;
            } else if (event.key === "End") {
                nextIndex = items.length - 1;
            } else {
                return;
            }

            event.preventDefault();
            items[nextIndex].focus();
        });

        document.addEventListener("click", function (event) {
            if (
                !menu.hidden
                && !menu.contains(event.target)
                && !event.target.closest(".record-actions-trigger")
            ) {
                closeMenu(false);
            }
        });

        document.addEventListener("keydown", function (event) {
            if (event.key === "Escape" && !menu.hidden) {
                event.preventDefault();
                closeMenu(true);
            }
        });

        document.addEventListener("scroll", function () {
            positionMenu();
        }, true);

        window.addEventListener("resize", function () {
            positionMenu();
        });
    }

    const addPaymentDialog = document.getElementById("payment-add-dialog");
    if (addPaymentDialog) {
        document.querySelectorAll("[data-payment-add-trigger]").forEach(function (button) {
            button.addEventListener("click", function () {
                if (!addPaymentDialog.open) {
                    addPaymentDialog.showModal();
                }
            });
        });
    }

    const dialogs = document.querySelectorAll(".record-dialog");
    dialogs.forEach(function (dialog) {
        function clearDialogUrl() {
            const url = new URL(window.location.href);
            const action = url.searchParams.get("action");

            if (["add", "view", "edit", "delete", "approve", "reject", "verify", "cancel", "review", "status"].includes(action)) {
                url.searchParams.delete("action");
                url.searchParams.delete("id");
                url.searchParams.delete("other_id");
                window.history.replaceState(null, "", url.pathname + url.search + url.hash);
            }
        }

        dialog.addEventListener("click", function (event) {
            if (event.target === dialog) {
                dialog.close();
            }
        });

        dialog.addEventListener("keydown", function (event) {
            if (event.key === "Escape") {
                event.preventDefault();
                dialog.close();
            }
        });

        dialog.addEventListener("close", clearDialogUrl);

        dialog.querySelectorAll("[data-record-dialog-close]").forEach(function (button) {
            button.addEventListener("click", function () {
                dialog.close();
            });
        });

        if (dialog.dataset.openOnLoad !== "false") {
            dialog.showModal();
        }
    });
}

function initializeIdentityReviewForm() {
    document.querySelectorAll("[data-identity-review-confirm]").forEach(function (checkbox) {
        const form = checkbox.closest("form");
        const outcome = form ? form.querySelector("[data-identity-review-outcome]") : null;
        const submit = form ? form.querySelector("[data-identity-review-submit]") : null;
        if (!outcome || !submit) {
            return;
        }

        function updateControls() {
            outcome.disabled = !checkbox.checked;
            submit.disabled = !checkbox.checked;
        }

        checkbox.addEventListener("change", updateControls);
        updateControls();
    });
}

function initializeRoomCapacitySelector() {
    document.querySelectorAll("[data-capacity-selector]").forEach(function (selector) {
        const input = selector.querySelector('input[name="capacity"]');
        const decrement = selector.querySelector("[data-capacity-decrement]");
        const increment = selector.querySelector("[data-capacity-increment]");
        if (!input || !decrement || !increment) {
            return;
        }

        const minimum = Number(input.min) || 1;
        const maximum = Number(input.max) || Number.MAX_SAFE_INTEGER;

        function setCapacity(value) {
            const capacity = Math.min(maximum, Math.max(minimum, Math.trunc(value)));
            input.value = String(capacity);
            decrement.disabled = capacity <= minimum;
            increment.disabled = capacity >= maximum;
        }

        decrement.addEventListener("click", function () {
            setCapacity((Number(input.value) || minimum) - 1);
        });

        increment.addEventListener("click", function () {
            setCapacity((Number(input.value) || minimum) + 1);
        });

        input.addEventListener("input", function () {
            if (input.value !== "" && Number.isFinite(Number(input.value))) {
                setCapacity(Number(input.value));
            } else {
                decrement.disabled = true;
                increment.disabled = false;
            }
        });

        input.addEventListener("change", function () {
            setCapacity(Number(input.value) || minimum);
        });

        const form = input.closest("form");
        if (form) {
            form.addEventListener("submit", function () {
                setCapacity(Number(input.value) || minimum);
            });
        }

        setCapacity(Number(input.value) || minimum);
    });
}

function initializeSettingsConfirmations() {
    const settingsPage = document.querySelector("[data-confirm-settings-save]");
    if (!settingsPage || settingsPage.dataset.confirmSettingsSave !== "true") {
        return;
    }

    settingsPage.querySelectorAll("[data-settings-form]").forEach(function (form) {
        form.addEventListener("submit", function (event) {
            if (!window.confirm("Save these Settings changes?")) {
                event.preventDefault();
            }
        });
    });
}

function initializePaymentRentPreview() {
    const studentSelect = document.getElementById("payment-student");
    const billingMonth = document.getElementById("payment-billing-month");
    const monthlyBalance = document.getElementById("payment-monthly-balance");
    const amountInput = document.getElementById("payment-amount");

    if (!studentSelect || !billingMonth || !monthlyBalance || !amountInput) {
        return;
    }

    let requestId = 0;

    amountInput.addEventListener("input", function () {
        const sanitized = amountInput.value.replace(/[^\d.]/g, "");
        const decimalPosition = sanitized.indexOf(".");
        const numericAmount = decimalPosition === -1
            ? sanitized
            : sanitized.slice(0, decimalPosition + 1)
                + sanitized.slice(decimalPosition + 1).replace(/\./g, "");

        if (amountInput.value !== numericAmount) {
            amountInput.value = numericAmount;
        }
    });

    function formatCurrency(amount) {
        return "₱" + Number(amount).toLocaleString(undefined, {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }

    async function updatePreview() {
        const currentRequestId = ++requestId;
        const studentId = studentSelect.value;
        const month = billingMonth.value;

        monthlyBalance.textContent = "";
        if (!studentId || !month) {
            amountInput.max = "99999999.99";
            return;
        }

        const url = new URL(window.location.href);
        url.search = "";
        url.searchParams.set("action", "month_summary");
        url.searchParams.set("student_id", studentId);
        url.searchParams.set("billing_month", month);

        try {
            const response = await fetch(url.toString(), {
                headers: { Accept: "application/json" },
                cache: "no-store"
            });
            const summary = await response.json();
            if (!response.ok) {
                throw new Error(summary.error || "The monthly balance could not be loaded.");
            }
            if (currentRequestId !== requestId) {
                return;
            }
            if (summary.monthly_rent === null) {
                monthlyBalance.textContent = "A valid room assignment is required to record a payment.";
                amountInput.max = "0";
                return;
            }

            monthlyBalance.textContent = "Verified paid: "
                + formatCurrency(summary.total_paid)
                + " · Remaining: "
                + formatCurrency(summary.remaining_balance);
            const maximum = Math.min(
                Number(summary.remaining_balance),
                Number(summary.available_for_new_payment)
            );
            amountInput.max = Math.max(0, maximum).toFixed(2);
            if (maximum < Number(summary.remaining_balance)) {
                monthlyBalance.textContent += " · Pending payments reserve part of this balance.";
            }
        } catch (error) {
            if (currentRequestId !== requestId) {
                return;
            }
            console.error(error);
            monthlyBalance.textContent = "Refresh the page and try again.";
            amountInput.max = "0";
        }
    }

    studentSelect.addEventListener("change", updatePreview);
    billingMonth.addEventListener("change", updatePreview);
}

function initializeStudentPaymentPreview() {
    const form = document.getElementById("student-payment-form");
    const billingMonth = document.getElementById("student-payment-billing-month");
    const monthlyRent = document.getElementById("student-payment-monthly-rent");
    const amountInput = document.getElementById("student-payment-amount");
    const availability = document.getElementById("student-payment-availability");
    const submitButton = form ? form.querySelector('button[type="submit"]') : null;
    const billingMonthDisplay = document.getElementById("student-billing-month-display");
    const rentDisplay = document.getElementById("student-monthly-rent-display");
    const paidDisplay = document.getElementById("student-total-paid-display");
    const balanceDisplay = document.getElementById("student-balance-display");
    const statusDisplay = document.getElementById("student-payment-status-display");

    if (
        !form || !billingMonth || !monthlyRent || !amountInput || !availability
        || !submitButton || !billingMonthDisplay || !rentDisplay
        || !paidDisplay || !balanceDisplay || !statusDisplay
    ) {
        return;
    }

    let requestId = 0;

    function formatCurrency(amount) {
        return "₱" + Number(amount).toLocaleString(undefined, {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }

    async function updatePreview() {
        const currentRequestId = ++requestId;
        const month = billingMonth.value;
        if (!month) {
            submitButton.disabled = true;
            return;
        }

        const url = new URL(window.location.href);
        url.search = "";
        url.searchParams.set("action", "monthly_summary");
        url.searchParams.set("billing_month", month);

        try {
            const response = await fetch(url.toString(), {
                headers: { Accept: "application/json" },
                cache: "no-store"
            });
            const summary = await response.json();
            if (!response.ok) {
                throw new Error(summary.error || "The monthly balance could not be loaded.");
            }
            if (currentRequestId !== requestId) {
                return;
            }

            const available = summary.available_for_new_payment === null
                ? 0
                : Math.max(0, Number(summary.available_for_new_payment));
            const rent = summary.monthly_rent === null
                ? "No assigned room rent"
                : formatCurrency(summary.monthly_rent);
            monthlyRent.value = rent;
            billingMonthDisplay.textContent = month;
            rentDisplay.textContent = summary.monthly_rent === null
                ? "—"
                : formatCurrency(summary.monthly_rent);
            paidDisplay.textContent = formatCurrency(summary.total_paid);
            balanceDisplay.textContent = summary.remaining_balance === null
                ? "—"
                : formatCurrency(summary.remaining_balance);
            statusDisplay.textContent = summary.payment_status;
            statusDisplay.className = "payment-status";
            if (summary.payment_status === "Fully Paid") {
                statusDisplay.classList.add("paid");
            } else if (summary.payment_status === "Partially Paid") {
                statusDisplay.classList.add("pending");
            } else if (summary.payment_status === "Unpaid") {
                statusDisplay.classList.add("overdue");
            }

            amountInput.max = available.toFixed(2);
            submitButton.disabled = available <= 0 || summary.monthly_rent === null;
            availability.textContent = "Available to submit after pending submissions: "
                + formatCurrency(available)
                + ". Pending and rejected payments do not reduce your official balance.";
        } catch (error) {
            if (currentRequestId !== requestId) {
                return;
            }
            console.error(error);
            monthlyRent.value = "Could not load rent";
            availability.textContent = "The monthly balance could not be loaded. Refresh and try again.";
            amountInput.max = "0.00";
            submitButton.disabled = true;
        }
    }

    billingMonth.addEventListener("change", updatePreview);
}

function initialize() {
    initializeMenu();
    initializeRecordActions();
    initializeIdentityReviewForm();
    initializeRoomCapacitySelector();
    initializeSettingsConfirmations();
    initializePaymentRentPreview();
    initializeStudentPaymentPreview();
}

if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", initialize, { once: true });
} else {
    initialize();
}
