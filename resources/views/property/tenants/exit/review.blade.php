@if($review && $review->stage !== 'approved')
    <section class="te-panel card mb-3" id="exitVacancyReview">
        <div class="card-header"><h2 class="h6 mb-0">Vacancy review</h2><span class="te-status mt-2">{{ $review->stageLabel() }}</span></div>
        <div class="card-body">
            <dl class="row mb-0">
                <dt class="col-sm-3">Move-out date</dt><dd class="col-sm-9">{{ $review->vacated_on->format('d M Y') }}</dd>
                <dt class="col-sm-3">Confirmed by</dt><dd class="col-sm-9">{{ $review->preparer?->name }}</dd>
                <dt class="col-sm-3">Exit reason</dt><dd class="col-sm-9">{{ $review->exit->exit_reason }}</dd>
                <dt class="col-sm-3">Keys returned</dt><dd class="col-sm-9">{{ $review->keys_returned }}</dd>
                <dt class="col-sm-3">Evidence</dt><dd class="col-sm-9">{{ $review->evidence }}</dd>
            </dl>
            @if($canDecide || $canDirect)
                <form action="{{ route('tenant-exit-reviews.decide', $review) }}" method="POST" class="mt-3" data-case-action>
                    @csrf
                    <input type="hidden" name="revision" value="{{ $review->revision }}">
                    <input type="hidden" name="stage" value="{{ $review->stage }}">
                    <label for="decisionNotes" class="form-label">Notes (required when sending back or approving directly)</label>
                    <textarea id="decisionNotes" name="notes" maxlength="2000" rows="2" class="form-control">{{ old('notes') }}</textarea>
                    <div class="d-flex gap-2 mt-3">
                        @if($canDecide)
                            <button class="btn btn-primary" name="action" value="approve">{{ $review->nextVacancyStage() ? 'Approve and forward' : 'Approve and release unit' }}</button>
                            <button class="btn btn-outline-secondary" name="action" value="return">Send back to preparer</button>
                        @endif
                        @if($canDirect)
                            <button class="btn btn-primary" name="action" value="direct_approve">Approve Vacancy Directly</button>
                        @endif
                    </div>
                    <p class="text-danger mt-2 mb-0" role="alert" data-case-error></p>
                </form>
            @endif
        </div>
    </section>
@endif

@if($proposal || ($review && $canAccounts))
    <section class="te-panel card mb-3" id="exitFinancialReview">
        <div class="card-header"><h2 class="h6 mb-0">{{ (int) $exit->current_status_id === 2 ? 'Settlement outcome' : 'Settlement review' }}</h2></div>
        <div class="card-body">
            @if($proposal)
                <p>
                    <strong>Proposed settlement</strong> · {{ $proposal->settlement_type === 'Invoice to Tenant' ? 'Amount still owed by tenant' : $proposal->settlement_type }} · KES {{ number_format((float) $proposal->settlement_balance, 2) }}
                    @if($proposal->notes)<br>{{ $proposal->notes }}@endif
                    @if($proposal->other_deductions_notes)<br>{{ $proposal->other_deductions_notes }}@endif
                </p>
                @if($needsDifferentReviewer)
                    <p>You submitted this settlement. Another authorized reviewer must close the account.</p>
                @endif
            @endif
            @if($review && $canAccounts)
                <details class="te-details mb-3">
                    <summary>Rent and service-charge handover</summary>
                    <p class="mt-2">Routine billing for this lease is held from {{ $review->billing_hold_from->format('F Y') }}.</p>
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead><tr><th>Reference</th><th>Invoice</th><th>Status</th><th>Total (KES)</th><th>Balance (KES)</th></tr></thead>
                        <tbody>
                            @forelse($invoices as $invoice)
                                <tr>
                                    <td><a href="{{ route('invoices.tenant.items.show', Crypt::encryptString((string) $invoice->id)) }}">{{ $invoice->reference_number }}</a></td>
                                    <td>{{ $invoice->narration }}</td><td>{{ $invoice->status_name }}</td><td>{{ number_format((float) $invoice->total_amount, 2) }}</td><td>{{ number_format((float) $invoice->current_balance, 2) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="text-muted">No rent or service-charge invoices found for this lease in the affected billing periods.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if($stagedRent->isNotEmpty())
                    <h3 class="h6">Rent staged before handover</h3>
                    <ul class="mb-3">
                        @foreach($stagedRent as $rent)
                            <li>{{ \Illuminate\Support\Carbon::parse($rent->returns_period)->format('F Y') }} · KES {{ number_format((float) $rent->prorated_amount, 2) }} · Held from posting</li>
                        @endforeach
                    </ul>
                @endif
                </details>
            @endif
            @if($canClose)
                    <h3 class="h6">Current settlement figures</h3>
                    <p class="text-muted">The deposit reduces existing arrears. Any refund shown here is recorded on closure and paid through Accounts.</p>
                    <dl class="row">
                        @foreach([
                            'deposit_on_record' => 'Deposit on record',
                            'arrears_amount' => 'Arrears',
                            'inspection_damage' => 'Damage',
                            'cleaning_cost' => 'Cleaning',
                            'deposit_as_rent_applied' => 'Deposit applied to rent',
                            'other_deductions' => 'Other deductions',
                        ] as $key => $label)
                            <dt class="col-sm-4">{{ $label }}</dt><dd class="col-sm-8">KES {{ number_format($calculated[$key], 2) }}</dd>
                        @endforeach
                        <dt class="col-sm-4">{{ $calculated['settlement_type'] === 'Invoice to Tenant' ? 'Amount still owed by tenant' : $calculated['settlement_type'] }}</dt>
                        <dd class="col-sm-8 fw-bold">KES {{ number_format($calculated['settlement_balance'], 2) }}</dd>
                    </dl>
                    <form action="{{ $review ? route('tenant-exit-reviews.reconcile', $review) : route('tenant.exit.legacy-settlement', $exit) }}" method="POST" class="row g-3" data-case-action>
                        @csrf
                        @if($review)<input type="hidden" name="revision" value="{{ $review->revision }}">@endif
                        <input type="hidden" name="settlement_id" value="{{ $proposal->id }}">
                        <input type="hidden" name="verification" value="{{ $proposal->verificationToken($calculated) }}">
                        <div class="col-md-6">
                            <label for="accountsOutcome" class="form-label">Outcome</label>
                            <select id="accountsOutcome" name="outcome" class="form-select" required>
                                <option value="">Select the settlement outcome</option>
                                @foreach($outcomes as $value => $label)
                                    <option value="{{ $value }}" @selected(old('outcome') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="accountsReference" class="form-label">Invoice or adjustment reference</label>
                            <input id="accountsReference" name="reference" value="{{ old('reference') }}" maxlength="255" class="form-control">
                            <small class="text-muted">Required when posting or adjusting charges.</small>
                        </div>
                        <div class="col-12">
                            <label for="accountsNotes" class="form-label">{{ $isDirector ? "Director approval reason and final decision" : 'Amounts due and decision notes' }}</label>
                            <textarea id="accountsNotes" name="notes" maxlength="2000" rows="2" class="form-control" required>{{ old('notes') }}</textarea>
                        </div>
                        <div class="col-12 d-flex flex-wrap gap-2">
                            <button class="btn btn-primary" name="action" value="close">Verify Settlement and Close Account</button>
                            <button class="btn btn-outline-secondary" name="action" value="return" formnovalidate>Return Proposal for Correction</button>
                        </div>
                        <p class="text-danger mb-0" role="alert" data-case-error></p>
                    </form>
            @endif
        </div>
    </section>
@endif

@foreach($refunds as $refund)
    @include('property.tenants.exit.refund-payment')
@endforeach

@if($review && $events->isNotEmpty())
    <details class="te-panel te-panel-body te-details mb-3">
        <summary>Review history <span class="text-muted">&middot; Workflow v{{ $review->workflow['version'] ?? 1 }}</span></summary>
        <ol class="list-group list-group-flush list-group-numbered">
            @foreach($events as $event)
                @php($details = json_decode($event->details ?? '{}', true))
                <li class="list-group-item">
                    <strong>{{ match($event->action) {
                        'direct_approved' => 'Director approved vacancy directly',
                        'director_closed' => 'Director closed account',
                        'account_closed' => 'Accounts closed account',
                        'proposal_returned' => 'Settlement proposal returned',
                        default => ucfirst($event->action),
                    } }}</strong>
                    · {{ $event->name }} · {{ $event->created_at }}
                    @if(!empty($details['label']))<small>{{ $details['label'] }}</small>@endif
                    @if(!empty($details['outcome']))<span class="d-block">{{ $outcomes[$details['outcome']] ?? '' }}</span>@endif
                    @if($event->notes)<span class="d-block">{{ $event->notes }}</span>@endif
                    @if(!empty($details['reference']))<span class="d-block text-muted">{{ $details['reference'] }}</span>@endif
                </li>
            @endforeach
        </ol>
    </details>
@endif
