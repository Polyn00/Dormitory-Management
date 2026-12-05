(() => {
    const manila = 'Asia/Manila';
    const todayFormat = new Intl.DateTimeFormat('en-CA', { timeZone: manila, year: 'numeric', month: '2-digit', day: '2-digit' });
    const monthFormat = new Intl.DateTimeFormat('en', { timeZone: 'UTC', month: 'long' });
    const fullFormat = new Intl.DateTimeFormat('en', { timeZone: 'UTC', dateStyle: 'full' });
    const mondayFirst = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
    const iso = date => date.toISOString().slice(0, 10);
    const asDate = value => new Date(value + 'T12:00:00Z');
    const today = () => {
        const parts = Object.fromEntries(todayFormat.formatToParts(new Date()).map(({type, value}) => [type, value]));
        return [parts.year, parts.month, parts.day].join('-');
    };
    const nextDay = (value, days = 1) => {
        const date = asDate(value);
        date.setUTCDate(date.getUTCDate() + days);
        return iso(date);
    };
    const monthValue = (year, month) => String(year).padStart(4, '0') + '-' + String(month + 1).padStart(2, '0');
    const monthNumber = key => Number(key.slice(0, 4)) * 12 + Number(key.slice(5, 7)) - 1;
    const monthKey = number => monthValue(Math.floor(number / 12), number % 12);
    const minimumMonth = 12;
    const minimumBillingMonth = 1000 * 12;
    const maximumMonth = 9999 * 12 + 11;
    const isMonth = value => /^(?!0000)\d{4}-(0[1-9]|1[0-2])$/.test(value);
    const isDate = value => /^\d{4}-\d{2}-\d{2}$/.test(value) && isMonth(value.slice(0, 7))
        && Number.isFinite(asDate(value).getTime()) && iso(asDate(value)) === value;

    if (typeof HTMLDialogElement === 'undefined' || !HTMLDialogElement.prototype.showModal) return;

    const dialog = document.createElement('dialog');
    dialog.className = 'date-picker';
    dialog.setAttribute('aria-labelledby', 'shared-date-picker-title');
    dialog.innerHTML = `
        <header class="date-picker-header">
            <h2 id="shared-date-picker-title">Choose date</h2>
            <button type="button" data-close aria-label="Close calendar">×</button>
        </header>
        <div class="date-picker-navigation">
            <button type="button" data-prev aria-label="Previous month">‹</button>
            <select data-month aria-label="Month"></select>
            <input data-year type="number" step="1" aria-label="Year">
            <button type="button" data-next aria-label="Next month">›</button>
        </div>
        <p class="date-picker-period" aria-live="polite"></p>
        <div class="date-picker-weekdays" aria-hidden="true"></div>
        <div class="date-picker-values" role="group" aria-label="Calendar choices"></div>
        <footer class="date-picker-actions">
            <button type="button" data-today>Today</button>
            <button type="button" data-clear>Clear</button>
        </footer>
        <p class="date-picker-hint" aria-live="polite"></p>`;
    document.body.append(dialog);
    const monthSelect = dialog.querySelector('[data-month]');
    const yearInput = dialog.querySelector('[data-year]');
    const previous = dialog.querySelector('[data-prev]');
    const next = dialog.querySelector('[data-next]');
    const todayButton = dialog.querySelector('[data-today]');
    const clear = dialog.querySelector('[data-clear]');
    const choices = dialog.querySelector('.date-picker-values');
    const weekdays = dialog.querySelector('.date-picker-weekdays');
    mondayFirst.forEach(day => {
        const cell = document.createElement('span');
        cell.textContent = day;
        weekdays.append(cell);
    });
    const monthNames = Array.from({length: 12}, (_, month) => monthFormat.format(asDate(monthValue(2024, month) + '-01')));
    monthNames.forEach((label, index) => monthSelect.add(new Option(label, String(index))));

    let active;
    let cursor;
    let returnFocus;

    function allowed(value) {
        return active.validate(value) === '';
    }

    function limits() {
        const lower = active.input.min ? monthNumber(active.input.min) : (active.monthOnly ? minimumBillingMonth : minimumMonth);
        const upper = active.input.max ? monthNumber(active.input.max) : maximumMonth;
        return { lower, upper };
    }

    function write(value) {
        if (!allowed(value)) return;
        active.input.value = value;
        active.input.dispatchEvent(new Event('input', {bubbles: true}));
        active.input.dispatchEvent(new Event('change', {bubbles: true}));
        dialog.close();
    }

    function makeChoice(value, label, accessibleLabel) {
        const button = document.createElement('button');
        button.type = 'button';
        button.dataset.value = value;
        button.textContent = label;
        button.setAttribute('aria-label', accessibleLabel);
        button.disabled = !allowed(value);
        button.setAttribute('aria-pressed', String(value === active.input.value));
        if (value === today().slice(0, active.monthOnly ? 7 : 10)) button.setAttribute('aria-current', 'date');
        choices.append(button);
    }

    function render(focusValue = '') {
        const {lower, upper} = limits();
        const step = active.monthOnly ? 12 : 1;
        const year = Math.floor(cursor / 12);
        const month = cursor % 12;
        const todayValue = today().slice(0, active.monthOnly ? 7 : 10);
        dialog.classList.toggle('date-picker-months', active.monthOnly);
        dialog.querySelector('h2').textContent = active.monthOnly ? 'Choose billing month' : 'Choose date';
        dialog.querySelector('.date-picker-period').textContent = active.monthOnly ? String(year) : monthNames[month] + ' ' + year;
        dialog.querySelector('.date-picker-hint').textContent = active.validate(todayValue)
            || (lower > upper ? 'There are no dates in the permitted range.' : '');
        previous.disabled = active.monthOnly ? year - 1 < Math.floor(lower / 12) : cursor - step < lower;
        next.disabled = active.monthOnly ? year + 1 > Math.floor(upper / 12) : cursor + step > upper;
        previous.setAttribute('aria-label', active.monthOnly ? 'Previous year' : 'Previous month');
        next.setAttribute('aria-label', active.monthOnly ? 'Next year' : 'Next month');
        yearInput.value = year;
        yearInput.min = Math.floor(lower / 12);
        yearInput.max = Math.floor(upper / 12);
        monthSelect.hidden = active.monthOnly;
        monthSelect.value = month;
        Array.from(monthSelect.options).forEach((option, index) => {
            option.disabled = year * 12 + index < lower || year * 12 + index > upper;
        });
        weekdays.hidden = active.monthOnly;
        choices.replaceChildren();
        if (active.monthOnly) {
            monthNames.forEach((label, index) => makeChoice(monthValue(year, index), label.slice(0, 3), label + ' ' + year));
        } else {
            const first = asDate(monthKey(cursor) + '-01');
            const offset = (first.getUTCDay() + 6) % 7;
            for (let i = 0; i < offset; i++) choices.append(document.createElement('span'));
            for (let day = 1; first.getUTCMonth() === month; day++, first.setUTCDate(day)) {
                makeChoice(iso(first), String(day), fullFormat.format(first));
            }
        }
        todayButton.textContent = active.monthOnly ? 'This month' : 'Today';
        todayButton.disabled = !allowed(todayValue);
        clear.hidden = active.input.required;
        clear.disabled = !active.input.value;
        const buttons = Array.from(choices.querySelectorAll('button:not(:disabled)'));
        const focus = buttons.find(b => b.dataset.value === focusValue)
            || buttons.find(b => b.getAttribute('aria-pressed') === 'true')
            || buttons.find(b => b.hasAttribute('aria-current')) || buttons[0];
        buttons.forEach(b => { b.tabIndex = b === focus ? 0 : -1; });
        if (focusValue) (focus || yearInput).focus();
    }

    function navigate(target) {
        const {lower, upper} = limits();
        if (lower > upper) return;
        cursor = Math.max(lower, Math.min(upper, target));
        render();
    }

    previous.addEventListener('click', () => navigate(cursor - (active.monthOnly ? 12 : 1)));
    next.addEventListener('click', () => navigate(cursor + (active.monthOnly ? 12 : 1)));
    monthSelect.addEventListener('change', () => navigate(Math.floor(cursor / 12) * 12 + Number(monthSelect.value)));
    yearInput.addEventListener('change', () => {
        if (yearInput.value && Number.isInteger(yearInput.valueAsNumber)) {
            navigate(yearInput.valueAsNumber * 12 + cursor % 12);
        } else {
            yearInput.value = Math.floor(cursor / 12);
        }
    });
    yearInput.addEventListener('keydown', event => {
        if (event.key === 'Enter') {
            event.preventDefault();
            yearInput.dispatchEvent(new Event('change'));
        }
    });
    todayButton.addEventListener('click', () => write(today().slice(0, active.monthOnly ? 7 : 10)));
    clear.addEventListener('click', () => write(''));
    dialog.querySelector('[data-close]').addEventListener('click', () => dialog.close());
    choices.addEventListener('click', event => {
        if (event.target.dataset.value) write(event.target.dataset.value);
    });
    choices.addEventListener('keydown', event => {
        const value = event.target.dataset.value;
        if (!value) return;
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            write(value);
            return;
        }
        const steps = {ArrowLeft: -1, ArrowRight: 1, ArrowUp: active.monthOnly ? -3 : -7, ArrowDown: active.monthOnly ? 3 : 7};
        let target;
        if (Object.hasOwn(steps, event.key)) {
            target = active.monthOnly ? monthKey(monthNumber(value) + steps[event.key]) : nextDay(value, steps[event.key]);
        } else if (event.key === 'PageUp' || event.key === 'PageDown') {
            const delta = (event.key === 'PageUp' ? -1 : 1) * (event.shiftKey || active.monthOnly ? 12 : 1);
            const targetMonth = monthKey(Math.max(minimumMonth, Math.min(maximumMonth, monthNumber(value) + delta)));
            target = active.monthOnly ? targetMonth : targetMonth + '-01';
        } else if (event.key === 'Home' || event.key === 'End') {
            const first = active.monthOnly ? Math.floor(monthNumber(value) / 3) * 3 : (asDate(value).getUTCDay() + 6) % 7;
            const offset = event.key === 'Home' ? 0 : (active.monthOnly ? 2 : 6);
            target = active.monthOnly ? monthKey(first + offset) : nextDay(value, offset - first);
        } else {
            return;
        }
        event.preventDefault();
        if (!allowed(target)) return;
        cursor = monthNumber(target);
        render(target);
    });
    dialog.addEventListener('close', () => {
        if (!dialog.open) returnFocus?.focus();
    });

    for (const input of document.querySelectorAll('input[type="date"], input[type="month"]')) {
        if (input.readOnly) continue;
        const monthOnly = input.type === 'month';
        const form = input.form;
        const source = input.dataset.dateAfter && form?.elements.namedItem(input.dataset.dateAfter);
        const status = input.dataset.statusSource && document.getElementById(input.dataset.statusSource);
        const baseMin = input.min || (monthOnly ? '1000-01' : '');
        const baseMax = input.max;
        const note = input.dataset.scheduledDate && document.getElementById(input.getAttribute('aria-describedby')?.split(' ')[0]);
        const format = monthOnly ? 'YYYY-MM' : 'YYYY-MM-DD';

        const group = document.createElement('span');
        group.className = 'date-input-group';
        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'date-input-toggle';
        const label = input.labels?.[0]?.textContent.trim().replace(/\s+/g, ' ');
        toggle.setAttribute('aria-label', label ? 'Open calendar for ' + label : (monthOnly ? 'Open month picker' : 'Open calendar'));
        toggle.setAttribute('aria-haspopup', 'dialog');
        toggle.innerHTML = '<svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/></svg>';
        input.before(group);
        group.append(input, toggle);
        input.type = 'text';
        input.placeholder = format;
        input.setAttribute('aria-description', 'Enter ' + format + ' or press Alt+Down to open the calendar.');
        input.autocomplete = 'off';
        input.maxLength = format.length;
        input.spellcheck = false;
        input.classList.add('date-input');

        function validate(value) {
            if (!value) return input.required ? 'Choose or enter a date.' : '';
            if (!(monthOnly ? isMonth(value) : isDate(value))) return 'Enter a valid value in ' + format + ' format.';
            if (input.min && input.max && input.min > input.max) return 'There are no dates in the permitted range.';
            if (input.min && value < input.min) return 'Choose a date on or after ' + input.min + '.';
            if (input.max && value > input.max) return 'Choose a date on or before ' + input.max + '.';
            if (input.dataset.scheduleToday && value < today() && value !== input.dataset.originalSchedule) {
                return 'Schedule a new move-in for today or later.';
            }
            return '';
        }

        function sync() {
            const current = today();
            const currentMin = input.dataset.relativeMin === undefined ? baseMin : nextDay(current, Number(input.dataset.relativeMin));
            const currentMax = input.dataset.relativeMax === undefined ? baseMax : nextDay(current, Number(input.dataset.relativeMax));
            input.min = source && isDate(source.value) ? [currentMin, nextDay(source.value)].sort().pop() : currentMin;
            input.max = input.dataset.latestStayDate
                ? [currentMax, input.dataset.latestStayDate].filter(Boolean).sort()[0] : currentMax;
            if (status && input.dataset.dateStatus) {
                const visible = input.dataset.dateStatus.split('|').includes(status.value);
                input.closest('label').hidden = !visible;
                input.disabled = !visible;
            }
            if (status && input.dataset.residencyDate !== undefined) {
                const scheduled = status.value === 'Pending Move-in';
                input.min = scheduled ? current : (status.value === 'Moved Out'
                    ? [baseMin, input.dataset.moveIn || ''].sort().pop() : baseMin);
                input.max = scheduled ? '' : current;
                input.closest('label').querySelector('span').textContent = scheduled
                    ? 'Scheduled move-in date' : (status.value === 'Moved Out' ? 'Actual move-out date' : 'Actual move-in date');
            }
            if (note && (!input.min || !input.max || input.min <= input.max)) {
                note.hidden = !input.value || input.value === input.dataset.scheduledDate;
            }
            input.setCustomValidity(validate(input.value));
            toggle.disabled = input.disabled;
        }

        toggle.addEventListener('click', () => {
            sync();
            active = {input, monthOnly, validate};
            returnFocus = toggle;
            const initial = (monthOnly ? isMonth(input.value) : isDate(input.value)) ? input.value : today();
            const {lower, upper} = limits();
            cursor = lower <= upper ? Math.max(lower, Math.min(upper, monthNumber(initial))) : monthNumber(today());
            dialog.showModal();
            render(initial);
        });
        source?.addEventListener('input', sync);
        source?.addEventListener('change', sync);
        status?.addEventListener('change', sync);
        input.addEventListener('input', sync);
        input.addEventListener('change', sync);
        input.addEventListener('keydown', event => {
            if (event.altKey && event.key === 'ArrowDown') {
                event.preventDefault();
                toggle.click();
            }
        });
        form?.addEventListener('reset', () => queueMicrotask(sync));
        input.addEventListener('focus', sync);
        sync();
    }
})();
