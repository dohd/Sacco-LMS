<script>
$(document).ready(function () {

    /*
     * Hide all conditional payment fields.
     */
    $('.payment-field').hide();


    /*
     * Format currency.
     */
    function formatCurrency(value) {

        value = parseFloat(value) || 0;

        return 'KES ' + value.toLocaleString('en-KE', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
    }


    /*
     * Update account information.
     */
    function updateAccountInformation() {

        var selected = $('#savings_account_id option:selected');

        var balance = parseFloat(selected.data('balance')) || 0;
        var product = selected.data('product') || '—';

        var productType = selected.data('product_type') || '';
        var penaltyRate = parseFloat(selected.data('premature_penalty_percentage')) || 0;
        var matured = String(selected.data('fixed_deposit_matured')) === 'true' || selected.data('fixed_deposit_matured') === 1;
        $('#withdrawalPolicyNote').text(productType === 'fixed_deposit'
            ? (matured ? 'Matured fixed deposit: no premature penalty is estimated.' : 'Unmatured fixed deposit: estimated penalty applies to the locked principal portion at ' + penaltyRate + '%.')
            : 'Standard savings withdrawal: no premature withdrawal penalty.');
        $('#available_balance').text(formatCurrency(balance));
        $('#summaryBalance').text(formatCurrency(balance));
        $('#savings_product').text(product);

        updateSummary();

    }


    /*
     * Update withdrawal summary.
     */
    function updateSummary() {

        var selected = $('#savings_account_id option:selected');
        var balance = parseFloat(selected.data('balance')) || 0;

        var amount = parseFloat($('#amount').val()) || 0;

        var penaltyRate = parseFloat(selected.data('premature_penalty_percentage')) || 0;
        var isFixedDeposit = (selected.data('product_type') || '') === 'fixed_deposit';
        var matured = String(selected.data('fixed_deposit_matured')) === 'true' || selected.data('fixed_deposit_matured') === 1;
        var allowsPremature = String(selected.data('premature_withdrawal_allowed')) === 'true' || selected.data('premature_withdrawal_allowed') === 1;
        var ledgerBalance = parseFloat(selected.data('ledger_balance')) || balance;
        var heldBalance = parseFloat(selected.data('held_balance')) || 0;
        var maxAmount = isFixedDeposit && !matured && allowsPremature ? Math.max(0, ledgerBalance - heldBalance) : balance;
        var remaining = balance - Math.min(amount, balance);
        var penalty = isFixedDeposit && !matured ? Math.max(0, amount - balance) * penaltyRate / 100 : 0;

        $('#summaryAmount').text(formatCurrency(amount));
        $('#summaryPenalty').text(formatCurrency(penalty));
        $('#summaryNet').text(formatCurrency(Math.max(0, amount - penalty)));

        if (amount > maxAmount) {

            $('#summaryRemaining')
                .text(formatCurrency(remaining))
                .removeClass('text-success')
                .addClass('text-danger');

            $('#balanceWarning')
                .removeClass('d-none')
                .text(
                    'Withdrawal amount exceeds the amount permitted by this product\'s withdrawal rules.'
                );

            $('#amount').addClass('is-invalid');

            $('#submitBtn').prop('disabled', true);

        } else {

            $('#summaryRemaining')
                .text(formatCurrency(remaining))
                .removeClass('text-danger')
                .addClass('text-success');

            $('#balanceWarning')
                .addClass('d-none')
                .text('');

            $('#amount').removeClass('is-invalid');

            $('#submitBtn').prop('disabled', false);
        }

    }


    /*
     * Account selection.
     */
    bindSelect2ValueChange($('#savings_account_id'), function () {
        updateAccountInformation();
    });


    /*
     * Amount changes.
     */
    $('#amount').on('input change', function () {
        updateSummary();
    });


    /*
     * Payment method.
     */
    $('#payment_method').on('change', function () {

        var method = $(this).val();

        $('.payment-field').hide();

        /*
         * Clear conditional fields.
         */
        $('#mobile_money_number').prop('required', false);
        $('#bank_account_number').prop('required', false);
        $('#bank_name').prop('required', false);
        $('#cheque_number').prop('required', false);

        if (method === 'mobile_money') {

            $('#mobileMoneyField').show();

            $('#mobile_money_number')
                .prop('required', true);

        }

        if (method === 'bank_transfer') {

            $('#bankAccountField').show();
            $('#bankNameField').show();

            $('#bank_account_number')
                .prop('required', true);

            $('#bank_name')
                .prop('required', true);

        }

        if (method === 'cheque') {

            $('#chequeField').show();

            $('#cheque_number')
                .prop('required', true);

        }

    });


    /*
     * Form submission.
     */
    $('#withdrawalForm').on('submit', function (e) {

        var balance = parseFloat(
            $('#savings_account_id option:selected').data('balance')
        ) || 0;

        var amount = parseFloat($('#amount').val()) || 0;

        if (!$('#savings_account_id').val()) {

            e.preventDefault();

            alert('Please select a savings account.');

            return;
        }

        if (amount <= 0) {

            e.preventDefault();

            alert('Please enter a valid withdrawal amount.');

            return;
        }

        if (amount > balance) {

            e.preventDefault();

            alert('Withdrawal amount exceeds the available savings balance.');

            return;
        }

        $('#submitBtn')
            .prop('disabled', true)
            .html(
                '<span class="spinner-border spinner-border-sm me-1"></span>' +
                'Submitting...'
            );

    });


    /*
     * Initialize existing values after validation error.
     */
    updateAccountInformation();

    $('#payment_method').trigger('change');

});
</script>
