{{-- Units the monthly run will skip because more than one active lease is on them (SharedUnitLeaseService) --}}
@if($sharedUnits->isNotEmpty())
<div class="alert alert-light-warning border border-warning text-dark mb-3" id="shared-units">
    <strong>{{ $sharedUnits->count() }} {{ $sharedUnits->count() === 1 ? 'unit has' : 'units have' }} more than one active lease and will not be billed.</strong>
    <p class="mb-2 mt-1">Often the same tenant was entered twice. Keep the right lease and end the other one. If the month has already been generated, bill the unit from the client's Invoicing tab.</p>
    <details>
        <summary style="cursor:pointer;">Show the units</summary>
        <div class="table-responsive mt-2" style="max-height: 320px; overflow-y: auto;">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr><th>Unit</th><th>Property</th><th>Tenant</th><th>Lease no.</th><th>Lease start</th><th>First billed</th></tr>
                </thead>
                <tbody>
                    @foreach($sharedUnits as $unit)
                        @foreach($unit->leases as $lease)
                        <tr>
                            @if($loop->first)
                            <td rowspan="{{ $unit->leases->count() }}">{{ $unit->unit_code }}</td>
                            <td rowspan="{{ $unit->leases->count() }}">{{ $unit->property }}</td>
                            @endif
                            <td>{{ $lease->tenant ?: '-' }}</td>
                            <td>{{ $lease->id }}</td>
                            <td>{{ $lease->date_start?->format('d M Y') ?? '-' }}</td>
                            <td>{{ $lease->first_billed ? date('M Y', strtotime($lease->first_billed)) : 'Never' }}</td>
                        </tr>
                        @endforeach
                    @endforeach
                </tbody>
            </table>
        </div>
    </details>
</div>
@endif
