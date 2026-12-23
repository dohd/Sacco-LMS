<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\employee\Employee;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportsController extends Controller
{
    public function employeeByDesignation()
    {
        $designations = Employee::selectRaw('job_desig, COUNT(*) as count')
            ->whereNotNull('job_desig')
            ->groupBy('job_desig')
            ->get();

        return view('reports.employee_by_designation', compact('designations'));
    }

    public function employeeBySkillLevel()
    {
        $skillLevels = Employee::selectRaw('education_peak, COUNT(*) as count')
            ->whereNotNull('education_peak')
            ->groupBy('education_peak')
            ->get();

        return view('reports.employee_by_skill_level', compact('skillLevels'));
    }

    public function employeeByWorkCounty()
    {
        $workCounties = Employee::selectRaw('work_county, COUNT(*) as count')
            ->whereNotNull('work_county')
            ->groupBy('work_county')
            ->get();

        return view('reports.employee_by_work_county', compact('workCounties'));
    }

    public function trialBalance(Request $request)
    {
        $this->authorizeReports();
        $asOf = $this->asOf($request);
        $balances = $this->accountBalances($asOf);
        $rows = [];
        $debits = $credits = 0.0;
        foreach ($balances as $account) {
            $net = (float) $account->debit_total - (float) $account->credit_total;
            $debit = max($net, 0);
            $credit = max(-$net, 0);
            $debits += $debit;
            $credits += $credit;
            $rows[] = [
                'code' => $account->code,
                'account' => $account->name,
                'type' => ucfirst($account->account_type),
                'debit' => $debit,
                'credit' => $credit,
            ];
        }

        return $this->report(
            'Trial Balance',
            'Posted journal balances through the selected date. Debits and credits should agree.',
            [
                'code' => 'Code',
                'account' => 'Account',
                'type' => 'Type',
                'debit' => 'Debit',
                'credit' => 'Credit',
            ],
            $rows,
            [
                ['label' => 'Total debits', 'value' => $debits],
                ['label' => 'Total credits', 'value' => $credits],
            ],
            [['name' => 'as_of', 'label' => 'As at', 'type' => 'date', 'value' => $asOf]]
        );
    }

    public function dailyTransactionLog(Request $request)
    {
        $this->authorizeReports();
        $date = $this->singleDate($request, 'date');
        $methods = ['cash', 'mobile_money', 'bank_transfer', 'cheque', 'check_off', 'standing_order', 'post_dated_cheque'];
        $rows = [];
        $savings = DB::table('savings_transactions as t')->join('savings_accounts as a', 'a.id', '=', 't.savings_account_id')
            ->join('members as m', 'm.id', '=', 'a.member_id')->join('savings_products as p', 'p.id', '=', 'a.savings_product_id')
            ->whereDate('t.transaction_date', $date)->where('t.status', 'confirmed')->whereIn('t.payment_method', $methods)
            ->select('t.transaction_date as date', 'm.membership_number', 'm.first_name', 'm.last_name', 'p.name as account', 't.transaction_type as kind', 't.transaction_number as reference', 't.external_reference as external', 't.payment_method as method', 't.direction', 't.amount', 't.status')->get();
        foreach ($savings as $row) $rows[] = $this->dailyRow($row, 'Savings');

        $shares = DB::table('share_transactions as t')->join('share_accounts as a', 'a.id', '=', 't.share_account_id')
            ->join('members as m', 'm.id', '=', 'a.member_id')->join('share_products as p', 'p.id', '=', 'a.share_product_id')
            ->whereDate('t.transaction_date', $date)->where('t.status', 'confirmed')->whereIn('t.payment_method', $methods)
            ->select('t.transaction_date as date', 'm.membership_number', 'm.first_name', 'm.last_name', 'p.name as account', 't.transaction_type as kind', 't.transaction_number as reference', 't.payment_reference as external', 't.payment_method as method', 't.direction', 't.amount', 't.status')->get();
        foreach ($shares as $row) $rows[] = $this->dailyRow($row, 'Shares');

        $repayments = DB::table('loan_repayments as t')->join('members as m', 'm.id', '=', 't.member_id')
            ->whereDate('t.payment_date', $date)->where('t.status', 'confirmed')->whereIn('t.payment_method', $methods)
            ->select('t.payment_date as date', 'm.membership_number', 'm.first_name', 'm.last_name', DB::raw("'Loan repayment' as account"), DB::raw("'repayment' as kind"), 't.repayment_number as reference', 't.transaction_reference as external', 't.payment_method as method', DB::raw("'in' as direction"), 't.amount_paid as amount', 't.status')->get();
        foreach ($repayments as $row) $rows[] = $this->dailyRow($row, 'Loans');

        $disbursements = DB::table('loan_disbursements as t')->join('loans as l', 'l.id', '=', 't.loan_id')->join('members as m', 'm.id', '=', 'l.member_id')
            ->whereDate('t.disbursement_date', $date)->where('t.status', 'processed')->whereIn('t.disbursement_method', $methods)
            ->select('t.disbursement_date as date', 'm.membership_number', 'm.first_name', 'm.last_name', DB::raw("'Loan disbursement' as account"), DB::raw("'disbursement' as kind"), 't.disbursement_number as reference', 't.transaction_reference as external', 't.disbursement_method as method', DB::raw("'out' as direction"), 't.net_amount as amount', 't.status')->get();
        foreach ($disbursements as $row) $rows[] = $this->dailyRow($row, 'Loans');
        usort($rows, function ($a, $b) { return [$a['date'], $a['reference']] <=> [$b['date'], $b['reference']]; });

        $inflow = array_sum(array_column(array_filter($rows, function ($r) { return $r['direction'] === 'In'; }), 'amount'));
        $outflow = array_sum(array_column(array_filter($rows, function ($r) { return $r['direction'] === 'Out'; }), 'amount'));
        return $this->report('Daily Transaction Log', 'Confirmed cash, mobile money, bank, cheque, and check-off movements, including processed loan disbursements.',
            ['date' => 'Date', 'member' => 'Member', 'source' => 'Area', 'account' => 'Product / activity', 'kind' => 'Transaction', 'reference' => 'Reference', 'external' => 'External reference', 'method' => 'Method', 'direction' => 'Flow', 'amount' => 'Amount', 'status' => 'Status'],
            $rows, [['label' => 'Money in', 'value' => $inflow], ['label' => 'Money out', 'value' => $outflow], ['label' => 'Transactions', 'value' => count($rows)]],
            [['name' => 'date', 'label' => 'Date', 'type' => 'date', 'value' => $date]]);
    }

    public function balanceSheet(Request $request)
    {
        $this->authorizeReports();
        $asOf = $this->asOf($request);
        $balances = $this->accountBalances($asOf);
        $rows = [];
        $assets = $liabilities = $equity = $income = $expenses = 0.0;
        foreach ($balances as $account) {
            $netDebit = (float) $account->debit_total - (float) $account->credit_total;
            if ($account->account_type === 'asset') { $amount = $netDebit; $assets += $amount; }
            elseif ($account->account_type === 'liability') { $amount = -$netDebit; $liabilities += $amount; }
            elseif ($account->account_type === 'equity') { $amount = -$netDebit; $equity += $amount; }
            elseif ($account->account_type === 'income') { $income += -$netDebit; continue; }
            else { $expenses += $netDebit; continue; }
            if (abs($amount) > 0.004) $rows[] = ['section' => ucfirst($account->account_type), 'code' => $account->code, 'account' => $account->name, 'amount' => $amount];
        }
        $surplus = $income - $expenses;
        $rows[] = ['section' => 'Equity', 'code' => '', 'account' => 'Current surplus / (deficit)', 'amount' => $surplus];
        return $this->report('Balance Sheet', 'Basic statement of assets, liabilities, and equity. Current surplus includes posted income less expenses through the selected date.',
            ['section' => 'Section', 'code' => 'Code', 'account' => 'Account', 'amount' => 'Amount'], $rows,
            [['label' => 'Total assets', 'value' => $assets], ['label' => 'Liabilities and equity', 'value' => $liabilities + $equity + $surplus], ['label' => 'Current surplus / (deficit)', 'value' => $surplus]],
            [['name' => 'as_of', 'label' => 'As at', 'type' => 'date', 'value' => $asOf]]);
    }

    public function memberStatement(Request $request)
    {
        $this->authorizeReports();
        $currentMember = auth()->user()->hasRoleCode('member')
            ? \App\Models\Memberships\Member::where('user_id', auth()->id())->firstOrFail()
            : null;
        if ($currentMember) {
            $request->merge(['member_id' => $currentMember->id]);
        }
        $request->validate([
            'member_id' => 'nullable|integer|exists:members,id',
            'areas' => 'nullable|array',
            'areas.*' => 'in:shares,loans,savings,dividends',
            'savings_account_id' => 'nullable|integer|exists:savings_accounts,id',
            'share_account_id' => 'nullable|integer|exists:share_accounts,id',
            'loan_id' => 'nullable|integer|exists:loans,id',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
        ]);
        $selectedAreas = array_values(array_unique((array) $request->input('areas', [])));
        $areas = $selectedAreas ?: ['shares', 'loans', 'savings', 'dividends'];
        $areaOptions = ['savings' => 'Savings', 'shares' => 'Shares', 'loans' => 'Loans, repayments and adjustments', 'dividends' => 'Dividends'];
        [$from, $to] = $this->dateRange($request);
        if (Carbon::parse($from)->gt(Carbon::parse($to))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['to' => 'The end date must be on or after the start date.']);
        }
        $memberOptions = $currentMember
            ? [$currentMember->id => $currentMember->membership_number . ' — ' . $currentMember->full_name]
            : [];
        if (!$request->filled('member_id')) {
            return $this->report('Member Statement', 'Choose a member and select activity to include. Leave all activity areas unselected to include savings, shares, loans and loan adjustments, and dividends.',
                ['date' => 'Date', 'area' => 'Area', 'account' => 'Account / product', 'type' => 'Activity', 'reference' => 'Reference', 'direction' => 'Direction', 'amount' => 'Amount', 'running_balance' => 'Running balance', 'settlement' => 'Settlement', 'status' => 'Status'], [], [],
                [['name' => 'member_id', 'label' => 'Member', 'type' => 'select', 'value' => '', 'options' => $memberOptions, 'locked' => (bool) $currentMember],
                    ['name' => 'from', 'label' => 'From', 'type' => 'date', 'value' => $from], ['name' => 'to', 'label' => 'To', 'type' => 'date', 'value' => $to],
                    ['name' => 'areas', 'label' => 'Include activity', 'type' => 'multi_select', 'value' => $request->input('areas', []), 'options' => $areaOptions]]);
        }
        $member = DB::table('members')->where('id', $request->input('member_id'))->first();
        $accountSelections = [
            'savings_account_id' => ['table' => 'savings_accounts', 'area' => 'savings'],
            'share_account_id' => ['table' => 'share_accounts', 'area' => 'shares'],
            'loan_id' => ['table' => 'loans', 'area' => 'loans'],
        ];
        $selectedAccountAreas = [];
        foreach ($accountSelections as $field => $definition) {
            if ($request->filled($field)) {
                $belongsToMember = DB::table($definition['table'])->where('id', $request->input($field))->where('member_id', $member->id)->exists();
                if (!$belongsToMember) {
                    throw \Illuminate\Validation\ValidationException::withMessages([$field => 'Select an account belonging to this member.']);
                }
                $selectedAccountAreas[] = $definition['area'];
            }
        }
        $selectedAreas = array_values(array_unique(array_merge($selectedAreas, $selectedAccountAreas)));
        $areas = $selectedAreas ?: ['shares', 'loans', 'savings', 'dividends'];
        $savingsAccountOptions = DB::table('savings_accounts')->where('member_id', $member->id)->orderBy('account_number')->pluck('account_number', 'id')->all();
        $shareAccountOptions = DB::table('share_accounts')->where('member_id', $member->id)->orderBy('account_number')->pluck('account_number', 'id')->all();
        $loanOptions = DB::table('loans')->where('member_id', $member->id)->orderBy('loan_number')->pluck('loan_number', 'id')->all();
        $rows = [];

        if (in_array('savings', $areas, true)) {
        $savingsAccounts = DB::table('savings_accounts as a')->join('savings_products as p', 'p.id', '=', 'a.savings_product_id')
            ->where('a.member_id', $member->id)->when($request->filled('savings_account_id'), fn ($query) => $query->where('a.id', $request->input('savings_account_id')))
            ->select('a.id', 'a.account_number', 'p.name as product')->get();
        foreach ($savingsAccounts as $account) {
            $previous = DB::table('savings_transactions')->where('savings_account_id', $account->id)
                ->whereRaw("(CASE WHEN transaction_type = 'withdrawal' THEN COALESCE(value_date, transaction_date) ELSE transaction_date END) < ?", [$from])
                ->whereIn('status', ['confirmed', 'reversed'])
                ->orderByRaw("CASE WHEN transaction_type = 'withdrawal' THEN COALESCE(value_date, transaction_date) ELSE transaction_date END DESC")
                ->orderByDesc('id')->first(['running_balance']);
            if ($previous && $previous->running_balance !== null) {
                $rows[] = $this->statementOpeningRow($from, 'Savings', $account->account_number . ' / ' . $account->product, $previous->running_balance);
            }
        }
        $savings = DB::table('savings_transactions as t')->join('savings_accounts as a', 'a.id', '=', 't.savings_account_id')->join('savings_products as p', 'p.id', '=', 'a.savings_product_id')
            ->leftJoin('savings_withdrawals as w', 'w.savings_transaction_id', '=', 't.id')
            ->leftJoin('journal_entries as wr', function ($join) {
                $join->whereRaw("wr.posting_key = CONCAT('savings_withdrawal:', w.id, ':reversed')");
            })
            ->where('a.member_id', $member->id)->when($request->filled('savings_account_id'), fn ($query) => $query->where('a.id', $request->input('savings_account_id')))
            ->whereRaw("(CASE WHEN t.transaction_type = 'withdrawal' THEN COALESCE(t.value_date, t.transaction_date) ELSE t.transaction_date END) BETWEEN ? AND ?", [$from, $to])
            ->whereIn('t.status', ['confirmed', 'reversed'])
            ->selectRaw("CASE WHEN t.transaction_type = 'withdrawal' THEN COALESCE(t.value_date, t.transaction_date) ELSE t.transaction_date END as date, CONCAT(a.account_number, ' / ', p.name) as account, t.transaction_type as type, t.transaction_number as reference, t.direction, t.amount, t.running_balance, t.status, w.status as withdrawal_status, w.paid_at, w.payment_reference, wr.transaction_date as payment_reversed_date")
            ->get();
        foreach ($savings as $row) $rows[] = $this->statementRow($row, 'Savings');
        }

        if (in_array('shares', $areas, true)) {
        $shareAccounts = DB::table('share_accounts as a')->join('share_products as p', 'p.id', '=', 'a.share_product_id')
            ->where('a.member_id', $member->id)->when($request->filled('share_account_id'), fn ($query) => $query->where('a.id', $request->input('share_account_id')))
            ->select('a.id', 'a.account_number', 'p.name as product')->get();
        foreach ($shareAccounts as $account) {
            $previous = DB::table('share_transactions')->where('share_account_id', $account->id)
                ->where('transaction_date', '<', $from)->whereIn('status', ['confirmed', 'reversed'])
                ->orderByDesc('transaction_date')->orderByDesc('id')->first(['running_balance']);
            if ($previous && $previous->running_balance !== null) {
                $rows[] = $this->statementOpeningRow($from, 'Shares', $account->account_number . ' / ' . $account->product, $previous->running_balance);
            }
        }
        $shares = DB::table('share_transactions as t')->join('share_accounts as a', 'a.id', '=', 't.share_account_id')->join('share_products as p', 'p.id', '=', 'a.share_product_id')
            ->where('a.member_id', $member->id)->when($request->filled('share_account_id'), fn ($query) => $query->where('a.id', $request->input('share_account_id')))
            ->whereBetween('t.transaction_date', [$from, $to])->whereIn('t.status', ['confirmed', 'reversed'])
            ->select('t.transaction_date as date', DB::raw("CONCAT(a.account_number, ' / ', p.name) as account"), 't.transaction_type as type', 't.transaction_number as reference', 't.direction', 't.amount', 't.running_balance', 't.status')->get();
        foreach ($shares as $row) $rows[] = $this->statementRow($row, 'Shares');
        }

        if (in_array('dividends', $areas, true)) {
            $dividends = DB::table('dividend_allocations as a')
                ->join('dividend_runs as r', 'r.id', '=', 'a.dividend_run_id')
                ->join('share_accounts as s', 's.id', '=', 'a.share_account_id')
                ->where('a.member_id', $member->id)
                ->when($request->filled('share_account_id'), fn ($query) => $query->where('a.share_account_id', $request->input('share_account_id')))
                ->where('r.status', 'posted')->whereIn('a.status', ['approved', 'paid', 'cancelled'])
                ->where(function ($query) use ($from, $to) {
                    $query->whereRaw('COALESCE(r.declaration_date, r.period_end) BETWEEN ? AND ?', [$from, $to])
                        ->orWhere(function ($payment) use ($from, $to) {
                            $payment->whereNotNull('a.paid_date')->whereBetween('a.paid_date', [$from, $to]);
                        });
                })
                ->selectRaw("COALESCE(r.declaration_date, r.period_end) as date, a.paid_date, a.updated_at, CONCAT(s.account_number, ' / Dividend') as account, COALESCE(a.payment_reference, r.run_number) as reference, a.gross_dividend, a.withholding_tax, a.other_deductions, a.net_dividend, a.status")
                ->get();
            foreach ($dividends as $row) {
                $netDividend = round((float) $row->net_dividend, 2);
                if ($row->date >= $from && $row->date <= $to) {
                    $rows[] = ['date' => $row->date, 'area' => 'Dividends', 'account' => $row->account, 'type' => 'Dividend declared (net payable)',
                        'reference' => $row->reference . ' / declaration', 'direction' => 'In to member', 'amount' => $netDividend,
                        'running_balance' => null, 'status' => 'Posted'];
                }
                if ($row->paid_date && $row->paid_date >= $from && $row->paid_date <= $to) {
                    $rows[] = ['date' => $row->paid_date, 'area' => 'Dividends', 'account' => $row->account, 'type' => 'Dividend paid',
                        'reference' => $row->reference . ' / payment', 'direction' => 'Out from member', 'amount' => $netDividend,
                        'running_balance' => null, 'status' => 'Paid'];
                }
                if ($row->status === 'cancelled' && $row->paid_date && substr((string) $row->updated_at, 0, 10) >= $from && substr((string) $row->updated_at, 0, 10) <= $to) {
                    $rows[] = ['date' => substr((string) $row->updated_at, 0, 10), 'area' => 'Dividends', 'account' => $row->account, 'type' => 'Dividend payment reversal',
                        'reference' => $row->reference . ' / reversal', 'direction' => 'In to member', 'amount' => $netDividend,
                        'running_balance' => null, 'status' => 'Confirmed'];
                }
            }
        }

        if (in_array('loans', $areas, true)) {
            // Rebuild loan activity from posted receivable journal lines. This
            // includes pilot opening balances and keeps original/reversal entry
            // pairs net neutral because both headers remain in the ledger.
            $rows = array_values(array_filter($rows, fn ($row) => $row['area'] !== 'Loans'));
            $loans = DB::table('loans as l')
                ->join('loan_applications as a', 'a.id', '=', 'l.loan_application_id')
                ->join('loan_products as p', 'p.id', '=', 'a.loan_product_id')
                ->where('l.member_id', $member->id)
                ->when($request->filled('loan_id'), fn ($query) => $query->where('l.id', $request->input('loan_id')))
                ->select('l.id', 'l.loan_number', 'p.loan_principal_account_id', 'p.interest_receivable_account_id',
                    'p.fee_receivable_account_id', 'p.penalty_receivable_account_id')->get();

            foreach ($loans as $loan) {
                $receivableAccountIds = array_values(array_filter([
                    $loan->loan_principal_account_id, $loan->interest_receivable_account_id,
                    $loan->fee_receivable_account_id, $loan->penalty_receivable_account_id,
                ]));
                if (!$receivableAccountIds) continue;

                $journalBalanceQuery = DB::table('journal_entries as e')
                    ->join('journal_entry_lines as jl', 'jl.journal_entry_id', '=', 'e.id')
                    ->where('jl.loan_id', $loan->id)->whereIn('jl.chart_of_account_id', $receivableAccountIds)
                    ->whereIn('e.status', ['posted', 'reversed']);

                $priorJournalBalance = (float) (clone $journalBalanceQuery)
                    ->where('e.transaction_date', '<', $from)->sum(DB::raw('jl.debit - jl.credit'));

                $priorPendingScheduleChange = 0.0;
                $priorRepayments = DB::table('loan_repayments')->where('loan_id', $loan->id)
                    ->where('status', 'confirmed')->where('payment_date', '<', $from)
                    ->get(['schedule_recalculation_snapshot']);
                foreach ($priorRepayments as $priorRepayment) {
                    $snapshot = is_array($priorRepayment->schedule_recalculation_snapshot)
                        ? $priorRepayment->schedule_recalculation_snapshot
                        : (json_decode($priorRepayment->schedule_recalculation_snapshot ?: '[]', true) ?: []);
                    $scheduleIds = array_values(array_filter((array) data_get($snapshot, 'created_schedule_ids', [])));
                    if ($scheduleIds) {
                        $priorPendingScheduleChange += (float) DB::table('loan_repayment_schedules')
                            ->whereIn('id', $scheduleIds)->whereNull('interest_adjustment_posted_on')
                            ->sum('interest_adjustment_amount');
                    }
                }
                $openingBalance = round($priorJournalBalance + $priorPendingScheduleChange, 2);
                if (abs($openingBalance) >= 0.01) {
                    $rows[] = $this->statementOpeningRow($from, 'Loans', 'Loan ' . $loan->loan_number, $openingBalance);
                }

                $loanEvents = (clone $journalBalanceQuery)->whereBetween('e.transaction_date', [$from, $to])
                    ->select('e.id', 'e.reversal_of_id', 'e.transaction_date as date', 'e.event_type as type', 'e.reference_number as reference', 'e.status')
                    ->selectRaw('SUM(jl.debit - jl.credit) as balance_change')
                    ->groupBy('e.id', 'e.reversal_of_id', 'e.transaction_date', 'e.event_type', 'e.reference_number', 'e.status')->get();
                $eventsById = $loanEvents->keyBy('id');
                $cancelledJournalPairs = [];
                foreach ($loanEvents as $event) {
                    if (!$event->reversal_of_id || !$eventsById->has($event->reversal_of_id)) continue;
                    $original = $eventsById->get($event->reversal_of_id);
                    if (abs(round((float) $original->balance_change + (float) $event->balance_change, 2)) < 0.01) {
                        $cancelledJournalPairs[$event->id] = true;
                        $cancelledJournalPairs[$original->id] = true;
                    }
                }
                foreach ($loanEvents as $event) {
                    // When both sides of a reversal fall inside this report range,
                    // they cancel completely and add no useful member activity.
                    if (isset($cancelledJournalPairs[$event->id])) continue;
                    $change = round((float) $event->balance_change, 2);
                    if (abs($change) < 0.01) continue;
                    $rows[] = ['date' => $event->date, 'area' => 'Loans', 'account' => 'Loan ' . $loan->loan_number,
                        'type' => $event->type, 'reference' => $event->reference ?: '—',
                        'direction' => $change > 0 ? 'Increase to loan balance' : 'Decrease to loan balance',
                        'amount' => abs($change), 'running_balance' => null, 'status' => ucfirst($event->status)];
                }

                // Overpayment recalculations affect the loan card immediately;
                // their journal entries are deferred until revised installment dates.
                $repayments = DB::table('loan_repayments')->where('loan_id', $loan->id)
                    ->where('status', 'confirmed')->whereBetween('payment_date', [$from, $to])
                    ->get(['payment_date', 'repayment_number', 'schedule_recalculation_snapshot']);
                foreach ($repayments as $repayment) {
                    $snapshot = is_array($repayment->schedule_recalculation_snapshot)
                        ? $repayment->schedule_recalculation_snapshot
                        : (json_decode($repayment->schedule_recalculation_snapshot ?: '[]', true) ?: []);
                    $scheduleIds = array_values(array_filter((array) data_get($snapshot, 'created_schedule_ids', [])));
                    if (!$scheduleIds) continue;
                    $scheduleChange = round((float) DB::table('loan_repayment_schedules')->whereIn('id', $scheduleIds)
                        ->whereNull('interest_adjustment_posted_on')->sum('interest_adjustment_amount'), 2);
                    if (abs($scheduleChange) < 0.01) continue;
                    $rows[] = ['date' => $repayment->payment_date, 'area' => 'Loans', 'account' => 'Loan ' . $loan->loan_number,
                        'type' => 'schedule_interest_adjustment', 'reference' => $repayment->repayment_number . ' / revised schedule',
                        'direction' => $scheduleChange > 0 ? 'Increase to loan balance' : 'Decrease to loan balance',
                        'amount' => abs($scheduleChange), 'running_balance' => null, 'status' => 'Confirmed'];
                }
            }
        }

        usort($rows, function ($a, $b) {
            return [$a['date'], $a['type'] === 'Balance b/f' ? 0 : 1, $a['reference']]
                <=> [$b['date'], $b['type'] === 'Balance b/f' ? 0 : 1, $b['reference']];
        });
        $runningBalances = [];
        foreach ($rows as &$row) {
            $balanceKey = $row['area'] . '|' . $row['account'];
            if ($row['type'] === 'Balance b/f') {
                $runningBalances[$balanceKey] = $row['running_balance'];
                continue;
            }
            $direction = strtolower($row['direction']);
            $delta = in_array($direction, ['credit', 'in', 'in to member'], true)
                ? (float) $row['amount']
                : (in_array($direction, ['debit', 'out', 'out from member', 'decrease to loan balance'], true)
                    ? -(float) $row['amount']
                    : (in_array($direction, ['increase to loan balance'], true) ? (float) $row['amount'] : 0.0));
            $runningBalances[$balanceKey] = round(($runningBalances[$balanceKey] ?? 0) + $delta, 2);
            $row['running_balance'] = $runningBalances[$balanceKey];
        }
        unset($row);

        $summary = [];
        if (in_array('savings', $areas, true)) $summary[] = ['label' => 'Current savings balance', 'value' => (float) DB::table('savings_accounts')->where('member_id', $member->id)->when($request->filled('savings_account_id'), fn ($query) => $query->where('id', $request->input('savings_account_id')))->sum('ledger_balance')];
        if (in_array('shares', $areas, true)) $summary[] = ['label' => 'Current shares balance', 'value' => (float) DB::table('share_accounts')->where('member_id', $member->id)->when($request->filled('share_account_id'), fn ($query) => $query->where('id', $request->input('share_account_id')))->sum('share_balance')];
        if (in_array('loans', $areas, true)) $summary[] = ['label' => 'Current loan outstanding', 'value' => (float) DB::table('loans')->where('member_id', $member->id)->when($request->filled('loan_id'), fn ($query) => $query->where('id', $request->input('loan_id')))->sum('total_outstanding_balance')];

        return $this->report('Member Statement', 'Balance b/f appears when a prior balance exists. Savings and share reversals show both the original transaction and its reversing movement. Dividend balances show net allocations declared, payments, and payment reversals by share account. Loan balances include receivable journal movements, reversal pairs and pending schedule interest changes reflected in the loan balance. Account numbers identify each savings or share ledger.',
            ['date' => 'Date', 'area' => 'Area', 'account' => 'Account / product', 'type' => 'Activity', 'reference' => 'Reference', 'direction' => 'Direction', 'amount' => 'Amount', 'running_balance' => 'Running balance', 'settlement' => 'Settlement', 'status' => 'Status'], $rows,
            $summary,
            [['name' => 'member_id', 'label' => 'Member', 'type' => 'select', 'value' => $member->id, 'options' => $memberOptions, 'locked' => (bool) $currentMember],
                ['name' => 'from', 'label' => 'From', 'type' => 'date', 'value' => $from],
                ['name' => 'to', 'label' => 'To', 'type' => 'date', 'value' => $to],
                ['name' => 'areas', 'label' => 'Include activity', 'type' => 'multi_select', 'value' => $selectedAreas, 'options' => $areaOptions],
                ['name' => 'savings_account_id', 'label' => 'Savings account', 'type' => 'select', 'visible_for_area' => 'savings', 'value' => $request->input('savings_account_id'), 'options' => ['' => 'All savings accounts'] + $savingsAccountOptions],
                ['name' => 'share_account_id', 'label' => 'Share account', 'type' => 'select', 'visible_for_area' => 'shares,dividends', 'value' => $request->input('share_account_id'), 'options' => ['' => 'All share accounts'] + $shareAccountOptions],
                ['name' => 'loan_id', 'label' => 'Loan account', 'type' => 'select', 'visible_for_area' => 'loans', 'value' => $request->input('loan_id'), 'options' => ['' => 'All loans'] + $loanOptions]]);
    }

    public function memberListing(Request $request)
    {
        $this->authorizeReports();
        $request->validate(['status' => 'nullable|in:active,dormant,suspended,withdrawn,deceased,closed']);
        $query = DB::table('members as m')->leftJoin('member_applications as a', 'a.id', '=', 'm.member_application_id')
            ->select('m.membership_number', 'm.import_membership_number', 'm.first_name', 'm.middle_name', 'm.last_name', 'm.phone', 'm.email', 'm.admission_date', 'm.status', 'm.kyc_status');
        if ($request->filled('status')) $query->where('m.status', $request->input('status'));
        $rows = $query->orderBy('m.membership_number')->get()->map(function ($m) {
            return ['number' => $m->membership_number, 'import_number' => $m->import_membership_number ?: '—', 'name' => trim(implode(' ', array_filter([$m->first_name, $m->middle_name, $m->last_name]))), 'phone' => $m->phone, 'email' => $m->email,
                'admission' => $m->admission_date ?: '—', 'status' => ucfirst($m->status), 'kyc' => ucfirst($m->kyc_status ?: 'complete')];
        })->all();
        return $this->report('Member Listing', 'Membership register by current status, including KYC review state.',
            ['number' => 'Membership number', 'import_number' => 'Import membership number', 'name' => 'Member', 'phone' => 'Phone', 'email' => 'Email', 'admission' => 'Admission date', 'status' => 'Member status', 'kyc' => 'KYC status'], $rows,
            [['label' => 'Members', 'value' => count($rows)]],
            [['name' => 'status', 'label' => 'Status', 'type' => 'select', 'value' => $request->input('status'), 'options' => ['' => 'All statuses', 'active' => 'Active', 'dormant' => 'Dormant', 'suspended' => 'Suspended', 'withdrawn' => 'Withdrawn', 'deceased' => 'Deceased', 'closed' => 'Closed']]]);
    }

    public function savingsSummary()
    {
        $this->authorizeReports();
        $rows = [];
        $savings = DB::table('savings_accounts as a')->join('savings_products as p', 'p.id', '=', 'a.savings_product_id')
            ->select('p.name as product', DB::raw("'Savings' as type"), DB::raw('COUNT(a.id) as accounts'), DB::raw('SUM(a.ledger_balance) as balance'))
            ->where('a.status', '!=', 'closed')->groupBy('p.id', 'p.name')->get();
        foreach ($savings as $row) $rows[] = ['type' => $row->type, 'product' => $row->product, 'accounts' => (int) $row->accounts, 'balance' => (float) $row->balance];
        $shares = DB::table('share_accounts as a')->join('share_products as p', 'p.id', '=', 'a.share_product_id')
            ->select('p.name as product', DB::raw("'Shares' as type"), DB::raw('COUNT(a.id) as accounts'), DB::raw('SUM(a.share_balance) as balance'))
            ->where('a.status', '!=', 'closed')->groupBy('p.id', 'p.name')->get();
        foreach ($shares as $row) $rows[] = ['type' => $row->type, 'product' => $row->product, 'accounts' => (int) $row->accounts, 'balance' => (float) $row->balance];
        usort($rows, function ($a, $b) { return [$a['type'], $a['product']] <=> [$b['type'], $b['product']]; });
        return $this->report('Product-Wise Savings Summary', 'Current active and frozen member savings and share balances grouped by product.',
            ['type' => 'Account type', 'product' => 'Product', 'accounts' => 'Open accounts', 'balance' => 'Total balance'], $rows,
            [['label' => 'Total balances', 'value' => array_sum(array_column($rows, 'balance'))], ['label' => 'Accounts', 'value' => array_sum(array_column($rows, 'accounts'))]]);
    }

    public function loanDisbursals(Request $request)
    {
        $this->authorizeReports();
        [$from, $to] = $this->dateRange($request);
        $rows = DB::table('loan_disbursements as d')->join('loans as l', 'l.id', '=', 'd.loan_id')->join('members as m', 'm.id', '=', 'l.member_id')
            ->whereBetween('d.disbursement_date', [$from, $to])->where('d.status', 'processed')
            ->select('d.disbursement_date', 'd.disbursement_number', 'm.membership_number', 'm.first_name', 'm.last_name', 'l.loan_number', 'd.gross_amount', 'd.deductions_amount', 'd.net_amount', 'd.disbursement_method', 'd.transaction_reference')
            ->orderBy('d.disbursement_date')->orderBy('d.disbursement_number')->get()->map(function ($d) {
                return ['date' => $d->disbursement_date, 'number' => $d->disbursement_number, 'member' => $d->membership_number . ' — ' . trim($d->first_name . ' ' . $d->last_name), 'loan' => $d->loan_number,
                    'gross' => (float) $d->gross_amount, 'deductions' => (float) $d->deductions_amount, 'net' => (float) $d->net_amount, 'method' => ucfirst(str_replace('_', ' ', $d->disbursement_method)), 'reference' => $d->transaction_reference];
            })->all();
        return $this->report('Loan Disbursal Report', 'Processed loan releases in the selected period. Reversed and incomplete disbursements are excluded.',
            ['date' => 'Date', 'number' => 'Disbursement', 'member' => 'Member', 'loan' => 'Loan', 'gross' => 'Gross', 'deductions' => 'Deductions', 'net' => 'Net paid', 'method' => 'Method', 'reference' => 'External reference'], $rows,
            [['label' => 'Gross disbursed', 'value' => array_sum(array_column($rows, 'gross'))], ['label' => 'Net paid', 'value' => array_sum(array_column($rows, 'net'))], ['label' => 'Disbursements', 'value' => count($rows)]],
            [['name' => 'from', 'label' => 'From', 'type' => 'date', 'value' => $from], ['name' => 'to', 'label' => 'To', 'type' => 'date', 'value' => $to]]);
    }

    public function loanAging(Request $request)
    {
        $this->authorizeReports();
        $asOf = $this->asOf($request);
        $overdue = DB::table('loan_repayment_schedules')->where('outstanding_amount', '>', 0)->whereDate('due_date', '<', $asOf)
            ->select('loan_id', DB::raw('MIN(due_date) as oldest_due'), DB::raw('SUM(outstanding_amount) as overdue_amount'))->groupBy('loan_id')->get()->keyBy('loan_id');
        $loans = DB::table('loans as l')->join('members as m', 'm.id', '=', 'l.member_id')->whereIn('l.id', $overdue->keys())
            ->whereIn('l.status', ['active', 'in_arrears', 'restructured'])
            ->select('l.id', 'l.loan_number', 'l.status', 'l.total_outstanding_balance', 'm.membership_number', 'm.first_name', 'm.last_name')->get();
        $buckets = ['1–30 days' => ['count' => 0, 'balance' => 0.0, 'overdue' => 0.0], '31–60 days' => ['count' => 0, 'balance' => 0.0, 'overdue' => 0.0], '61–90 days' => ['count' => 0, 'balance' => 0.0, 'overdue' => 0.0], '90+ days' => ['count' => 0, 'balance' => 0.0, 'overdue' => 0.0]];
        $rows = [];
        foreach ($loans as $loan) {
            $due = $overdue[$loan->id];
            $days = Carbon::parse($due->oldest_due)->diffInDays(Carbon::parse($asOf));
            $bucket = $days <= 30 ? '1–30 days' : ($days <= 60 ? '31–60 days' : ($days <= 90 ? '61–90 days' : '90+ days'));
            $balance = (float) $loan->total_outstanding_balance;
            $amountOverdue = (float) $due->overdue_amount;
            $buckets[$bucket]['count']++;
            $buckets[$bucket]['balance'] += $balance;
            $buckets[$bucket]['overdue'] += $amountOverdue;
            $rows[] = ['member' => $loan->membership_number . ' — ' . trim($loan->first_name . ' ' . $loan->last_name), 'loan' => $loan->loan_number, 'status' => ucfirst(str_replace('_', ' ', $loan->status)),
                'oldest_due' => $due->oldest_due, 'days' => $days, 'bucket' => $bucket, 'overdue' => $amountOverdue, 'exposure' => $balance];
        }
        $portfolio = (float) DB::table('loans')->whereIn('status', ['active', 'in_arrears', 'restructured'])->sum('total_outstanding_balance');
        $atRisk = array_sum(array_column($buckets, 'balance'));
        return $this->report('Loan Aging & Portfolio at Risk', 'A loan is assigned to the bucket of its oldest unpaid installment. PAR exposure uses the full outstanding loan balance; overdue installment amounts are shown separately.',
            ['member' => 'Member', 'loan' => 'Loan', 'status' => 'Status', 'oldest_due' => 'Oldest unpaid due', 'days' => 'Days overdue', 'bucket' => 'Aging bucket', 'overdue' => 'Overdue installments', 'exposure' => 'Loan exposure'], $rows,
            [['label' => 'Portfolio at risk', 'value' => $atRisk], ['label' => 'Active portfolio', 'value' => $portfolio], ['label' => 'PAR', 'value' => $portfolio > 0 ? ($atRisk / $portfolio * 100) : 0, 'suffix' => '%']],
            [['name' => 'as_of', 'label' => 'As at', 'type' => 'date', 'value' => $asOf]], $buckets);
    }

    public function repaymentScheduleVsActual(Request $request)
    {
        $this->authorizeReports();
        [$from, $to] = $this->dateRange($request);
        $rows = DB::table('loan_repayment_schedules as s')->join('loans as l', 'l.id', '=', 's.loan_id')->join('members as m', 'm.id', '=', 's.member_id')
            ->whereBetween('s.due_date', [$from, $to])->where('s.status', '!=', 'waived')
            ->select('s.due_date', 'm.membership_number', 'm.first_name', 'm.last_name', 'l.loan_number', 's.installment_number', 's.total_due', 's.total_paid', 's.outstanding_amount', 's.status')
            ->orderBy('s.due_date')->orderBy('l.loan_number')->orderBy('s.installment_number')->get()->map(function ($s) {
                return ['due' => $s->due_date, 'member' => $s->membership_number . ' — ' . trim($s->first_name . ' ' . $s->last_name), 'loan' => $s->loan_number, 'installment' => $s->installment_number,
                    'scheduled' => (float) $s->total_due, 'actual' => (float) $s->total_paid, 'variance' => (float) $s->total_due - (float) $s->total_paid, 'outstanding' => (float) $s->outstanding_amount, 'status' => ucfirst($s->status)];
            })->all();
        return $this->report('Repayment Schedule vs. Actual', 'Scheduled installments by due date compared with amounts allocated to those schedules.',
            ['due' => 'Due date', 'member' => 'Member', 'loan' => 'Loan', 'installment' => 'Installment', 'scheduled' => 'Scheduled', 'actual' => 'Actual paid', 'variance' => 'Unpaid variance', 'outstanding' => 'Outstanding', 'status' => 'Status'], $rows,
            [['label' => 'Scheduled', 'value' => array_sum(array_column($rows, 'scheduled'))], ['label' => 'Actual allocated', 'value' => array_sum(array_column($rows, 'actual'))], ['label' => 'Unpaid variance', 'value' => array_sum(array_column($rows, 'variance'))]],
            [['name' => 'from', 'label' => 'From', 'type' => 'date', 'value' => $from], ['name' => 'to', 'label' => 'To', 'type' => 'date', 'value' => $to]]);
    }

    private function authorizeReports(): void
    {
        abort_unless(userCan('view-reports'), 403);
    }

    private function accountBalances(string $asOf)
    {
        return DB::table('journal_entry_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->join('chart_of_accounts as c', 'c.id', '=', 'l.chart_of_account_id')->whereIn('j.status', ['posted', 'reversed'])->whereDate('j.transaction_date', '<=', $asOf)
            ->select('c.id', 'c.code', 'c.name', 'c.account_type', DB::raw('SUM(l.debit) as debit_total'), DB::raw('SUM(l.credit) as credit_total'))
            ->groupBy('c.id', 'c.code', 'c.name', 'c.account_type')->orderBy('c.code')->get();
    }

    private function asOf(Request $request): string
    {
        $request->validate(['as_of' => 'nullable|date_format:Y-m-d']);
        return $request->input('as_of') ?: now()->toDateString();
    }

    private function singleDate(Request $request, string $key): string
    {
        $request->validate([$key => 'nullable|date_format:Y-m-d']);
        return $request->input($key) ?: now()->toDateString();
    }

    private function dateRange(Request $request): array
    {
        $request->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d']);
        $from = $request->input('from') ?: now()->startOfMonth()->toDateString();
        $to = $request->input('to') ?: now()->toDateString();
        if ($from > $to) abort(422, 'The start date must be on or before the end date.');
        return [$from, $to];
    }

    private function dailyRow($row, string $area): array
    {
        return ['date' => $row->date, 'member' => $row->membership_number . ' — ' . trim($row->first_name . ' ' . $row->last_name), 'source' => $area, 'account' => $row->account,
            'kind' => ucfirst(str_replace('_', ' ', $row->kind)), 'reference' => $row->reference, 'external' => $row->external ?: '—', 'method' => ucfirst(str_replace('_', ' ', $row->method)),
            'direction' => in_array($row->direction, ['credit', 'in'], true) ? 'In' : 'Out', 'amount' => (float) $row->amount, 'status' => ucfirst($row->status)];
    }

    private function statementRow($row, string $area): array
    {
        $runningBalance = $row->status === 'reversed' ? null : ($row->running_balance ?? null);
        $settlement = '—';
        if ($area === 'Savings' && strtolower((string) ($row->type ?? '')) === 'withdrawal') {
            $settlement = strtolower((string) ($row->withdrawal_status ?? '')) === 'paid'
                ? 'Paid ' . ($row->paid_at ? Carbon::parse($row->paid_at)->toDateString() : '—') . (!empty($row->payment_reference) ? ' / ' . $row->payment_reference : '')
                : (in_array(strtolower((string) ($row->withdrawal_status ?? '')), ['approved', 'pending_payment'], true)
                    ? 'Approved; awaiting payout'
                    : ucfirst((string) ($row->withdrawal_status ?? 'Confirmed')));
            if (!empty($row->payment_reversed_date)) {
                $settlement .= '; payout reversed ' . Carbon::parse($row->payment_reversed_date)->toDateString();
            }
        }
        return ['date' => $row->date, 'area' => $area, 'account' => $row->account, 'type' => ucfirst(str_replace('_', ' ', $row->type)), 'reference' => $row->reference,
            'direction' => $area === 'Loans' && !in_array(strtolower((string) $row->direction), ['increase to loan balance', 'decrease to loan balance'], true)
                ? ($row->type === 'disbursement' ? 'In to member' : 'Out from member')
                : ucfirst($row->direction),
            'amount' => (float) $row->amount, 'running_balance' => $runningBalance, 'settlement' => $settlement, 'status' => ucfirst($row->status)];
    }

    private function statementOpeningRow(string $date, string $area, string $account, $balance): array
    {
        return ['date' => $date, 'area' => $area, 'account' => $account, 'type' => 'Balance b/f', 'reference' => 'Opening balance',
            'direction' => '—', 'amount' => null, 'running_balance' => $balance, 'settlement' => '—', 'status' => 'Brought forward'];
    }

    private function report(string $title, string $description, array $columns, array $rows, array $summary = [], array $filters = [], array $groups = [])
    {
        return view('reports.report', compact('title', 'description', 'columns', 'rows', 'summary', 'filters', 'groups'));
    }
}
