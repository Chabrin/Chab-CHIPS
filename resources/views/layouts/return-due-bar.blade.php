{{-- Returns due to landlords: one line under the header of the Returns Due page only, shown to people who work with returns and only while something is overdue or due soon. Filled by assets/js/return-due.js. --}}
<div id="return-due-bar" class="return-due-bar" role="status" aria-live="polite" hidden data-endpoint="{{ route('returns.due.summary') }}"></div>
<script src="{{ asset('assets/js/return-due.js') }}?v={{ filemtime(public_path('assets/js/return-due.js')) }}" defer></script>
