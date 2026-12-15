<h6>Tickets created from {{ $from }} through {{ $to }}</h6>
<p>Current outcomes for this period. Averages use elapsed hours including weekends and exclude missing timestamps. Repeated subjects match the same module and title.</p>
<div class="row">
@foreach($summary as $name=>$value)
<div class="col-6 col-lg-3"><div class="panel metric mb-3">{{ $name }} <strong>{{ $value }}</strong></div></div>
@endforeach
</div>
@foreach($tables as $title=>$lines)
<section class="panel"><h6>{{ $title }}</h6>
@if(count($lines)===1)
<p>No matching records.</p>
@else
<div class="table-responsive"><table class="table table-hover">
<thead><tr>@foreach($lines[0] as $label)<th>{{ $label }}</th>@endforeach</tr></thead>
<tbody>
@foreach(array_slice($lines,1) as $line)
<tr>@foreach($line as $cell)<td>{{ $cell }}</td>@endforeach</tr>
@endforeach
</tbody></table></div>
@endif
</section>
@endforeach
