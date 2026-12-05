const paymentMethods = document.querySelectorAll("[data-payment-method]");
const selectedMethodInput = document.querySelector("[data-payment-method-input]");

function showPaymentMethod(method) {
    for (const link of paymentMethods) {
        const selected = link.dataset.paymentMethod === method;
        if (selected) {
            link.setAttribute("aria-current", "true");
        } else {
            link.removeAttribute("aria-current");
        }
        document.getElementById(link.getAttribute("aria-controls")).hidden = !selected;
    }
    selectedMethodInput.value = method;
}

for (const link of paymentMethods) {
    link.addEventListener("click", (event) => {
        if (event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        showPaymentMethod(link.dataset.paymentMethod);
        history.replaceState(history.state, "", link.href);
    });
}

const copyButton = document.querySelector("[data-gcash-copy]");
copyButton.addEventListener("click", async () => {
    const number = document.querySelector("[data-gcash-number]");
    const status = document.querySelector("[data-copy-status]");
    try {
        await navigator.clipboard.writeText(number.textContent.trim());
        status.textContent = "Account number copied.";
    } catch {
        const range = document.createRange();
        range.selectNodeContents(number);
        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
        status.textContent = "Account number selected. Use your device’s copy command.";
    }
});

const receiptInput = document.getElementById("payment-receipt");
const feedback = document.getElementById("receipt-feedback");
const preview = document.querySelector("[data-receipt-preview]");
const previewImage = document.querySelector("[data-receipt-image]");
const previewName = document.querySelector("[data-receipt-name]");
let previewUrl;

function clearReceiptPreview() {
    if (previewUrl) URL.revokeObjectURL(previewUrl);
    previewUrl = undefined;
    previewImage.removeAttribute("src");
    previewName.textContent = "";
    preview.hidden = true;
    feedback.textContent = "";
    receiptInput.removeAttribute("aria-invalid");
}

function rejectReceipt(message) {
    clearReceiptPreview();
    receiptInput.value = "";
    receiptInput.setAttribute("aria-invalid", "true");
    feedback.textContent = message;
}

receiptInput.addEventListener("change", () => {
    clearReceiptPreview();
    const [file] = receiptInput.files;
    if (!file) return;
    if (!["image/jpeg", "image/png", "image/webp"].includes(file.type)) {
        rejectReceipt("Choose a JPG, PNG or WebP image.");
        return;
    }
    if (file.size === 0 || file.size > Number(receiptInput.dataset.maxBytes)) {
        rejectReceipt("Choose a nonempty image up to 2 MB.");
        return;
    }
    const url = URL.createObjectURL(file);
    previewUrl = url;
    previewImage.src = url;
    previewImage.decode().then(() => {
        if (previewUrl !== url) return;
        previewName.textContent = file.name;
        preview.hidden = false;
        feedback.textContent = "Receipt attached.";
    }).catch(() => {
        if (previewUrl === url) rejectReceipt("This image could not be opened. Choose a different receipt.");
    });
});

document.querySelector("[data-receipt-remove]").addEventListener("click", () => {
    receiptInput.value = "";
    clearReceiptPreview();
    feedback.textContent = "Receipt removed.";
    receiptInput.focus();
});

const detailDialog = document.getElementById("student-payment-details-dialog");
const receiptLink = detailDialog.querySelector("[data-payment-receipt]");
document.querySelectorAll("[data-payment-details]").forEach((button) => {
    button.addEventListener("click", () => {
        const details = JSON.parse(button.dataset.paymentDetails);
        for (const [key, value] of Object.entries(details)) {
            const field = document.getElementById("payment-detail-" + key);
            if (field) field.textContent = value;
        }
        receiptLink.hidden = !details.receipt;
        if (details.receipt) receiptLink.href = "payment_image.php?kind=receipt&id=" + details.id;
        else receiptLink.removeAttribute("href");
        if (!detailDialog.open) detailDialog.showModal();
    });
});
