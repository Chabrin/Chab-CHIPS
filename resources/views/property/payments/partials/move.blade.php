<section class="card">
    <div class="card-header"><h5 class="mb-0">Move KES {{ number_format($payment['amount'], 2) }} to another unit</h5></div>
    <div class="card-body">
        @if($payment['blockers'])
            <div class="alert alert-danger mb-0" role="alert">
                <strong>This payment cannot be moved.</strong>
                <ul class="mb-0">
                    @foreach($payment['blockers'] as $blocker)
                        <li>{{ $blocker }}</li>
                    @endforeach
                </ul>
            </div>
        @else
            @if($errors->any())
                <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
            @endif

            <form method="POST" action="{{ route('tenant.payments.move.store', $payment['payment_id']) }}" id="move-form">
                @csrf
                <input type="hidden" name="unit_id" id="move-unit-id">
                <input type="hidden" name="lease_id" id="move-lease-id">

                <div class="row g-3">
                    <div class="col-lg-4">
                        <label for="move-client" class="form-label">Landlord</label>
                        <select id="move-client" class="form-select"><option></option></select>
                    </div>
                    <div class="col-lg-4">
                        <label for="move-property" class="form-label">Property</label>
                        <select id="move-property" class="form-select" disabled><option></option></select>
                    </div>
                    <div class="col-lg-4">
                        <label for="move-lease" class="form-label">Unit and tenant</label>
                        <select id="move-lease" class="form-select" disabled><option></option></select>
                        <label class="form-check mt-1">
                            <input type="checkbox" class="form-check-input" id="move-ended">
                            <span class="form-check-label small">Include ended leases</span>
                        </label>
                    </div>
                </div>

                <label for="move-reason" class="form-label mt-3">Reason for the move</label>
                <textarea class="form-control" id="move-reason" name="reason" rows="2" maxlength="500" required>{{ old('reason') }}</textarea>

                <p class="mt-3 mb-2" id="move-summary" role="status">Choose the landlord, the property and then the unit and tenant.</p>
                <button type="submit" class="btn btn-danger" id="move-confirm" disabled>Confirm move</button>
            </form>
        @endif
    </div>
</section>
