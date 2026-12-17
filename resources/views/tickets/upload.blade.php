@php
    $errorId = uniqid("ticket-file-");
    $mb = 1024 * 1024;
    $uploadLimit = ini_parse_quantity(ini_get('upload_max_filesize'));
    $requestLimit = ini_parse_quantity(ini_get('post_max_size'));
    $perFile = min(5 * $mb, $uploadLimit > 0 ? $uploadLimit : PHP_INT_MAX);
    $countLimit = min(5, (int) ini_get('max_file_uploads'));
    // Reserve space for multipart headers and the message fields.
    $combined = min($countLimit * $perFile, $requestLimit > 0 ? max(0, $requestLimit - 65536) : PHP_INT_MAX);
@endphp
<label>Attachments
    <small class="text-muted">Up to {{ $countLimit }} files, {{ $perFile / $mb }} MB each.
        @if($combined < $countLimit * $perFile)
            {{ floor($combined * 10 / $mb) / 10 }} MB combined.
        @endif
        Remove confidential information first.
    </small>
    <input type="file" class="form-control" multiple name="attachments[]" aria-describedby="{{ $errorId }}"
           accept=".jpg,.jpeg,.png,.webp,.pdf,.docx,.xlsx,.txt,.csv">
    <small id="{{ $errorId }}" class="text-danger" role="alert"></small>
</label>
<script>
(() => {
    const error = document.getElementById('{{ $errorId }}');
    const input = error.previousElementSibling;
    input.addEventListener('change', () => {
        const files = Array.from(input.files);
        let message = '';
        if (files.length > {{ $countLimit }}) {
            message = 'Choose at most {{ $countLimit }} files.';
        } else if (files.some(file => file.size > {{ $perFile }})) {
            message = 'Each file must be {{ $perFile / $mb }} MB or smaller.';
        } else if (files.reduce((total, file) => total + file.size, 0) > {{ $combined }}) {
            message = 'The files exceed the combined limit. Send some in a separate reply.';
        }
        input.setCustomValidity(message);
        error.textContent = message;
    });
})();
</script>
