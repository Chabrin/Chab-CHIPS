@if(!empty($narrations))
    <section aria-label="Narrations" style="margin-top:14px;">
        <strong>Narrations</strong>
        @foreach($narrations as $narration)
            <p style="margin:4px 0;">{{ $narration }}</p>
        @endforeach
    </section>
@endif
