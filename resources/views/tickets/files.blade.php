@foreach($files as $file)
<a class="d-block" href="{{ route('tickets.attachment.download',$file->encrypted_id) }}">{{ $file->original_name }}</a>
@endforeach
