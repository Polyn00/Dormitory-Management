
// Revalidate access before showing a portal page restored from browser history.
window.addEventListener("pagehide", function (event) {
    if (event.persisted) document.documentElement.hidden = true;
});
window.addEventListener("pageshow", function (event) {
    if (event.persisted) window.location.reload();
});

function openDormEaseDialog(dialog) {
    if (!(dialog instanceof HTMLDialogElement)) {
        return;
    }

    document.querySelectorAll("dialog[open]").forEach(function (openDialog) {
        if (openDialog !== dialog) {
            openDialog.close();
        }
    });

    if (!dialog.open) {
        dialog.showModal();
    }
}

function initializeMenu() {
    const hamburgerBtn = document.getElementById("hamburgerBtn");
    const slideMenu = document.getElementById("slideMenu");
    const storageKey = "dormEase.sidebarOpen";

    if (hamburgerBtn && slideMenu) {
        const isStudentMenu = slideMenu.classList.contains("student-sidebar");
        const mobileStudentMenu = isStudentMenu ? window.matchMedia("(max-width: 650px)") : null;
        function updateMenu(isOpen) {
            slideMenu.classList.toggle("open", isOpen);
            slideMenu.setAttribute("aria-hidden", String(!isOpen));
            hamburgerBtn.setAttribute("aria-expanded", String(isOpen));
            hamburgerBtn.setAttribute("aria-label", isOpen ? "Close menu" : "Open menu");
        }

        function restoreMenu() {
            const savedMenuState = sessionStorage.getItem(storageKey);
            updateMenu(!mobileStudentMenu?.matches
                && (savedMenuState === null ? isStudentMenu : savedMenuState === "true"));
        }
        restoreMenu();
        mobileStudentMenu?.addEventListener("change", restoreMenu);

        hamburgerBtn.addEventListener("click", function () {
            const isOpen = hamburgerBtn.getAttribute("aria-expanded") !== "true";
            if (!mobileStudentMenu?.matches) sessionStorage.setItem(storageKey, String(isOpen));
            updateMenu(isOpen);
        });
    }
}

function initializeRecordActions() {
    const menu = document.getElementById("record-action-menu");
    const actionButtons = document.querySelectorAll(".record-actions-trigger");

    if (menu) {
        if (menu.parentElement !== document.body) document.body.appendChild(menu);
        let activeButton = null;

        function closeMenu(returnFocus) {
            menu.hidden = true;
            menu.style.removeProperty("left");
            menu.style.removeProperty("top");
            menu.style.removeProperty("visibility");

            if (activeButton) {
                activeButton.setAttribute("aria-expanded", "false");
                if (returnFocus) {
                    activeButton.focus({ preventScroll: true });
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
            menu.querySelectorAll(".record-action-group").forEach(function (group) {
                group.hidden = !group.querySelector('[role="menuitem"]:not([hidden])');
            });

            menu.hidden = false;
            positionMenu();
            const firstItem = menu.querySelector('[role="menuitem"]:not([hidden])');
            if (firstItem) {
                firstItem.focus({ preventScroll: true });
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
                openDormEaseDialog(addPaymentDialog);
            });
        });
    }

    const dialogs = document.querySelectorAll(".record-dialog");
    dialogs.forEach(function (dialog) {
        document.querySelectorAll("[data-dialog-trigger]").forEach(function (trigger) {
            if (trigger.dataset.dialogTrigger !== dialog.id) {
                return;
            }
            trigger.addEventListener("click", function () {
                openDormEaseDialog(dialog);
            });
        });

        function clearDialogUrl() {
            const url = new URL(window.location.href);
            const action = url.searchParams.get("action");

            if (["add", "add-student", "view", "edit", "delete", "approve", "reject", "verify", "cancel", "review", "status", "create-account", "account-status", "reset-password", "confirm-room-assignment", "update-residency", "update-rental-agreement"].includes(action)) {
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

        if (dialog.dataset.openOnLoad === "true") {
            openDormEaseDialog(dialog);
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

function initializeStudentOccupancyRent() {
    const occupancy = document.getElementById("student-occupancy-type");
    const room = document.getElementById("student-room-assignment");
    const preview = document.getElementById("student-rent-preview");
    if (!occupancy || !room || !preview) {
        return;
    }

    function updateStudentRooms() {
        const selected = room.options[room.selectedIndex];
        const sharedOption = occupancy.querySelector('option[value="Shared Room"]');
        sharedOption.disabled = Number(selected?.dataset.roomCapacity) === 1;
        if (sharedOption.disabled && sharedOption.selected) occupancy.value = "";
        const privateRoom = occupancy.value === "Private Room";
        const sharedRoom = occupancy.value === "Shared Room";
        Array.from(room.options).forEach(function (option) {
            if (!option.value) return;
            const freeBeds = Number(option.dataset.availableBeds);
            const capacity = Number(option.dataset.roomCapacity);
            const eligible = option.dataset.status === "Available"
                && (!privateRoom || freeBeds >= capacity)
                && (!sharedRoom || (capacity > 1 && freeBeds >= 1));
            option.disabled = !eligible;
        });
        if (!selected || !selected.value || selected.disabled || !(privateRoom || sharedRoom)) {
            preview.textContent = "Select occupancy type and an eligible room to calculate monthly rent.";
            return;
        }
        const fullRent = Number(selected.dataset.rent);
        preview.textContent = "Full room rate: PHP " + fullRent.toFixed(2)
            + " · Student monthly rent: PHP " + (privateRoom ? fullRent : fullRent / 2).toFixed(2);
    }
    occupancy.addEventListener("change", updateStudentRooms);
    room.addEventListener("change", updateStudentRooms);
    updateStudentRooms();
}

function initializeSettingsPasswordDialog() {
    const dialog = document.getElementById("admin-password-dialog");
    if (!dialog) {
        return;
    }

    const passwordForm = dialog.querySelector("[data-settings-password-form]");
    if (dialog.closest("[data-settings-page]")?.dataset.confirmPasswordSave === "true") {
        passwordForm?.addEventListener("submit", function (event) {
            if (!window.confirm("Save your new administrator password?")) event.preventDefault();
        });
    }

    dialog.addEventListener("close", function () {
        passwordForm?.reset();
    });
}

function initializeSettingsTabs() {
    const settings = document.querySelector("[data-settings-page]");
    if (!settings) return;
    const navigation = settings.querySelector(".settings-navigation");
    const save = settings.querySelector("[data-settings-save]");
    const confirmation = settings.querySelector("[data-settings-confirm]");
    const tabList = settings.querySelector(".settings-tabs");
    const tabs = tabList ? Array.from(tabList.querySelectorAll("[data-settings-tab]")) : [];
    if (!tabList || tabs.length === 0) {
        return;
    }

    const panels = tabs.map(function (tab) {
        return document.getElementById(tab.dataset.settingsTab);
    });
    if (panels.some(function (panel) { return !panel; })) {
        return;
    }

    const baselines = JSON.parse(settings.dataset.settingsBaselines);
    const forms = new Map(panels.map(panel => [panel, panel.querySelector("[data-settings-form]")]));
    let activePanel;
    let pendingForm;
    let confirmedForm;
    let leaving = false;

    function hasChanges(panel) {
        const form = forms.get(panel);
        return !!form && (Object.entries(baselines[panel.id]).some(([name, value]) => {
            const field = form.elements.namedItem(name);
            return field.value !== String(value ?? "") || field.validity.badInput;
        }) || Array.from(form.querySelectorAll('input[type="file"], input[type="checkbox"]')).some(input =>
            input.type === "file" ? input.files.length > 0 : input.checked !== input.defaultChecked));
    }

    function updateSave() {
        const form = forms.get(activePanel);
        save.disabled = leaving || !form || form.hidden || !hasChanges(activePanel);
    }

    for (const panel of panels) {
        const form = forms.get(panel);
        if (!form) continue;
        const edit = panel.querySelector("[data-settings-edit]");
        edit?.addEventListener("click", function (event) {
            if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            edit.hidden = true;
            panel.querySelector(".settings-readonly").hidden = true;
            form.hidden = false;
            form.querySelector("input:not([type=hidden])").focus();
            updateSave();
        });
        form.addEventListener("input", updateSave);
        form.addEventListener("change", updateSave);
        form.addEventListener("submit", function (event) {
            if (confirmedForm === form) {
                leaving = true;
                updateSave();
                return;
            }
            event.preventDefault();
            if (activePanel !== panel || !hasChanges(panel)) return;

            const otherDrafts = panels.filter(other => other !== panel && hasChanges(other));
            const label = tabs[panels.indexOf(panel)].textContent;
            confirmation.querySelector("[data-settings-confirm-message]").textContent = otherDrafts.length
                ? "Save " + label + "? Unsaved changes in " + otherDrafts.map(other => tabs[panels.indexOf(other)].textContent).join(", ") + " will be discarded when this page reloads."
                : "Save the changes in " + label + "?";
            pendingForm = form;
            confirmation.returnValue = "";
            confirmation.showModal();
        });
    }

    save.addEventListener("click", () => forms.get(activePanel)?.requestSubmit());
    confirmation.addEventListener("close", function () {
        if (confirmation.returnValue === "save" && pendingForm) {
            confirmedForm = pendingForm;
            pendingForm.requestSubmit();
            confirmedForm = null;
        }
        pendingForm = null;
        if (!save.disabled) save.focus();
    });
    window.addEventListener("beforeunload", function (event) {
        if (!leaving && panels.some(hasChanges)) {
            event.preventDefault();
            event.returnValue = "";
        }
    });
    window.addEventListener("pageshow", function () {
        leaving = false;
        updateSave();
    });

    function selectTab(selectedTab, updateHash) {
        const selectedPanel = document.getElementById(selectedTab.dataset.settingsTab);
        if (!selectedPanel) {
            return;
        }

        tabs.forEach(function (tab) {
            const isSelected = tab === selectedTab;
            tab.setAttribute("aria-selected", String(isSelected));
            tab.tabIndex = isSelected ? 0 : -1;
            document.getElementById(tab.dataset.settingsTab).hidden = !isSelected;
        });

        activePanel = selectedPanel;
        updateSave();

        if (updateHash) {
            window.history.replaceState(null, "", window.location.pathname + window.location.search + "#" + selectedPanel.id);
        }
    }

    function selectTabFromHash() {
        const hashTarget = window.location.hash.slice(1);
        const target = hashTarget ? document.getElementById(hashTarget) : null;
        const panel = target ? target.closest(".settings-section") : null;
        const tab = tabs.find(function (item) {
            return item.dataset.settingsTab === (panel ? panel.id : settings.dataset.settingsActive);
        });

        selectTab(tab || tabs[0], false);
    }

    tabs.forEach(function (tab) {
        const panel = document.getElementById(tab.dataset.settingsTab);
        tab.addEventListener("click", function () {
            selectTab(tab, true);
        });
        panel.setAttribute("role", "tabpanel");
        panel.setAttribute("aria-labelledby", tab.id);
        panel.tabIndex = 0;
    });

    tabList.addEventListener("keydown", function (event) {
        const currentIndex = tabs.indexOf(document.activeElement);
        if (currentIndex === -1) {
            return;
        }

        let nextIndex = currentIndex;
        if (event.key === "ArrowRight" || event.key === "ArrowDown") {
            nextIndex = (currentIndex + 1) % tabs.length;
        } else if (event.key === "ArrowLeft" || event.key === "ArrowUp") {
            nextIndex = (currentIndex - 1 + tabs.length) % tabs.length;
        } else if (event.key === "Home") {
            nextIndex = 0;
        } else if (event.key === "End") {
            nextIndex = tabs.length - 1;
        } else {
            return;
        }

        event.preventDefault();
        tabs[nextIndex].focus();
        selectTab(tabs[nextIndex], true);
    });

    window.addEventListener("hashchange", selectTabFromHash);
    navigation.hidden = false;
    selectTabFromHash();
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
            if (summary.billing_issue || summary.monthly_rent === null) {
                monthlyBalance.textContent = summary.billing_issue || "A confirmed rental agreement is required to record a payment.";
                amountInput.max = "0";
                return;
            }

            monthlyBalance.textContent = (summary.is_prorated ? "Prorated first-month rent: " : "Monthly rent: ")
                + formatCurrency(summary.monthly_rent)
                + (summary.billing_due_date ? " · Due: " + summary.billing_due_date : "")
                + " · Verified paid: "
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

function initializeGcashReference() {
    const method = document.getElementById("payment-method");
    const field = document.getElementById("payment-reference-field");
    const input = document.getElementById("payment-reference-number");
    if (!method || !field || !input) return;
    function update() {
        const required = method.value === "GCash";
        field.hidden = !required;
        input.required = required;
    }
    method.addEventListener("change", update);
    update();
}

function initializeStudentRecordTabs() {
    const tabs = Array.from(document.querySelectorAll("[data-student-tab]"));
    if (!tabs.length) return;
    function activate(tab, focus) {
        tabs.forEach(function (item) {
            const selected = item === tab;
            item.setAttribute("aria-selected", String(selected));
            item.tabIndex = selected ? 0 : -1;
            const panel = document.getElementById(item.dataset.studentTab);
            if (panel) panel.hidden = !selected;
        });
        if (focus) tab.focus();
    }
    tabs.forEach(function (tab) {
        tab.addEventListener("click", function () { activate(tab, false); });
        tab.addEventListener("keydown", function (event) {
            const index = tabs.indexOf(tab);
            let next = index;
            if (event.key === "ArrowRight") next = (index + 1) % tabs.length;
            else if (event.key === "ArrowLeft") next = (index + tabs.length - 1) % tabs.length;
            else if (event.key === "Home") next = 0;
            else if (event.key === "End") next = tabs.length - 1;
            else return;
            event.preventDefault();
            activate(tabs[next], true);
        });
    });
}

function initializeStudentAgreementPreviews() {
    const room = document.getElementById("confirm-room-id");
    const occupancy = document.getElementById("confirm-occupancy-type");
    const rent = document.getElementById("confirm-rent-preview");
    const checkIn = document.querySelector('[name="check_in_date"]');
    const checkOut = document.querySelector('[name="check_out_date"]');
    const retained = document.getElementById("confirm-retained-booking");
    const cancelWrap = document.getElementById("confirm-cancel-overlap-wrap");
    function calculate() {
        if (rent && room && occupancy) {
            const option = room.options[room.selectedIndex];
            const sharedOption = occupancy.querySelector('option[value="Shared Room"]');
            sharedOption.disabled = Number(option?.dataset.roomCapacity) === 1;
            if (sharedOption.disabled && sharedOption.selected) occupancy.value = "";
            const rate = Number(option && option.dataset.monthlyRent);
            if (rate > 0 && occupancy.value) {
                const amount = occupancy.value === "Private Room" ? rate : rate / 2;
                rent.textContent = "₱" + amount.toLocaleString("en-PH", {minimumFractionDigits: 2, maximumFractionDigits: 2}) + " / month";
            } else rent.textContent = "Select room and occupancy";
        }
        if (cancelWrap && retained && checkIn && checkOut) {
            const start = checkIn.value;
            const end = checkOut.value || "9999-12-31";
            const overlap = Array.from(retained.options).some(function (option) {
                if (!option.value || option.value === retained.value || !option.dataset.checkIn) return false;
                return start && start <= (option.dataset.checkOut || "9999-12-31") && option.dataset.checkIn <= end;
            });
            cancelWrap.hidden = !overlap;
            if (!overlap && cancelWrap.querySelector("input")) cancelWrap.querySelector("input").checked = false;
        }
    }
    [room, occupancy, checkIn, checkOut, retained].forEach(function (field) { if (field) field.addEventListener("change", calculate); });
    calculate();
    const rentalType = document.getElementById("rental-occupancy-type");
    const rentalPreview = document.getElementById("rental-rent-preview");
    if (rentalType && rentalPreview) {
        const rate = Number(rentalPreview.dataset.roomRate);
        function showRent() {
            const amount = rentalType.value === "Private Room" ? rate : rate / 2;
            rentalPreview.textContent = rate > 0 && rentalType.value ? "₱" + amount.toLocaleString("en-PH", {minimumFractionDigits: 2, maximumFractionDigits: 2}) + " / month" : "Room rate unavailable";
        }
        rentalType.addEventListener("change", showRent);
        showRent();
    }
    document.querySelectorAll(".student-workflow-form").forEach(function (form) {
        form.addEventListener("submit", function () {
            const button = form.querySelector('button[type="submit"]');
            if (button && form.checkValidity()) {
                button.disabled = true;
                button.dataset.originalLabel = button.textContent;
                button.textContent = "Saving…";
            }
        });
    });
}

function initialize() {
    initializeMenu();
    initializeRecordActions();
    initializeIdentityReviewForm();
    initializeStudentOccupancyRent();
    initializeSettingsPasswordDialog();
    initializeSettingsTabs();
    initializeStudentRecordTabs();
    initializeStudentAgreementPreviews();
    initializePaymentRentPreview();
    initializeStudentPaymentPreview();
    initializeGcashReference();
}

if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", initialize, { once: true });
} else {
    initialize();
}
