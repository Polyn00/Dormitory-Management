(() => {
    const center = document.querySelector('[data-notification-center]');
    const historyList = document.querySelector('[data-notification-history]');
    const historyPage = new URLSearchParams(window.location.search).get('page') || '1';
    const apiUrl = center?.dataset.apiUrl
        || historyList?.dataset.apiUrl
        || '/dormitorysystem/students/notifications_api.php';
    const iconPaths = {
        Registration: '<circle cx="12" cy="8" r="4"/><path d="M5 21a7 7 0 0 1 14 0"/>',
        'Identity verification': '<circle cx="12" cy="12" r="9"/><path d="m8 12 2.5 2.5L16 9"/>',
        Booking: '<rect x="3" y="4" width="18" height="17" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
        'Room assignment': '<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><path d="M9 22V12h6v10"/>',
        'Move-in': '<path d="M3 10 12 3l9 7"/><path d="M5 9v12h14V9M9 21v-7h6v7"/>',
        'Monthly billing': '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M7 15h3"/>',
        Payment: '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M7 15h3"/>',
        'Payment reminder': '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        Maintenance: '<path d="M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18v3h3l6.3-6.3a4 4 0 0 0 5.4-5.4l-2.6 2.6-2.4-.6-.6-2.4z"/>',
    };

    function parseDate(value) {
        if (typeof value !== 'string') return new Date(NaN);
        const normalized = value.includes('T') ? value : value.replace(' ', 'T') + '+08:00';
        return new Date(normalized);
    }

    function manilaDateKey(date) {
        const parts = new Intl.DateTimeFormat('en-CA', {
            timeZone: 'Asia/Manila',
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
        }).formatToParts(date);
        const values = {};
        parts.forEach((part) => { values[part.type] = part.value; });
        return `${values.year}-${values.month}-${values.day}`;
    }

    function dateKeyOffset(key, days) {
        const parts = key.split('-').map(Number);
        const date = new Date(Date.UTC(parts[0], parts[1] - 1, parts[2] + days));
        return date.toISOString().slice(0, 10);
    }

    function dateGroup(date) {
        const key = manilaDateKey(date);
        const today = manilaDateKey(new Date());
        if (key === today) return 'Today';
        if (key === dateKeyOffset(today, -1)) return 'Yesterday';
        return 'Earlier';
    }

    function displayTimestamp(value) {
        const date = parseDate(value);
        if (Number.isNaN(date.getTime())) return 'Time unavailable';
        return new Intl.DateTimeFormat('en-PH', {
            timeZone: 'Asia/Manila',
            dateStyle: 'medium',
            timeStyle: 'short',
        }).format(date);
    }

    function addNotificationItem(list, notification) {
        const item = document.createElement('li');
        item.className = `student-notification-item${notification.read_at ? ' is-read' : ' is-unread'}`;

        const icon = document.createElement('span');
        icon.className = 'student-notification-icon';
        icon.setAttribute('aria-hidden', 'true');
        const path = iconPaths[notification.notification_type] || iconPaths.Payment;
        icon.innerHTML = `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">${path}</svg>`;

        const openButton = document.createElement('button');
        openButton.className = 'student-notification-open';
        openButton.type = 'button';
        openButton.dataset.notificationOpen = String(notification.notification_id);
        openButton.setAttribute('aria-label', `Open ${notification.title}`);

        const content = document.createElement('span');
        content.className = 'student-notification-copy';
        const title = document.createElement('strong');
        title.textContent = notification.title;
        const message = document.createElement('span');
        message.className = 'student-notification-message';
        message.textContent = notification.message;
        const time = document.createElement('time');
        const date = parseDate(notification.created_at);
        if (!Number.isNaN(date.getTime())) time.dateTime = date.toISOString();
        time.textContent = displayTimestamp(notification.created_at);
        content.append(title, message, time);
        openButton.append(icon, content);
        item.append(openButton);
        if (!notification.read_at) {
            const readButton = document.createElement('button');
            readButton.className = 'student-notification-read';
            readButton.type = 'button';
            readButton.dataset.notificationRead = String(notification.notification_id);
            readButton.textContent = 'Mark as read';
            readButton.setAttribute('aria-label', `Mark ${notification.title} as read`);
            item.append(readButton);
        } else if (notification.read_at) {
            const readState = document.createElement('span');
            readState.className = 'student-notification-read-state';
            readState.textContent = 'Read';
            item.append(readState);
        }
        list.append(item);
    }

    function renderNotifications(target, notifications, unreadOnly) {
        target.replaceChildren();
        const filtered = unreadOnly ? notifications.filter((item) => !item.read_at) : notifications;
        if (filtered.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'student-notification-empty';
            empty.textContent = notifications.length === 0
                ? 'No notifications yet.'
                : 'You’re all caught up.';
            target.append(empty);
            return;
        }

        const groups = new Map();
        filtered.forEach((notification) => {
            const date = parseDate(notification.created_at);
            const group = Number.isNaN(date.getTime()) ? 'Earlier' : dateGroup(date);
            if (!groups.has(group)) groups.set(group, []);
            groups.get(group).push(notification);
        });

        ['Today', 'Yesterday', 'Earlier'].forEach((label) => {
            const records = groups.get(label);
            if (!records || records.length === 0) return;
            const heading = document.createElement('h3');
            heading.className = 'student-notification-date-heading';
            heading.textContent = label;
            target.append(heading);
            const list = document.createElement('ul');
            list.className = 'student-notification-list';
            records.forEach((record) => addNotificationItem(list, record));
            target.append(list);
        });
    }

    function showError(target, message) {
        target.replaceChildren();
        const error = document.createElement('p');
        error.className = 'student-notification-error';
        error.setAttribute('role', 'alert');
        error.textContent = message;
        target.append(error);
    }

    async function request(url, options) {
        const response = await fetch(url, {
            credentials: 'same-origin',
            cache: 'no-store',
            ...options,
        });
        let payload;
        try {
            payload = await response.json();
        } catch {
            throw new Error('The notification service returned an invalid response.');
        }
        if (!response.ok) throw new Error(payload.error || 'Notifications could not be loaded.');
        return payload;
    }

    function updateBadge(count) {
        const historyCount = document.querySelector('[data-notification-history-count]');
        if (historyCount) historyCount.textContent = `${count.toLocaleString()} unread`;
        if (!center) return;
        const markAll = center.querySelector('[data-notification-mark-all]');
        if (markAll) markAll.disabled = count === 0;
        const badge = center.querySelector('[data-notification-count]');
        if (!badge) return;
        badge.hidden = count < 1;
        badge.textContent = count > 99 ? '99+' : String(count);
        badge.setAttribute('aria-label', `${count} unread notifications`);
    }

    let activeFilter = 'all';
    let currentNotifications = [];
    let refreshing = false;

    async function refreshCenter() {
        if (!center || refreshing) return;
        refreshing = true;
        const target = center.querySelector('[data-notification-items]');
        try {
            const payload = await request(apiUrl);
            currentNotifications = payload.notifications;
            updateBadge(payload.unread_count);
            renderNotifications(target, currentNotifications, activeFilter === 'unread');
        } catch (error) {
            showError(target, error.message);
        } finally {
            refreshing = false;
        }
    }

    async function refreshHistory() {
        if (!historyList) return;
        try {
            const payload = await request(`${apiUrl}?history=1&page=${encodeURIComponent(historyPage)}`);
            renderNotifications(historyList, payload.notifications, false);
            updateBadge(payload.unread_count);
            const pager = document.querySelector('[data-notification-pagination]');
            if (pager) {
                pager.replaceChildren();
                const pageCount = Math.max(1, Math.ceil(payload.total_count / payload.page_size));
                if (payload.page > 1) {
                    const previous = document.createElement('a');
                    previous.className = 'room-button room-button-secondary';
                    previous.href = `?page=${payload.page - 1}`;
                    previous.textContent = 'Previous';
                    pager.append(previous);
                }
                const label = document.createElement('span');
                label.textContent = `Page ${payload.page} of ${pageCount}`;
                pager.append(label);
                if (payload.page < pageCount) {
                    const next = document.createElement('a');
                    next.className = 'room-button room-button-secondary';
                    next.href = `?page=${payload.page + 1}`;
                    next.textContent = 'Next';
                    pager.append(next);
                }
            }
        } catch (error) {
            showError(historyList, error.message);
        }
    }

    async function updateNotification(button, open) {
        const csrfToken = center?.dataset.csrfToken
            || document.querySelector('[data-notification-history]')?.dataset.csrfToken
            || '';
        button.disabled = true;
        try {
            const payload = await request(apiUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: open ? 'open' : 'mark-read',
                    notification_id: open ? button.dataset.notificationOpen : button.dataset.notificationRead,
                    csrf_token: csrfToken,
                }),
            });
            updateBadge(payload.unread_count);
            if (open) {
                const base = new URL(apiUrl, window.location.href);
                const destination = new URL(payload.destination, base);
                if (center) {
                    currentNotifications = payload.notifications;
                    renderNotifications(center.querySelector('[data-notification-items]'), currentNotifications, activeFilter === 'unread');
                    center.querySelector('.student-notification-popover').hidden = true;
                    center.querySelector('[data-notification-toggle]').setAttribute('aria-expanded', 'false');
                }
                window.location.assign(destination);
                return;
            }
            await Promise.all([refreshCenter(), refreshHistory()]);
        } catch (error) {
            const target = button.closest('[data-notification-items], [data-notification-history]');
            if (target) showError(target, error.message);
        } finally {
            button.disabled = false;
        }
    }

    function handleNotificationClick(event) {
        const openButton = event.target.closest('[data-notification-open]');
        const button = openButton || event.target.closest('[data-notification-read]');
        if (!button) return false;
        updateNotification(button, Boolean(openButton));
        return true;
    }

    if (center) {
        const toggle = center.querySelector('[data-notification-toggle]');
        const popover = center.querySelector('.student-notification-popover');
        toggle?.addEventListener('click', () => {
            const opening = popover.hidden;
            popover.hidden = !opening;
            toggle.setAttribute('aria-expanded', opening ? 'true' : 'false');
            if (opening) refreshCenter();
        });
        center.querySelectorAll('[data-notification-filter]').forEach((tab) => {
            tab.addEventListener('click', () => {
                activeFilter = tab.dataset.notificationFilter;
                center.querySelectorAll('[data-notification-filter]').forEach((other) => {
                    other.setAttribute('aria-selected', other === tab ? 'true' : 'false');
                });
                renderNotifications(
                    center.querySelector('[data-notification-items]'),
                    currentNotifications,
                    activeFilter === 'unread'
                );
            });
        });
        center.addEventListener('click', async (event) => {
            if (handleNotificationClick(event)) return;
            if (event.target.closest('[data-notification-mark-all]')) {
                try {
                    await request(apiUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify({
                            action: 'mark-all-read',
                            csrf_token: center.dataset.csrfToken,
                        }),
                    });
                    await refreshCenter();
                } catch (error) {
                    showError(center.querySelector('[data-notification-items]'), error.message);
                }
            }
        });
        document.addEventListener('click', (event) => {
            if (!center.contains(event.target) && popover && !popover.hidden) {
                popover.hidden = true;
                toggle?.setAttribute('aria-expanded', 'false');
            }
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && popover && !popover.hidden) {
                popover.hidden = true;
                toggle?.setAttribute('aria-expanded', 'false');
                toggle?.focus();
            }
        });
        refreshCenter();
        window.setInterval(refreshCenter, 30000);
    }

    if (historyList) {
        historyList.addEventListener('click', handleNotificationClick);
        refreshHistory();
    }
})();
