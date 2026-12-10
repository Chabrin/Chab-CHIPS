<ul class="list-unstyled mb-0 small">
    @forelse($advance->events as $event)
        <li class="mb-1">
            <strong>{{ $event->label }}</strong>
            <span class="text-muted">&middot; {{ $event->created_at?->format('d M Y H:i') }}@if($event->user) &middot; {{ $event->user->name }}@endif</span>
            @if($event->details)<div>{{ $event->details }}</div>@endif
            @if($event->reason)<div class="text-muted">Reason: {{ $event->reason }}</div>@endif
        </li>
    @empty
        <li class="text-muted">Nothing has happened yet.</li>
    @endforelse
</ul>
