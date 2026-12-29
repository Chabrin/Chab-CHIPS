/* Return due dates: fills the bar under the header, on the pages that have no card, and the dashboard card from one request.
   Nothing is shown unless the server says the person works with returns, and a failed request leaves the page as it was. The card starts collapsed:
   only its title shows, and clicking the title opens it. */
(function () {
    'use strict';
    if (window.ReturnDueLoaded) return;
    window.ReturnDueLoaded = true;

    var bar = document.getElementById('return-due-bar');
    var cards = document.querySelectorAll('[data-return-due-card]');
    var endpoint = (bar && bar.dataset.endpoint) || (cards[0] && cards[0].dataset.endpoint);
    if (!endpoint) return;

    function plural(n, one, many) { return n + ' ' + (n === 1 ? one : many); }

    function nextDays(days) { return days === 1 ? 'the next day' : 'the next ' + days + ' days'; }

    /* How each group of returns is described: overdue, due today, due within the next few days */
    function status(kind, days) {
        if (kind === 'overdue') return 'overdue';
        if (kind === 'today') return 'due today';
        return 'due in ' + nextDays(days);
    }

    /* "(2 waiting on you)": how many of them are sitting with the person looking at the page */
    function waiting(mine) { return mine > 0 ? mine + ' waiting on you' : ''; }

    function part(text, mine, className) {
        var span = document.createElement('span');
        span.className = 'rd-part ' + className;
        span.textContent = text + (mine > 0 ? ' (' + waiting(mine) + ')' : '');
        return span;
    }

    /* The most urgent group is written as a sentence, "4 landlord returns are overdue"; the others follow as short parts,
       "2 due today". */
    function fillBar(data) {
        if (!bar) return;
        /* A page that has the card already says all this, so the bar is only for the pages without it */
        if (cards.length > 0) { bar.hidden = true; return; }
        var groups = [['overdue', data.overdue, data.overdue_mine], ['today', data.today, data.today_mine], ['soon', data.soon, data.soon_mine]]
            .filter(function (group) { return group[1] > 0; });
        if (!data.visible || groups.length === 0) { bar.hidden = true; return; }
        bar.textContent = '';
        groups.forEach(function (group, index) {
            var count = group[1];
            var text = index === 0
                ? plural(count, 'landlord return', 'landlord returns') + (count === 1 ? ' is ' : ' are ') + status(group[0], data.soon_days)
                : count + ' ' + status(group[0], data.soon_days);
            if (index > 0) bar.appendChild(document.createTextNode(' \u00b7 '));
            bar.appendChild(part(text, group[2], 'rd-' + group[0]));
        });
        var link = document.createElement('a');
        link.href = data.url;
        link.className = 'rd-link';
        link.textContent = data.granular ? 'See who is holding them up' : 'Open my returns';
        bar.appendChild(link);
        bar.className = 'return-due-bar ' + (data.overdue > 0 ? 'rd-bar-danger' : 'rd-bar-warn');
        bar.hidden = false;
    }

    function setText(card, name, text) {
        card.querySelectorAll('[data-rd="' + name + '"]').forEach(function (node) { node.textContent = text; });
    }

    /* Opens or closes the card's figures; the title stays visible either way */
    function setOpen(card, open) {
        var toggle = card.querySelector('[data-rd="toggle"]');
        var panel = card.querySelector('[data-rd="panel"]');
        if (!toggle || !panel) return;
        panel.hidden = !open;
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    function wireToggle(card) {
        var toggle = card.querySelector('[data-rd="toggle"]');
        var panel = card.querySelector('[data-rd="panel"]');
        if (!toggle || !panel) return;
        toggle.addEventListener('click', function () { setOpen(card, panel.hidden); });
    }

    function fillCard(card, data) {
        if (!data.visible) {
            if (data.error) {
                card.hidden = false;
                setText(card, 'sub', 'The figures could not be loaded just now.');
                setOpen(card, true); /* a problem is not tucked away in a closed card */
            }
            return;
        }
        card.hidden = false;
        setText(card, 'overdue', data.overdue);
        setText(card, 'today', data.today);
        setText(card, 'soon', data.soon);
        setText(card, 'soon_label', 'Due in ' + nextDays(data.soon_days));
        setText(card, 'paid', data.month_paid + ' of ' + data.month_due);
        setText(card, 'overdue_mine', waiting(data.overdue_mine));
        setText(card, 'today_mine', waiting(data.today_mine));
        setText(card, 'soon_mine', waiting(data.soon_mine));
        setText(card, 'sub', 'Against the payment day on each service agreement. Counted from ' + data.since_text + '.');
        card.querySelectorAll('[data-rd="link"]').forEach(function (link) {
            link.href = data.url;
            link.textContent = data.granular ? 'Who held them behind' : 'Open my returns';
        });
        card.querySelectorAll('[data-rd="tile"]').forEach(function (tile) { tile.href = data.url; });
    }

    function monthName(iso) {
        var parts = iso.split('-');
        var names = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
        return names[parseInt(parts[1], 10) - 1] + ' ' + parts[0];
    }

    cards.forEach(wireToggle);

    fetch(endpoint, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', cache: 'no-store' })
        .then(function (response) { return response.ok ? response.json() : { visible: false, error: true }; })
        .then(function (data) {
            if (data.since) data.since_text = monthName(data.since);
            fillBar(data);
            cards.forEach(function (card) { fillCard(card, data); });
        })
        .catch(function () { cards.forEach(function (card) { fillCard(card, { visible: false, error: true }); }); });
})();
