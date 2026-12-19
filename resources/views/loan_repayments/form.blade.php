@php
    $isEdit = isset($loanRepayment);
    $isPending = !$isEdit || $loanRepayment->status === 'pending';
    $loan = $isEdit ? $loanRepayment->loan : null;
    $nextInstallment = $loan
        ? $loan->repaymentSchedules()->whereIn('status', ['pending', 'partially_paid', 'overdue'])
            ->where('outstanding_amount', '>', 0)->orderBy('due_date')->orderBy('installment_number')->first()
        : null;
    $nextInstallmentDue = (float) optional($nextInstallment)->outstanding_amount;
    $scheduleItems = $isEdit && $loan
        ? $loan->repaymentSchedules()->whereIn('status', ['pending', 'partially_paid', 'overdue'])
            ->where('outstanding_amount', '>', 0)->orderBy('due_date')->orderBy('installment_number')
            ->get(['due_date', 'outstanding_amount'])
        : collect();
    $scheduleBalanceDate = old('payment_date', $isEdit ? $loanRepayment->payment_date : now()->toDateString());
    $scheduleBalance = $isEdit && $loan
        ? (float) $loan->repaymentSchedules()->whereIn('status', ['pending', 'partially_paid', 'overdue'])
            ->where('outstanding_amount', '>', 0)->whereDate('due_date', '<=', $scheduleBalanceDate)->sum('outstanding_amount')
        : 0;

    $paymentMethods = [
        'cash' => 'Cash',
        'bank_transfer' => 'Bank Transfer',
        'mobile_money' => 'Mobile Money',
        'cheque' => 'Cheque',
        'standing_order' => 'Standing Order',
        'check_off' => 'Check Off',
        'post_dated_cheque' => 'Post Dated Cheque',
        'account_credit' => 'Account Credit',
    ];
@endphp

@if($isEdit && !$isPending)
    <div class="alert alert-warning">
        This repayment is <strong>{{ ucfirst($loanRepayment->status) }}</strong> and cannot be edited.
        Use the reversal workflow for confirmed repayments.
    </div>
@else
    {{-- =========================================================
         LOAN INFORMATION
    ========================================================== --}}
    <div class="card shadow-sm mb-4">

        <div class="card-header bg-white">
            <h6 class="mb-0">
                Loan Information
            </h6>
        </div>

        <div class="card-body">

            <div class="row g-3">

                {{-- Loan --}}
                <div class="col-md-6">

                    <label class="form-label">
                        Loan Account
                        <span class="text-danger">*</span>
                    </label>

                    @if($isEdit)

                        <input type="hidden"
                               name="loan_id"
                               value="{{ $loanRepayment->loan_id }}"
                               data-schedule-items='@json($scheduleItems)'>

                        <input type="text"
                               class="form-control bg-light"
                               value="{{ optional($loanRepayment->loan)->loan_number }}"
                               readonly>

                    @else

                        <select name="loan_id"
                                id="loan_id"
                                class="form-select select2-ajax"
                                data-ajax-url="{{ route('select_options', 'loans') }}"
                                data-selected-id="{{ old('loan_id', request('loan_id')) }}"
                                data-placeholder="Search loan number or member"
                                required>

                            <option value="">
                                Select Loan
                            </option>

                        </select>

                    @endif

                </div>


                {{-- Member --}}
                <div class="col-md-6">

                    <label class="form-label">
                        Member
                        <span class="text-danger">*</span>
                    </label>

                    @if($isEdit)

                        <input type="hidden"
                               name="member_id"
                               value="{{ $loanRepayment->member_id }}">

                        <input type="text"
                               id="member_display"
                               class="form-control bg-light"
                               value="{{ optional($loanRepayment->member)->full_name }}"
                               readonly>

                    @else

                        <input type="hidden"
                               name="member_id"
                               id="member_id"
                               value="{{ old('member_id') }}">

                        <input type="text"
                               id="member_display"
                               class="form-control bg-light"
                               placeholder="Member will appear here"
                               readonly>

                    @endif

                </div>


                {{-- Outstanding balance --}}
                <div class="col-md-6">

                    <label class="form-label">
                        Current Outstanding Balance
                    </label>

                    <div class="input-group">

                        <span class="input-group-text">
                            KES
                        </span>

                        <input type="text"
                               id="loan_balance"
                               class="form-control bg-light"
                               value="{{ $isEdit
                                   ? number_format(optional($loanRepayment->loan)->total_outstanding_balance ?? 0, 2)
                                   : '' }}"
                               readonly>

                    </div>

                </div>

                {{-- Current schedule balance --}}
                <div class="col-md-6 {{ $scheduleBalance > 0 ? '' : 'd-none' }}" id="scheduleBalanceGroup">

                    <label class="form-label">
                        Outstanding Installments Due by Payment Date
                    </label>

                    <div class="input-group">

                        <span class="input-group-text">
                            KES
                        </span>

                        <input type="text"
                               id="schedule_balance"
                               class="form-control bg-light"
                               value="{{ $scheduleBalance > 0 ? number_format($scheduleBalance, 2, '.', '') : '' }}"
                               readonly>

                    </div>
                    <div class="form-text">Total unpaid installments due on or before the selected payment date.</div>

                </div>

                <input type="hidden"
                       id="next_installment_due"
                       value="{{ $nextInstallmentDue }}">
            </div>

        </div>

    </div>



    {{-- =========================================================
         PAYMENT DETAILS
    ========================================================== --}}
    <div class="card shadow-sm mb-4">

        <div class="card-header bg-white">
            <h6 class="mb-0">
                Payment Details
            </h6>
        </div>

        <div class="card-body">

            <div class="row g-3">

                {{-- Amount --}}
                <div class="col-md-4">

                    <label class="form-label">
                        Amount Paid
                        <span class="text-danger">*</span>
                    </label>

                    <div class="input-group">

                        <span class="input-group-text">
                            KES
                        </span>

                        <input type="number"
                               name="amount_paid"
                               id="amount_paid"
                               class="form-control"
                               step="0.01"
                               min="0.01"
                               required
                               value="{{ old(
                                   'amount_paid',
                                   $isEdit
                                       ? $loanRepayment->amount_paid
                                       : ''
                               ) }}">

                    </div>

                </div>

                <div class="col-12">
                    <div class="form-check">
                        <input type="checkbox"
                               class="form-check-input"
                               id="is_early_settlement"
                               name="is_early_settlement"
                               value="1"
                               data-quote-url="{{ route('loan_repayments.early_settlement_quote') }}"
                               {{ old('is_early_settlement', $isEdit ? $loanRepayment->is_early_settlement : false) ? 'checked' : '' }}>
                        <label class="form-check-label fw-semibold" for="is_early_settlement">
                            Early loan settlement
                        </label>
                        <div class="form-text">
                            Quotes installments due by the payment date and waives unpaid interest on later installments. No daily interest pro-rating is applied.
                        </div>
                    </div>
                    <div id="settlementQuote" class="alert alert-info mt-3 mb-0 d-none" aria-live="polite"></div>
                    <div id="overpaymentInfo" class="alert alert-warning mt-3 mb-0 d-none" aria-live="polite" data-quote-url="{{ route('loan_repayments.overpayment_quote') }}"></div>
                </div>


                {{-- Payment date --}}
                <div class="col-md-4">

                    <label class="form-label">
                        Payment Date
                        <span class="text-danger">*</span>
                    </label>

                    <input type="date"
                           id="payment_date"
                           name="payment_date"
                           class="form-control"
                           required
                           value="{{ old(
                               'payment_date',
                               $isEdit
                                   ? $loanRepayment->payment_date
                                   : now()->toDateString()
                           ) }}">

                </div>


                {{-- Value date --}}
                <div class="col-md-4">

                    <label class="form-label">
                        Value Date
                    </label>

                    <input type="date"
                           name="value_date"
                           class="form-control"
                           value="{{ old(
                               'value_date',
                               $isEdit
                                   ? $loanRepayment->value_date
                                   : now()->toDateString()
                           ) }}">

                </div>


                {{-- Payment method --}}
                <div class="col-md-4">

                    <label class="form-label">
                        Payment Method
                        <span class="text-danger">*</span>
                    </label>

                    <select name="payment_method"
                            id="payment_method"
                            class="form-select"
                            required>

                        <option value="">
                            Select Payment Method
                        </option>

                        @foreach($paymentMethods as $value => $label)

                            <option value="{{ $value }}"
                                {{ old(
                                    'payment_method',
                                    $isEdit
                                        ? $loanRepayment->payment_method
                                        : ''
                                ) == $value ? 'selected' : '' }}>

                                {{ $label }}

                            </option>

                        @endforeach

                    </select>

                </div>


                {{-- Cash / bank ledger account --}}
                <div class="col-md-4" id="depositAccountGroup">

                    <label class="form-label">
                        Cash / Bank Ledger Account
                        <span class="text-danger">*</span>
                    </label>

                    <select name="deposit_account_id"
                            id="deposit_account_id"
                            class="form-select">

                        <option value="">
                            Select Account
                        </option>

                        @foreach($depositAccounts ?? [] as $account)

                            <option value="{{ $account->id }}"
                                {{ old(
                                    'deposit_account_id',
                                    $isEdit
                                        ? $loanRepayment->deposit_account_id
                                        : ''
                                ) == $account->id ? 'selected' : '' }}>

                                {{ $account->code }} - {{ $account->name }}

                            </option>

                        @endforeach

                    </select>

                    <small class="text-muted">
                        Where the money was received. Not needed for account credit.
                    </small>

                </div>


                {{-- Transaction reference --}}
                <div class="col-md-4">

                    <label class="form-label">
                        Transaction Reference
                    </label>

                    <input type="text"
                           name="transaction_reference"
                           class="form-control"
                           maxlength="255"
                           placeholder="M-Pesa / bank / cheque reference"
                           value="{{ old(
                               'transaction_reference',
                               $isEdit
                                   ? $loanRepayment->transaction_reference
                                   : ''
                           ) }}">

                </div>


                {{-- Receipt --}}
                <div class="col-md-4">

                    <label class="form-label">
                        Receipt Number
                    </label>

                    <input type="text"
                           name="receipt_number"
                           class="form-control"
                           maxlength="255"
                           value="{{ old(
                               'receipt_number',
                               $isEdit
                                   ? $loanRepayment->receipt_number
                                   : ''
                           ) }}">

                </div>

            </div>

        </div>

    </div>


    {{-- =========================================================
         PAYER DETAILS
    ========================================================== --}}
    <div class="card shadow-sm mb-4">

        <div class="card-header bg-white">
            <h6 class="mb-0">
                Payer Details
            </h6>
        </div>

        <div class="card-body">

            <div class="row g-3">

                <div class="col-md-6">

                    <label class="form-label">
                        Payer Name
                    </label>

                    <input type="text"
                           name="payer_name"
                           class="form-control"
                           maxlength="255"
                           value="{{ old(
                               'payer_name',
                               $isEdit
                                   ? $loanRepayment->payer_name
                                   : ''
                           ) }}">

                </div>


                <div class="col-md-6">

                    <label class="form-label">
                        Payer Phone
                    </label>

                    <input type="text"
                           name="payer_phone"
                           class="form-control"
                           maxlength="255"
                           value="{{ old(
                               'payer_phone',
                               $isEdit
                                   ? $loanRepayment->payer_phone
                                   : ''
                           ) }}">

                </div>

            </div>

        </div>

    </div>


    {{-- =========================================================
         SUPPORTING DOCUMENT
    ========================================================== --}}
    <div class="card shadow-sm mb-4">

        <div class="card-header bg-white">
            <h6 class="mb-0">
                Supporting Information
            </h6>
        </div>

        <div class="card-body">

            <div class="row g-3">

                <div class="col-md-6">

                    <label class="form-label">
                        Supporting Document
                    </label>

                    <input type="text"
                           name="supporting_document"
                           class="form-control"
                           maxlength="255"
                           placeholder="Document path / reference"
                           value="{{ old(
                               'supporting_document',
                               $isEdit
                                   ? $loanRepayment->supporting_document
                                   : ''
                           ) }}">

                </div>


                <div class="col-md-6">

                    <label class="form-label">
                        Remarks
                    </label>

                    <textarea name="remarks"
                              class="form-control"
                              rows="3">{{ old(
                                  'remarks',
                                  $isEdit
                                      ? $loanRepayment->remarks
                                      : ''
                              ) }}</textarea>

                </div>

            </div>

        </div>

    </div>

    <div class="card shadow-sm">
        <div class="card-body">
            {{-- Actions --}}
            <div class="d-flex justify-content-end gap-2 m-2">

                <a href="{{ $isEdit
                    ? route('loan_repayments.show', $loanRepayment->id)
                    : route('loan_repayments.index') }}"
                   class="btn btn-light">
                    Cancel
                </a>

                <button type="submit"
                        class="btn btn-primary"
                        id="saveBtn">

                    <i class="fa fa-save"></i>

                    {{ $isEdit
                        ? 'Update Repayment'
                        : 'Save as Pending' }}

                </button>

            </div>
        </div>
    </div>
@endif
