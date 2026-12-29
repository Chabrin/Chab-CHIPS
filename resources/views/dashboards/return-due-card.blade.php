{{-- Returns due to landlords. On the field officer, HR manager, accountant and director dashboards; hidden until the server says the person works with returns. It starts collapsed: only the title shows until someone opens it. Filled by assets/js/return-due.js, which also points the button and the four tiles at the right page. --}}
<section class="card return-due-card" data-return-due-card hidden aria-labelledby="return-due-title" data-endpoint="{{ route('returns.due.summary') }}">
    <div class="card-body">
        <h5 id="return-due-title">
            <button type="button" class="rd-toggle" data-rd="toggle" aria-expanded="false" aria-controls="return-due-panel"><span class="rd-chevron" aria-hidden="true"></span>Returns due to landlords</button>
        </h5>
        <div id="return-due-panel" class="rd-panel" data-rd="panel" hidden>
            <div class="rd-card-head">
                <p class="rd-card-sub" data-rd="sub">Loading...</p>
                <a class="btn btn-outline-primary btn-sm" href="{{ url('/returns/list') }}" data-rd="link">Open my returns</a>
            </div>
            <div class="rd-tiles">
                <a class="rd-tile rd-tile-overdue" data-rd="tile" href="{{ url('/returns/list') }}"><strong data-rd="overdue">-</strong><span>Overdue</span><small data-rd="overdue_mine"></small></a>
                <a class="rd-tile rd-tile-today" data-rd="tile" href="{{ url('/returns/list') }}"><strong data-rd="today">-</strong><span>Due today</span><small data-rd="today_mine"></small></a>
                <a class="rd-tile rd-tile-soon" data-rd="tile" href="{{ url('/returns/list') }}"><strong data-rd="soon">-</strong><span data-rd="soon_label">Due soon</span><small data-rd="soon_mine"></small></a>
                <a class="rd-tile rd-tile-paid" data-rd="tile" href="{{ url('/returns/list') }}"><strong data-rd="paid">-</strong><span>Paid this month, of those due so far</span><small></small></a>
            </div>
        </div>
    </div>
</section>
<script src="{{ asset('assets/js/return-due.js') }}?v={{ filemtime(public_path('assets/js/return-due.js')) }}" defer></script>
