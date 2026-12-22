<link rel="stylesheet" href="{{ asset('assets/css/unit-changes.css') }}?v={{ filemtime(public_path('assets/css/unit-changes.css')) }}">

<svg xmlns="http://www.w3.org/2000/svg" width="0" height="0" style="position:absolute" aria-hidden="true">
    <defs>
        <path id="uc-user" d="M15 7a4 4 0 1 1-8 0 4 4 0 1 1 8 0M3 21v-2q0-5 8-5h1m6 0v7m-3.5-3.5h7"/>
        <path id="uc-exit" d="M10 3H4v18h6M9 12h12m-5-5 5 5-5 5"/>
        <path id="uc-edit" d="M4 20l5-1L21 7l-4-4L5 15zM14 6l4 4"/>
        <path id="uc-up" d="M6 15l6-6 6 6"/>
        <path id="uc-down" d="M6 9l6 6 6-6"/>
        <path id="uc-remove" d="M4 6h16M9 6V3h6v3M6 6l1 15h10l1-15M10 10v7m4-7v7"/>
        <path id="uc-trending-up" d="M2 18l7-7 4 4 9-10m-7 0h7v7"/>
        <path id="uc-move" d="M3 7h18l-4-4M21 17H3l4 4"/>
        <path id="uc-home" d="M2 11L12 3l10 8M5 9v12h5v-7h4v7h5V9"/>
        <path id="uc-receipt" d="M5 3l3 2 4-2 4 2 3-2v18l-3-2-4 2-4-2-3 2zM9 10h6m-6 4h4"/>
        <path id="uc-list" d="M9 5h12M9 12h12M9 19h12M2 5l1 1 2-3m-3 9 1 1 2-3M2 19l1 1 2-3"/>
        <path id="uc-clock" d="M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0M12 6v6l4 2"/>
        <path id="uc-calendar" d="M5 5h14q2 0 2 2v12q0 2-2 2H5q-2 0-2-2V7q0-2 2-2zM7 3v4m10-4v4M3 10h18m-12 5 2 2 4-4"/>
        <path id="uc-check" d="M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0M8 12l3 3 5-6"/>
        <path id="uc-cross" d="M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0M9 9l6 6m0-6-6 6"/>
        <path id="uc-settings" d="M10 2h4l.6 2.6 2 .9 2.4-1.2 2 3.4-1.9 2 .1 2.5 2.5 1.3-1.2 3.9-2.9-.1-1.8 1.5-.2 2.7h-7l-.2-2.7-2-1.5-2.8.1-1.2-3.9L5 12.2V9.7L3 7.7l2-3.4 2.4 1.2 2-.9z M15.5 12a3.5 3.5 0 1 1-7 0 3.5 3.5 0 1 1 7 0"/>
        <path id="uc-search" d="M17.5 10a7.5 7.5 0 1 1-15 0 7.5 7.5 0 1 1 15 0M16 16l5 5"/>
        <path id="uc-plus" d="M4 12h16M12 4v16"/>
        <path id="uc-filter" d="M3 7h3m6 0h9M3 17h10m6 0h2M12 7a3 3 0 1 1-6 0 3 3 0 1 1 6 0m7 10a3 3 0 1 1-6 0 3 3 0 1 1 6 0"/>
        <path id="uc-back" d="M21 12H3m7-7-7 7 7 7"/>
    </defs>
</svg>
<script>
document.addEventListener('DOMContentLoaded', () => {
    if (!window.jQuery?.fn.select2) return;
    jQuery('.uc select[data-search]').each(function () {
        jQuery(this).select2({width:'100%',closeOnSelect:!this.multiple})
            .on('change.select2', () => this.dispatchEvent(new Event('input',{bubbles:true})));
        const label = this.labels[0];
        if (label) {
            label.id = label.id || this.id+'-label';
            this.nextElementSibling.querySelector('.select2-selection')?.setAttribute('aria-labelledby',label.id);
        }
    });
});
</script>