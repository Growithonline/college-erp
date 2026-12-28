{{-- Settle unused balance: writes a debit to the vendor work-order wallet only. Expects $wo. --}}
<div class="modal fade text-start" id="settleModal{{ $wo->id }}" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST" action="{{ route('finance.wallet.expense-categories.sub.vendors.work-orders.settle', [$expenseCategory, $sub, $vendor, $wo]) }}">
                @csrf
                <input type="hidden" name="amount" value="{{ $wo->remaining_amount }}">
                <div class="modal-header">
                    <h5 class="modal-title">Settle Balance — {{ $wo->title }}</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-3">
                        The unused balance of <strong>₹{{ number_format($wo->remaining_amount, 2) }}</strong> will be debited
                        from this vendor work order, making it zero{{ $wo->status === 'open' ? ', and the work order will be closed' : '' }}.
                        The institute wallet and accounts are not affected.
                    </p>
                    <label class="form-label fw-semibold">Reason <span class="text-danger">*</span></label>
                    <input type="text" name="reason" maxlength="200" class="form-control" required
                           placeholder="e.g. Work completed under budget">
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-warning">Settle Balance</button>
                </div>
            </form>
        </div>
    </div>
</div>
