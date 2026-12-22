(function (root) {
    'use strict';

    function feedState(savedCursor) {
        let cursor = savedCursor !== null && Number.isSafeInteger(Number(savedCursor)) && Number(savedCursor) >= 0
            ? Number(savedCursor) : null;
        return {
            get cursor() { return cursor; },
            accept(data) {
                if (!Number.isSafeInteger(data.cursor) || data.cursor < 0 || !Array.isArray(data.notifications)) {
                    throw new Error('Invalid notification response');
                }
                const previous = cursor;
                const seen = new Set();
                const arrivals = data.notifications.filter(item => {
                    const id = Number(item.id);
                    if (previous === null || !Number.isSafeInteger(id) || id <= previous || seen.has(id) || item.read_at) return false;
                    seen.add(id);
                    return true;
                });
                cursor = Math.max(cursor || 0, data.cursor, ...arrivals.map(item => Number(item.id)));
                return arrivals;
            }
        };
    }

    function safeUrl(value, fallback, origin) {
        try {
            const url = new URL(value || fallback, origin);
            return url.origin === origin && ['http:', 'https:'].includes(url.protocol) ? url.href : null;
        } catch (_) { return null; }
    }

    root.HrNotificationBell = { feedState, safeUrl };
    if (!root.document) return;
    root.document.addEventListener('DOMContentLoaded', function () {
        const document = root.document;
        const bell = document.getElementById('hr-notification-bell');
        if (!bell) return;
        const shell = document.getElementById('nc-count-action')?.closest('.nc-shell');
        if (shell) {
            const header = document.querySelector('.page-header');
            const fit = () => {
                const height = root.visualViewport?.height || root.innerHeight;
                const top = Math.max(0, header?.getBoundingClientRect().bottom || 0);
                const toolbar = document.querySelector('.phpdebugbar');
                const bar = toolbar?.getBoundingClientRect();
                const bottom = bar && bar.width > root.innerWidth / 2 ? bar.top : height;
                const edge = bottom > top && bottom < height ? bottom : height;
                shell.style.height = Math.max(0, Math.floor(edge - top)) + 'px';
                shell.closest('.nc-page').style.setProperty('--nc-top', top + 'px');
            };
            fit();
            const observer = new ResizeObserver(fit);
            if (header) observer.observe(header);
            root.addEventListener('load', () => {
                const toolbar = document.querySelector('.phpdebugbar');
                if (toolbar) observer.observe(toolbar);
                fit();
            });
            root.addEventListener('resize', fit);
            root.visualViewport?.addEventListener('resize', fit);
        }
        const badge = document.getElementById('hr-notification-count');
        const list = document.getElementById('hr-notification-list');
        const summary = document.getElementById('hr-notification-summary');
        const moreButton = document.getElementById('hr-notification-more');
        const filters = document.querySelectorAll('[data-inbox-filter]');
        const toasts = document.getElementById('notification-toast-container');
        const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
        const state = feedState(null);
        let quiet = true;
        let filter = list?.dataset.filter || 'all';
        let page = 1;
        let listRequest = 0;
        let listBusy = false;
        let firstPage = '';
        let polling = false;
        let timer;

        const archiveFilter = document.getElementById('nc-archived');
        function sectionCounts(data) {
            for (const [key, value] of Object.entries(data.counts || {})) {
                const badge = document.getElementById('nc-count-' + key);
                if (badge) {
                    badge.hidden = !value;
                    badge.textContent = value;
                }
            }
        }

        function count(value) {
            const total = Number.isFinite(Number(value)) ? Math.max(0, Number(value)) : 0;
            badge.textContent = total > 99 ? '99+' : String(total);
            badge.classList.toggle('d-none', !total);
            bell.setAttribute('aria-label', total ? 'Notification center, ' + total + ' unread' : 'Notification center');
            if (summary) {
                summary.textContent = total ? total + ' unread' : 'All read';
                summary.hidden = false;
            }
        }

        function targetFor(item) {
            return item.action_url ? safeUrl(item.action_url, null, root.location.origin) : null;
        }

        async function open(item, event, target) {
            if (item.kind === 'staff' || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            try {
                await root.fetch(bell.dataset.readBase + '/' + encodeURIComponent(item.id) + '/read', {
                    method: 'POST',
                    headers: { ...headers, 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content }
                });
            } catch (_) { /* Opening the record still works if the read receipt fails. */ }
            if (target) root.location.assign(target);
            else loadList();
        }

        function toast(item) {
            const box = document.createElement('div');
            box.className = 'notification-toast';
            box.setAttribute('role', 'status');
            const close = document.createElement('button');
            close.type = 'button';
            close.className = 'btn-close notification-toast-close';
            close.setAttribute('aria-label', 'Dismiss notification');
            close.addEventListener('click', () => box.remove());
            const title = document.createElement('strong');
            title.className = 'd-block';
            title.textContent = item.title;
            const message = document.createElement('div');
            message.className = 'notification-toast-message';
            message.textContent = item.message || '';
            box.append(close, title, message);
            const target = targetFor(item);
            if (target) {
                const link = document.createElement('a');
                link.href = target;
                link.className = 'notification-toast-link';
                link.textContent = item.action_label || (item.action_status === 'pending' ? 'Review request' : 'Open');
                link.addEventListener('click', event => open(item, event, target));
                box.appendChild(link);
            }
            toasts.appendChild(box);
            while (toasts.children.length > 3) toasts.firstElementChild.remove();
            root.setTimeout(() => box.remove(), 10000);
        }

        async function poll() {
            if (polling) return;
            root.clearTimeout(timer);
            if (document.hidden) {
                timer = root.setTimeout(poll, 15000);
                return;
            }
            polling = true;
            let more = false;
            try {
                const url = new URL(bell.dataset.feedUrl, root.location.origin);
                url.searchParams.set('inbox', '1');
                if (document.getElementById('nc-count-action')) url.searchParams.set('sections', '1');
                if (state.cursor !== null) url.searchParams.set('after_id', state.cursor);
                const response = await root.fetch(url.href, { headers, cache: 'no-store' });
                if (!response.ok) throw new Error('Unable to load notifications');
                const data = await response.json();
                const arrivals = state.accept(data);
                sectionCounts(data);
                count(data.unread_count);
                more = data.has_more === true;
                if (!document.hidden) {
                    // What is waiting for action pops up, and so do the HR notifications the server marks with popup
                    if (!quiet && toasts) arrivals.filter(item => item.action_status === 'pending' || item.popup === true).forEach(toast);
                    if (!more) quiet = false;
                    if (list && page === 1 && !listBusy
                        && !list.contains(document.activeElement)) loadList(1, true);
                }
            } catch (_) { /* Keep the last cursor and retry from it. */ }
            finally {
                polling = false;
                timer = root.setTimeout(poll, more ? 0 : 15000);
            }
        }

        function showListState(titleText, messageText = '') {
            list.textContent = '';
            const box = document.createElement('div');
            box.className = 'notification-state';
            box.textContent = titleText;
            if (messageText) {
                const message = document.createElement('span');
                message.textContent = messageText;
                box.appendChild(message);
            }
            list.appendChild(box);
        }

        const reader = document.getElementById('nc-reader');
        const search = document.getElementById('nc-query');
        const unread = document.getElementById('nc-unread');
        const order = document.getElementById('nc-order');
        const since = document.getElementById('nc-since');
        let selected = null;
        function resetReader() {
            selected = null;
            if (reader) reader.textContent = 'Select an update to read it here.';
        }

        function preview(item, target) {
            selected = item.id;
            reader.replaceChildren();
            const add = (tag, text, classes) => {
                const element = document.createElement(tag);
                element.className = classes;
                element.textContent = text;
                reader.appendChild(element);
                return element;
            };
            const back = add('button', 'Back to list', 'btn btn-link btn-sm nc-back');
            back.onclick = () => {
                resetReader();
                search.focus();
            };
            add('div', item.action_status === 'complete' ? 'Step closed' :
                item.action_status === 'pending' ? 'Needs action' : 'System update', 'small text-muted');
            add('h2', item.title || 'Notification', 'nc-title');
            if (item.created_at) add('div', new Date(item.created_at).toLocaleString(), 'small text-muted');
            add('p', item.message || '', 'nc-message');
            if (!item.unread) {
                const undo = add('button', 'Mark unread', 'btn btn-sm btn-link me-2');
                undo.type = 'button';
                undo.onclick = async () => {
                    undo.disabled = true;
                    try {
                        const response = await root.fetch(bell.dataset.readBase + '/' + encodeURIComponent(item.id) + '/unread', {
                            method: 'POST',
                            headers: { ...headers, 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content }
                        });
                        if (response.status !== 204) throw new Error();
                        resetReader();
                        loadList();
                    } catch {
                        undo.disabled = false;
                        undo.textContent = 'Retry marking unread';
                    }
                };
            }
            if (target) {
                const label = item.action_status === 'pending' ? item.action_label || 'Review request' : 'View record';
                add('a', label, 'btn btn-primary btn-sm').href = target;
            }
        }

        async function selectItem(event, item, target, row) {
            if (!reader || item.kind === 'staff') return open(item, event, target);
            if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            list.querySelector('[aria-current]')?.removeAttribute('aria-current');
            row.setAttribute('aria-current', 'true');
            preview(item, target);
            reader.focus();
            if (!item.unread) return;
            try {
                const response = await root.fetch(bell.dataset.readBase + '/' + encodeURIComponent(item.id) + '/read', {
                    method: 'POST',
                    headers: { ...headers, 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content }
                });
                if (!response.ok) throw new Error();
                item.unread = false;
                if (selected === item.id) preview(item, target);
                row.classList.remove('is-unread');
                row.classList.add('is-read');
                row.querySelector('.nc-unread-label')?.remove();
                if (page === 1) loadList(1, true);
                poll();
            } catch {
                if (selected === item.id) reader.append(' Could not mark as read. Select again to retry.');
            }
        }

        function renderItem(item) {
            const target = targetFor(item);
            const row = document.createElement(target ? 'a' : 'button');
            row.className = 'notification-item ' + (item.unread ? 'is-unread' : 'is-read');
            if (target) row.href = target;
            else row.type = 'button';
            row.addEventListener('click', event => selectItem(event, item, target, row));
            if (reader && selected !== null && selected === item.id && item.kind !== 'staff') {
                row.setAttribute('aria-current', 'true');
                preview(item, target);
            }

            const title = document.createElement('strong');
            title.className = 'notification-item-title';
            title.textContent = item.title || 'Notification';
            const message = document.createElement('span');
            message.className = 'notification-item-message';
            message.textContent = item.message || '';
            const body = document.createElement('span');
            body.className = 'notification-item-body';
            body.append(title, message);

            const meta = document.createElement('span');
            meta.className = 'notification-item-meta';
            const status = document.createElement('span');
            status.className = 'notification-item-type';
            if (item.action_status === 'pending') {
                status.classList.add('needs-action');
                status.textContent = 'Needs action';
            } else if (item.action_status === 'complete') {
                status.textContent = 'Step closed';
            } else {
                status.textContent = item.kind === 'staff' ? 'Staff message' : 'Update';
            }
            if (reader && !item.action_status) status.classList.add('visually-hidden');
            if (item.unread) {
                const unread = document.createElement('span');
                unread.className = 'visually-hidden nc-unread-label';
                unread.textContent = ', unread';
                status.appendChild(unread);
            }
            meta.appendChild(status);

            const createdAt = item.created_at ? new Date(item.created_at) : null;
            if (createdAt && !Number.isNaN(createdAt.getTime())) {
                const time = document.createElement('time');
                time.dateTime = createdAt.toISOString();
                time.title = createdAt.toLocaleString();
                time.textContent = createdAt.toLocaleString(undefined, reader ? {hour: 'numeric', minute: '2-digit'} : {
                    year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit'
                });
                meta.appendChild(time);
            }
            if (target && item.action_status === 'pending' && filter !== 'action') {
                const action = document.createElement('span');
                action.className = 'notification-item-action';
                action.textContent = item.action_label || 'Review request';
                body.appendChild(action);
            }
            if (filter === 'action' && item.action_status === 'pending') {
                const people = document.createElement('span');
                people.className = 'nc-people';
                people.textContent = item.forwarded_by ? 'Forwarded by ' + item.forwarded_by : 'Sender not recorded';
                if (item.initiated_by && item.initiated_by !== item.forwarded_by) {
                    people.textContent += '   ·   Submitted by ' + item.initiated_by;
                }
                status.textContent = item.stage || 'Pending review';
                row.append(body, people, meta);
                const review = document.createElement('span');
                review.className = 'btn btn-primary btn-sm';
                review.textContent = target ? item.action_label || 'Review request' : 'No link available';
                row.appendChild(review);
            } else {
                row.append(body, meta);
            }
            if (!list.dataset.archive || item.action_status === 'pending') {
                list.appendChild(row);
                return;
            }
            const group = document.createElement('div');
            group.className = 'nc-row';
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-link btn-sm nc-move';
            const archive = !archiveFilter?.checked;
            button.textContent = archive ? 'Archive' : 'Restore';
            button.setAttribute('aria-label', button.textContent + ' ' + item.title);
            button.onclick = async () => {
                button.disabled = true;
                const receipt = document.getElementById('nc-receipt');
                try {
                    const response = await root.fetch(list.dataset.archive, {
                        method: 'POST',
                        headers: { ...headers, 'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                        body: JSON.stringify({ kind: item.kind, id: item.id, last_message_id: item.last_message_id, archive })
                    });
                    if (response.status !== 204) throw new Error();
                    receipt.textContent = archive ? 'Moved to Archived.' : 'Restored to System Updates.';
                    resetReader();
                    loadList();
                } catch {
                    button.disabled = false;
                    receipt.textContent = 'Could not move item. Refresh and try again.';
                }
            };
            group.append(row, button);
            list.appendChild(group);
        }

        async function loadList(nextPage = 1, background = false) {
            const request = ++listRequest;
            listBusy = true;
            if (!background) {
                list.setAttribute('aria-busy', 'true');
                if (nextPage === 1) {
                    showListState('Loading');
                    moreButton.hidden = true;
                }
                moreButton.disabled = true;
            }
            try {
                const url = new URL(list.dataset.url, root.location.origin);
                url.searchParams.set('sections', '1');
                url.searchParams.set('filter', archiveFilter?.checked ? 'archived' : filter);
                url.searchParams.set('page', String(nextPage));
                if (order) url.searchParams.set('order', order.value);
                if (since?.value) url.searchParams.set('since', since.value);
                if (search?.value.trim()) url.searchParams.set('q', search.value.trim());
                if (unread?.checked) url.searchParams.set('unread', '1');
                const response = await root.fetch(url.href, { headers, cache: 'no-store' });
                if (!response.ok) throw new Error();
                const data = await response.json();
                if (request !== listRequest) return;
                const pending = document.getElementById('nc-pending');
                if (pending) pending.textContent = data.pending_count == null ? '' : ' (' + data.pending_count + ')';
                page = nextPage;
                sectionCounts(data);
                count(data.unread_count);
                moreButton.hidden = !data.has_more;
                if (nextPage === 1) {
                    const snapshot = JSON.stringify(data.items);
                    if (background && snapshot === firstPage) return;
                    firstPage = snapshot;
                    list.textContent = '';
                    if (!data.items.length) {
                        const emptyTitles = { all: 'Your inbox is empty', action: 'Nothing needs your action', staff: 'No conversations yet', sent: 'No conversations with sent messages', archived: 'No archived items', updates: 'No updates yet' };
                        showListState(data.available === false ? 'Assignments unavailable' :
                            since?.value || search?.value.trim() || unread?.checked ? 'No matching items' : emptyTitles[archiveFilter?.checked ? 'archived' : filter]);
                    }
                }
                if (nextPage === 1 && filter === 'action' && !unread?.checked && selected !== null &&
                    !data.items.some(item => item.id === selected)) resetReader();
                data.items.forEach(item => {
                    if (reader && item.created_at) {
                        const day = new Date(item.created_at).toDateString();
                        const today = new Date();
                        const yesterday = new Date();
                        yesterday.setDate(today.getDate() - 1);
                        const label = day === today.toDateString() ? 'Today'
                            : day === yesterday.toDateString() ? 'Yesterday'
                            : new Date(item.created_at).toLocaleDateString(undefined, {
                                weekday: 'short', day: 'numeric', month: 'short', year: 'numeric'
                            });
                        if (!list.querySelector('[data-day="' + day + '"]')) {
                            const heading = document.createElement('div');
                            heading.className = 'nc-day';
                            heading.dataset.day = day;
                            heading.textContent = label;
                            list.appendChild(heading);
                        }
                    }
                    renderItem(item);
                });
            } catch (_) {
                if (!background && request === listRequest) {
                    if (nextPage === 1) {
                        firstPage = '';
                        showListState('Unable to load this section', 'Refresh the page to try again.');
                    } else {
                        moreButton.textContent = 'Retry loading more';
                    }
                }
            } finally {
                if (request === listRequest) {
                    listBusy = false;
                    list.setAttribute('aria-busy', 'false');
                    moreButton.disabled = false;
                }
            }
        }

        if (list) {
            const readAll = document.getElementById('nc-read-all');
            readAll?.addEventListener('click', async () => {
                const receipt = document.getElementById('nc-receipt');
                readAll.disabled = true;
                try {
                    const response = await root.fetch(readAll.dataset.url, {
                        method: 'POST',
                        headers: { ...headers, 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content }
                    });
                    if (!response.ok) throw new Error();
                    count((await response.json()).unread_count);
                    receipt.textContent = 'Notifications read. Staff messages unchanged.';
                    refresh();
                } catch {
                    receipt.textContent = 'Unable to mark notifications read. Try again.';
                } finally {
                    readAll.disabled = false;
                }
            });
            const toggle = document.getElementById('nc-toggle');
            const panel = document.getElementById('nc-panel');
            const applied = document.getElementById('nc-applied');
            const reset = document.getElementById('nc-reset');
            function setPanelOpen(open) {
                panel.hidden = !open;
                toggle.setAttribute('aria-expanded', String(open));
            }
            toggle?.addEventListener('click', () => setPanelOpen(panel.hidden));
            panel?.addEventListener('keydown', event => {
                if (event.key === 'Escape') {
                    setPanelOpen(false);
                    toggle.focus();
                }
            });
            reset?.addEventListener('click', () => {
                since.value = '';
                order.value = 'desc';
                unread.checked = false;
                if (archiveFilter) archiveFilter.checked = false;
                refresh();
            });
            function updateFilters() {
                if (!applied) return;
                const total = [since.value, order.value !== 'desc', unread.checked, archiveFilter?.checked]
                    .filter(Boolean).length;
                applied.hidden = !total;
                applied.textContent = String(total);
                reset.disabled = !total;
            }
            updateFilters();
            let debounce;
            function refresh() {
                root.clearTimeout(debounce);
                updateFilters();
                resetReader();
                loadList();
            }
            search?.addEventListener('input', () => {
                root.clearTimeout(debounce);
                debounce = root.setTimeout(refresh, 250);
            });
            archiveFilter?.addEventListener('change', refresh);
            order?.addEventListener('change', refresh);
            since?.addEventListener('change', refresh);
            unread?.addEventListener('change', refresh);
            filters.forEach(button => {
                button.addEventListener('click', event => {
                    if (button.dataset.inboxFilter === 'staff' || event?.ctrlKey || event?.metaKey || event?.shiftKey || event?.altKey) return;
                    event?.preventDefault();
                    resetReader();
                    filter = button.dataset.inboxFilter;
                    const url = new URL(root.location.href);
                    if (filter === 'all') url.searchParams.delete('filter');
                    else url.searchParams.set('filter', filter);
                    root.history.replaceState(root.history.state, '', url);
                    filters.forEach(filterButton => {
                        const active = filterButton === button;
                        filterButton.classList.toggle('active', active);
                        if (active) filterButton.setAttribute('aria-current', 'page');
                        else filterButton.removeAttribute?.('aria-current');
                    });
                    loadList();
                });
            });
            moreButton.addEventListener('click', () => {
                moreButton.textContent = 'Load more';
                loadList(page + 1);
            });
            loadList();
        }
        document.addEventListener('visibilitychange', () => {
            if (document.hidden) quiet = true;
            else poll();
        });
        root.addEventListener('focus', poll);
        root.addEventListener('chips:staff-update', poll);
        root.addEventListener('chips:staff-count', poll);
        poll();
    });
})(typeof window === 'undefined' ? globalThis : window);
