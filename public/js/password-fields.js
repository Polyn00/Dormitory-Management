(() => {
    const utf8 = new TextEncoder();
    for (const field of document.querySelectorAll('[data-password-field]')) {
        const input = field.querySelector('input');
        const toggle = field.querySelector('[data-password-visibility]');
        const error = field.querySelector('.password-field-error');
        const match = input.dataset.passwordMatch ? document.getElementById(input.dataset.passwordMatch) : null;

        function setVisible(visible) {
            input.type = visible ? 'text' : 'password';
            toggle.setAttribute('aria-pressed', String(visible));
        }

        function setError(message) {
            input.setCustomValidity(message);
            if (message) input.setAttribute('aria-invalid', 'true');
            else input.removeAttribute('aria-invalid');
            if (error.textContent !== message) error.textContent = message;
        }

        function validate(showRequired = false) {
            const size = utf8.encode(input.value).length;
            let message = '';
            if (!input.value) {
                if (showRequired) message = match ? 'Confirm the password.' : 'Enter your password.';
            } else if (input.minLength > 0 && input.value.length < input.minLength) {
                message = 'Use at least 12 characters.';
            } else if (input.maxLength > 0 && size > input.maxLength) {
                message = 'Use no more than 72 bytes.';
            } else if (match && match.value !== input.value) {
                message = 'Passwords do not match.';
            }
            setError(message);
        }

        toggle.hidden = false;
        toggle.addEventListener('click', () => setVisible(input.type === 'password'));
        input.addEventListener('input', () => validate());
        input.addEventListener('invalid', () => validate(true));
        match?.addEventListener('input', () => { if (input.value) validate(); });
        input.form?.addEventListener('reset', () => {
            setVisible(false);
            setError('');
        });
        field.closest('dialog')?.addEventListener('close', () => setVisible(false));
    }
})();
