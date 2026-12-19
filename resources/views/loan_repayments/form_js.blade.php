<script>
$(function () {
    let loanScheduleItems = [];

    function updateScheduleBalanceByDate() {
        const paymentDate = $('#payment_date').val();
        const scheduleBalance = paymentDate
            ? loanScheduleItems.reduce(function (total, schedule) {
                const dueDate = String(schedule.due_date || '').slice(0, 10);
                return dueDate && dueDate <= paymentDate
                    ? total + (parseFloat(schedule.outstanding_amount) || 0)
                    : total;
            }, 0)
            : 0;

        $('#schedule_balance').val(scheduleBalance > 0 ? scheduleBalance.toLocaleString('en-KE', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        }) : '');
        $('#scheduleBalanceGroup').toggleClass('d-none', scheduleBalance <= 0);
    }

    function updateLoanDetails(loan) {
        const balance = parseFloat(loan.balance || 0);
        const nextInstallmentDue = parseFloat(loan.next_installment_due || 0);
        loanScheduleItems = Array.isArray(loan.schedule_items) ? loan.schedule_items : [];

        $('#member_id').val(loan.member_id || loan.memberId || '');
        $('#member_display').val(loan.member_name || loan.memberName || '');
        $('#loan_balance').val(balance.toLocaleString('en-KE', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        }));
        updateScheduleBalanceByDate();
        $('#next_installment_due').val(nextInstallmentDue);
        scheduleOverpaymentQuote();
    }

    function clearLoanDetails() {
        $('#member_id').val('');
        $('#member_display').val('');
        $('#loan_balance').val('');
        $('#schedule_balance').val('');
        $('#scheduleBalanceGroup').addClass('d-none');
        loanScheduleItems = [];
        $('#next_installment_due').val('0');
        scheduleOverpaymentQuote();
    }

    $('#loan_id').on('select2:select', function (event) {
        updateLoanDetails(event.params.data || {});
    });

    $('#loan_id').on('change', function () {
        const option = $(this).find(':selected');
        const loan = option.data('select2-result') || option.data();

        if (!this.value) {
            clearLoanDetails();
            return;
        }

        // Select2 AJAX results may not have been copied to the option yet when
        // its native change event fires. select2:select handles that case.
        if (loan.member_id || loan.member_name || loan.balance !== undefined || loan.schedule_balance !== undefined) {
            updateLoanDetails(loan);
        }
    });

    const existingScheduleItems = $('#loan_id').attr('data-schedule-items');
    if (existingScheduleItems) {
        try {
            loanScheduleItems = JSON.parse(existingScheduleItems);
            updateScheduleBalanceByDate();
        } catch (error) {
            loanScheduleItems = [];
        }
    }

    if ($('#loan_id').val()) {
        $('#loan_id').trigger('change');
    }

    function refreshEarlySettlementQuote() {
        const $early = $('#is_early_settlement');
        const $amount = $('#amount_paid');
        const $quote = $('#settlementQuote');
        const isEarly = $early.is(':checked');

        $amount.prop('readonly', isEarly);
        if (!isEarly) {
            $quote.addClass('d-none').empty();
            return;
        }

        const loanId = $('[name="loan_id"]').val();
        const paymentDate = $('#payment_date').val();
        $quote.removeClass('d-none').text('Calculating settlement amount...');
        if (!loanId || !paymentDate) {
            $quote.text('Select a loan and payment date to calculate the settlement amount.');
            return;
        }

        $.getJSON($early.data('quote-url'), { loan_id: loanId, payment_date: paymentDate })
            .done(function (response) {
                const quote = response.quote;
                $amount.val(Number(quote.settlement_amount).toFixed(2));
                $quote.html(
                    '<strong>Settlement amount: KES ' + Number(quote.settlement_amount).toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '</strong>' +
                    '<div class="small mt-1">Principal KES ' + Number(quote.principal).toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) +
                    ' | Interest due KES ' + Number(quote.interest_due).toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) +
                    ' | Future interest waived KES ' + Number(quote.interest_waived).toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) +
                    ' | Fees KES ' + Number(quote.fees).toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) +
                    ' | Penalties KES ' + Number(quote.penalties).toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + '</div>'
                );
                scheduleOverpaymentQuote();
            })
            .fail(function (xhr) {
                const message = xhr.responseJSON && xhr.responseJSON.message
                    ? xhr.responseJSON.message
                    : 'Could not calculate the settlement. Check the loan and payment date.';
                $quote.text(message);
            });
    }

    let overpaymentQuoteTimer = null;
    let overpaymentQuoteRequest = null;

    function scheduleOverpaymentQuote() {
        clearTimeout(overpaymentQuoteTimer);
        if (overpaymentQuoteRequest) {
            overpaymentQuoteRequest.abort();
            overpaymentQuoteRequest = null;
        }

        const $info = $('#overpaymentInfo');
        const payment = parseFloat($('#amount_paid').val()) || 0;
        const installmentDue = parseFloat($('#next_installment_due').val()) || 0;
        const isEarlySettlement = $('#is_early_settlement').is(':checked');

        if (isEarlySettlement || installmentDue <= 0 || payment <= installmentDue) {
            $info.addClass('d-none').empty();
            return;
        }

        const loanId = $('[name="loan_id"]').val();
        const paymentDate = $('#payment_date').val();
        if (!loanId || !paymentDate) {
            $info.addClass('d-none').empty();
            return;
        }

        $info.removeClass('d-none').text('Calculating repayment allocation...');
        overpaymentQuoteTimer = setTimeout(function () {
            overpaymentQuoteRequest = $.getJSON($info.data('quote-url'), {
                loan_id: loanId,
                amount_paid: payment,
                payment_date: paymentDate
            }).done(function (response) {
                const quote = response.preview;
                const formatMoney = value => Number(value || 0).toLocaleString('en-KE', {
                    minimumFractionDigits: 2,
                    maximumFractionDigits: 2
                });
                const scheduleImpact = quote.schedule_recalculated
                    ? 'The term remains at ' + quote.remaining_installments + ' installments; the revised installment is KES ' + formatMoney(quote.monthly_installment) + '. Revised interest is recognized as each installment falls due.'
                    : 'No future installment schedule was recalculated for this payment.';
                const unallocatedNotice = Number(quote.unallocated) > 0
                    ? '<div class="text-danger mt-1">KES ' + formatMoney(quote.unallocated) + ' remains unallocated and cannot be posted until an overpayment account is configured.</div>'
                    : '';

                $info.html(
                    '<strong>Overpayment preview: KES ' + formatMoney(quote.amount_paid) + '</strong>' +
                    '<div class="small mt-2">Applied to installments due by the payment date: <strong>KES ' + formatMoney(quote.scheduled_installments) + '</strong></div>' +
                    '<div class="small">Penalties: KES ' + formatMoney(quote.penalties) + ' | Interest: KES ' + formatMoney(quote.interest) + ' | Fees: KES ' + formatMoney(quote.fees) + ' | Principal: KES ' + formatMoney(quote.principal) + '</div>' +
                    '<div class="small">Of the principal, KES ' + formatMoney(quote.principal_prepayment) + ' is an extra principal prepayment after due installments are covered.</div>' +
                    '<div class="small mt-1">' + scheduleImpact + '</div>' + unallocatedNotice +
                    '<div class="small mt-2">The payment is applied oldest due installment first: penalties, interest, fees, then principal. This is an installment overpayment, not an early settlement; early settlement uses the separate payoff quote and future-interest waiver.</div>'
                );
            }).fail(function (xhr, status) {
                if (status === 'abort') return;
                const response = xhr.responseJSON || {};
                const errors = response.errors ? Object.values(response.errors).flat() : [];
                $info.text(response.message || errors[0] || 'Could not calculate the repayment allocation preview.');
            }).always(function () {
                overpaymentQuoteRequest = null;
            });
        }, 300);
    }

    $('#is_early_settlement').on('change', refreshEarlySettlementQuote);
    $('#is_early_settlement').on('change', scheduleOverpaymentQuote);
    $('#payment_date').on('change', updateScheduleBalanceByDate);
    $('#payment_date').on('change', refreshEarlySettlementQuote);
    $('#loan_id').on('change', refreshEarlySettlementQuote);
    $('#payment_date').on('change', scheduleOverpaymentQuote);
    $('#loan_id').on('change', scheduleOverpaymentQuote);
    $('#amount_paid').on('input change', scheduleOverpaymentQuote);
    scheduleOverpaymentQuote();
    if ($('#is_early_settlement').is(':checked')) {
        refreshEarlySettlementQuote();
    }


    /*
     * Account credit repayments post to the savings control account, so the
     * cash / bank ledger account only applies to the other methods.
     */
    function toggleDepositAccount() {
        const isCredit = $('#payment_method').val() === 'account_credit';
        $('#depositAccountGroup').toggle(!isCredit);
        $('#deposit_account_id').prop('required', !isCredit);
        if (isCredit) {
            $('#deposit_account_id').val('');
        }
    }
    $('#payment_method').on('change', toggleDepositAccount);
    toggleDepositAccount();

    /*
     * Prevent accidental double submission.
     */
    $('form').on('submit', function () {

        const button = $('#saveBtn');

        if (button.data('submitted')) {
            return false;
        }

        button.data('submitted', true);

        button.prop('disabled', true)
            .html(
                '<i class="fa fa-spinner fa-spin"></i> Saving...'
            );
    });

});
</script>
