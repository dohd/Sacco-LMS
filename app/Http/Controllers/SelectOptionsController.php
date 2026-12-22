<?php

namespace App\Http\Controllers;

use App\Models\Accounting\ChartOfAccount;
use App\Models\LoanApplications\Loan;
use App\Models\LoanApplications\LoanProduct;
use App\Models\Memberships\Member;
use App\Models\Savings\SavingsAccount;
use App\Models\Savings\SavingsProduct;
use App\Models\Shares\ShareAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SelectOptionsController extends Controller
{
    public function __invoke(Request $request, string $type)
    {
        abort_unless(in_array($type, ['members', 'loan-products', 'loans', 'savings-accounts', 'share-accounts', 'accounts', 'savings-products', 'share-products'], true), 404);
        $permissions = [
            'members' => ['view-own-loan', 'apply-for-loan', 'review-loan', 'approve-loan', 'manage-loan-applications', 'manage-guarantors', 'manage-savings-accounts', 'create-savings-transaction', 'request-savings-withdrawal', 'manage-share-accounts', 'manage-memberships', 'manage-nominations', 'create-nomination', 'view-reports'],
            'loan-products' => ['view-own-loan', 'apply-for-loan', 'review-loan', 'approve-loan'],
            'loans' => ['view-own-loan', 'confirm-repayment', 'review-loan', 'manage-loan-applications', 'approve-loan'],
            'savings-accounts' => ['view-own-savings', 'manage-savings-accounts', 'create-savings-transaction', 'confirm-savings-transaction', 'request-savings-withdrawal', 'approve-savings-withdrawal'],
            'share-accounts' => ['view-own-shares', 'manage-share-accounts', 'confirm-share-transaction', 'manage-dividends'],
            'accounts' => ['manage-journals', 'manage-savings-accounts', 'manage-loan-products', 'manage-savings-products', 'manage-share-products', 'confirm-savings-transaction', 'approve-savings-withdrawal'],
            'savings-products' => ['manage-savings-accounts', 'create-savings-transaction', 'request-savings-withdrawal'],
            'share-products' => ['manage-share-accounts', 'confirm-share-transaction'],
        ];
        $allowed = auth()->user()->hasRoleCode('member') && in_array($type, ['members', 'loan-products', 'loans', 'savings-accounts'], true);
        foreach ($permissions[$type] as $permission) {
            $allowed = $allowed || $this->hasSaccoPermission($permission);
        }
        abort_unless($allowed, 403);

        $term = trim((string) $request->input('q', ''));
        $id = $request->input('id');
        $page = max(1, (int) $request->input('page', 1));
        $offset = ($id || $term === '') ? 0 : ($page - 1) * 25;
        $limit = $id ? 1 : ($term === '' ? 6 : 26);

        switch ($type) {
            case 'members':
                $query = Member::whereNull('deleted_at');
                if ($request->filled('exclude_member_id')) $query->where('id', '!=', $request->input('exclude_member_id'));
                if ($id) $query->whereKey($id);
                elseif ($term !== '') $query->where(function ($q) use ($term) {
                    $q->where('membership_number', 'like', "{$term}%")
                        ->orWhere('import_membership_number', 'like', "{$term}%")
                        ->orWhere('first_name', 'like', "{$term}%")
                        ->orWhere('middle_name', 'like', "{$term}%")
                        ->orWhere('last_name', 'like', "{$term}%")
                        ->orWhere('phone', 'like', "{$term}%")
                        ->orWhere('national_id', 'like', "{$term}%");
                });
                $rows = $query->orderByDesc('id')->skip($offset)->limit($limit)->get();
                $memberIds = $rows->pluck('id');
                $applicationIds = $rows->pluck('member_application_id')->filter()->unique();
                $savingsByMember = DB::table('savings_accounts as a')
                        ->join('savings_products as p', 'p.id', '=', 'a.savings_product_id')
                        ->whereIn('a.member_id', $memberIds)->where('a.status', 'active')
                        ->whereIn('p.product_type', ['compulsory', 'voluntary'])->where('p.can_secure_loan', true)
                        ->where('p.is_active', true)
                        ->selectRaw('a.member_id, COALESCE(SUM(GREATEST(0, COALESCE(a.ledger_balance, 0) - COALESCE(a.held_balance, 0) - COALESCE(a.fixed_deposit_locked_principal, 0))), 0) as balance')
                        ->groupBy('a.member_id')->pluck('balance', 'member_id');
                $outstandingByMember = DB::table('loans')->whereIn('member_id', $memberIds)->selectRaw('member_id, SUM(total_outstanding_balance) as balance')->groupBy('member_id')->pluck('balance', 'member_id');
                $monthlyByApplication = DB::table('member_applications')->whereIn('id', $applicationIds)->pluck('monthly_contribution', 'id');
                $canViewLoanDetails = auth()->user()->hasRoleCode('member') || collect(['view-own-loan', 'apply-for-loan', 'review-loan', 'approve-loan', 'manage-loan-applications', 'manage-guarantors'])->contains(fn ($permission) => $this->hasSaccoPermission($permission));
                $results = $rows->map(function ($member) use ($savingsByMember, $outstandingByMember, $monthlyByApplication, $canViewLoanDetails) {
                    $result = [
                        'id' => $member->id,
                        'text' => trim((collect([$member->membership_number, $member->import_membership_number])
                            ->filter()->unique()->implode(' / ') ?: $member->id) . ' - ' . $member->full_name),
                        'name' => $member->full_name,
                        'number' => $member->membership_number ?: $member->import_membership_number,
                    ];
                    if ($canViewLoanDetails) {
                        $result += [
                            'national_id' => $member->national_id,
                            'phone' => $member->phone,
                            'loan_security_savings' => (float) ($savingsByMember[$member->id] ?? 0),
                            'savings' => (float) ($savingsByMember[$member->id] ?? 0),
                            'monthly_savings' => (float) ($monthlyByApplication[$member->member_application_id] ?? 0),
                            'outstanding' => (float) ($outstandingByMember[$member->id] ?? 0),
                        ];
                    }
                    return $result;
                });
                break;

            case 'loan-products':
                $query = LoanProduct::query();
                if ($id) $query->whereKey($id);
                elseif ($term !== '') $query->where(fn ($q) => $q->where('name', 'like', "{$term}%")->orWhere('code', 'like', "{$term}%"));
                $results = $query->orderByDesc('id')->skip($offset)->limit($limit)->get()->map(fn ($p) => [
                    'id' => $p->id, 'text' => $p->code . ' - ' . $p->name,
                    'name' => $p->name, 'minimum_amount' => $p->minimum_amount, 'maximum_amount' => $p->maximum_amount,
                    'minimum_repayment_months' => $p->minimum_repayment_months, 'maximum_repayment_months' => $p->maximum_repayment_months,
                    'interest_rate' => $p->interest_rate, 'interest_method' => $p->interest_method, 'interest_frequency' => $p->interest_frequency,
                    'requires_guarantors' => (int) $p->requires_guarantors, 'minimum_guarantors' => $p->minimum_guarantors,
                    'maximum_guarantors' => $p->maximum_guarantors, 'minimum_guarantor_coverage_percentage' => $p->minimum_guarantor_coverage_percentage,
                    'minimum_membership_months' => $p->minimum_membership_months, 'minimum_savings_balance' => $p->minimum_savings_balance,
                    'minimum_monthly_contribution' => $p->minimum_monthly_contribution, 'savings_multiplier' => $p->savings_multiplier,
                    'application_fee' => $p->application_fee, 'processing_fee_percentage' => $p->processing_fee_percentage,
                    'insurance_fee_percentage' => $p->insurance_fee_percentage, 'grace_period_days' => $p->grace_period_days,
                ]);
                break;

            case 'loans':
                $query = Loan::with('member')
                    ->with(['repaymentSchedules' => function ($scheduleQuery) {
                        $scheduleQuery->whereIn('status', ['pending', 'partially_paid', 'overdue'])
                            ->where('outstanding_amount', '>', 0)
                            ->orderBy('due_date')->orderBy('installment_number');
                    }])
                    ->withSum(['repaymentSchedules as schedule_balance' => function ($scheduleQuery) {
                        $scheduleQuery->whereIn('status', ['pending', 'partially_paid', 'overdue'])
                            ->where('outstanding_amount', '>', 0);
                    }], 'outstanding_amount')
                    ->whereIn('status', ['active', 'in_arrears', 'restructured']);
                if (auth()->user()->hasRoleCode('member')) $query->where('member_id', auth()->user()->member->id);
                elseif ($request->filled('member_id')) $query->where('member_id', $request->input('member_id'));
                if ($request->boolean('top_up')) {
                    $query->where('is_opening_balance', false)->where('amount_disbursed', '>', 0)->where('approved_amount', '>', 0);
                    $minimumRepaid = max(0, (float) $request->input('minimum_repaid_percentage', 0));
                    $query->whereRaw('(principal_paid / approved_amount * 100) >= ?', [$minimumRepaid]);
                }
                if ($id) $query->whereKey($id);
                elseif ($term !== '') $query->where(fn ($q) => $q->where('loan_number', 'like', "{$term}%")->orWhereHas('member', fn ($m) => $m->where('first_name', 'like', "{$term}%")->orWhere('last_name', 'like', "{$term}%")->orWhere('membership_number', 'like', "%{$term}%")->orWhere('import_membership_number', 'like', "%{$term}%")));
                $results = $query->orderByDesc('id')->skip($offset)->limit($limit)->get()->map(function ($loan) {
                    $member = $loan->member;
                    $memberLabel = optional($member)->full_name;
                    $membershipNumbers = collect([
                        optional($member)->membership_number,
                        optional($member)->import_membership_number,
                    ])->filter()->unique()->values();

                    if ($membershipNumbers->isNotEmpty()) {
                        $memberLabel .= ' (Membership: ' . $membershipNumbers->implode(' / ') . ')';
                    }

                    return [
                        'id' => $loan->id,
                        'text' => $loan->loan_number . ' - ' . $memberLabel,
                        'member_id' => $loan->member_id,
                        'member_name' => optional($member)->full_name,
                        'balance' => $loan->total_outstanding_balance,
                        'schedule_balance' => $loan->schedule_balance ?? 0,
                        'schedule_items' => $loan->repaymentSchedules->map(fn ($schedule) => [
                            'due_date' => $schedule->due_date,
                            'outstanding_amount' => (float) $schedule->outstanding_amount,
                        ])->values(),
                        'next_installment_due' => optional($loan->repaymentSchedules->first())->outstanding_amount ?? 0,
                    ];
                });
                break;

            case 'savings-accounts':
                $query = SavingsAccount::with(['member', 'savingsProduct']);
                if (!auth()->user()->hasRoleCode('member') && !$this->hasSaccoPermission('manage-savings-accounts')
                    && !$this->hasSaccoPermission('confirm-savings-transaction')
                    && !$this->hasSaccoPermission('approve-savings-withdrawal')) {
                    $query->whereIn('member_id', Member::where('user_id', auth()->id())->select('id'));
                }
                if ($request->filled('source_account_id')) {
                    $source = SavingsAccount::find($request->input('source_account_id'));
                    if ($source) {
                        $query->where('member_id', $source->member_id)
                            ->where('id', '!=', $source->id);
                    } else {
                        $query->whereRaw('1 = 0');
                    }
                }
                if ($request->boolean('active')) $query->where('status', 'active');
                if ($id) $query->whereKey($id);
                elseif ($term !== '') $query->where(fn ($q) => $q->where('account_number', 'like', "{$term}%")->orWhereHas('member', fn ($m) => $m->where('first_name', 'like', "{$term}%")->orWhere('last_name', 'like', "{$term}%")->orWhere('membership_number', 'like', "{$term}%")->orWhere('import_membership_number', 'like', "{$term}%")));
                $results = $query->orderByDesc('id')->skip($offset)->limit($limit)->get()->map(function ($a) {
                    $memberNumbers = collect([optional($a->member)->membership_number, optional($a->member)->import_membership_number])->filter()->unique();
                    $memberLabel = optional($a->member)->full_name . ($memberNumbers->isNotEmpty() ? ' (' . $memberNumbers->implode(' / ') . ')' : '');

                    return [
                        'id' => $a->id,
                        'text' => $a->account_number . ' - ' . $memberLabel,
                        'balance' => $a->available_balance ?? $a->ledger_balance ?? 0,
                        'product' => optional($a->savingsProduct)->name,
                        'ledger_balance' => (float) $a->ledger_balance,
                        'held_balance' => (float) $a->held_balance,
                        'product_type' => optional($a->savingsProduct)->product_type,
                        'premature_withdrawal_allowed' => (bool) optional($a->savingsProduct)->allows_premature_withdrawal,
                        'premature_penalty_percentage' => (float) optional($a->savingsProduct)->premature_withdrawal_penalty_percentage,
                        'fixed_deposit_matured' => (bool) $a->fixed_deposit_matured_at || ($a->fixed_deposit_maturity_date && \Carbon\Carbon::parse($a->fixed_deposit_maturity_date)->lte(today())),
                    ];
                });
                break;

            case 'share-accounts':
                $query = ShareAccount::with(['member', 'shareProduct']);
                if ($request->filled('source_account_id')) {
                    $source = ShareAccount::find($request->input('source_account_id'));
                    if ($source) {
                        $query->where('id', '!=', $source->id);
                    } else {
                        $query->whereRaw('1 = 0');
                    }
                }
                if ($request->boolean('active')) $query->where('status', 'active');
                if ($id) $query->whereKey($id);
                elseif ($term !== '') $query->where(fn ($q) => $q->where('account_number', 'like', "{$term}%")->orWhereHas('member', fn ($m) => $m->where('first_name', 'like', "{$term}%")->orWhere('last_name', 'like', "{$term}%")->orWhere('membership_number', 'like', "{$term}%")->orWhere('import_membership_number', 'like', "{$term}%")));
                $results = $query->orderByDesc('id')->skip($offset)->limit($limit)->get()->map(function ($a) {
                    $memberNumbers = collect([optional($a->member)->membership_number, optional($a->member)->import_membership_number])->filter()->unique();
                    $memberLabel = optional($a->member)->full_name . ($memberNumbers->isNotEmpty() ? ' (' . $memberNumbers->implode(' / ') . ')' : '');

                    return [
                        'id' => $a->id,
                        'text' => $a->account_number . ' - ' . $memberLabel,
                        'member' => optional($a->member)->full_name,
                        'account_number' => $a->account_number,
                        'unit_value' => optional($a->shareProduct)->unit_value,
                        'share_product_id' => $a->share_product_id,
                        'running_units' => $a->total_units,
                        'running_balance' => $a->share_balance,
                        'status' => $a->status,
                    ];
                });
                break;

            case 'accounts':
                $query = ChartOfAccount::where('is_active', true)->where('is_postable', true);
                if ($request->filled('account_type')) $query->where('account_type', $request->input('account_type'));
                if ($id) $query->whereKey($id);
                elseif ($term !== '') $query->where(fn ($q) => $q->where('code', 'like', "{$term}%")->orWhere('name', 'like', "{$term}%"));
                $results = $query->orderByDesc('id')->skip($offset)->limit($limit)->get()->map(fn ($a) => ['id' => $a->id, 'text' => $a->code . ' - ' . $a->name]);
                break;

            case 'savings-products':
                $query = SavingsProduct::where('is_active', true);
                if ($id) $query->whereKey($id);
                elseif ($term !== '') $query->where(fn ($q) => $q->where('code', 'like', "{$term}%")->orWhere('name', 'like', "{$term}%"));
                $results = $query->orderByDesc('id')->skip($offset)->limit($limit)->get()->map(fn ($p) => ['id' => $p->id, 'text' => $p->code . ' - ' . $p->name]);
                break;

            case 'share-products':
                $query = \App\Models\Shares\ShareProduct::query();
                if ($id) $query->whereKey($id);
                elseif ($term !== '') $query->where(fn ($q) => $q->where('code', 'like', "%{$term}%")->orWhere('name', 'like', "%{$term}%"));
                $results = $query->orderByDesc('id')->skip($offset)->limit($limit)->get()->map(fn ($p) => ['id' => $p->id, 'text' => $p->code . ' - ' . $p->name]);
                break;
        }

        $resultLimit = $term === '' ? 6 : 25;
        $more = !$id && $term !== '' && $results->count() > 25;
        return response()->json(['results' => $results->take($resultLimit)->values(), 'pagination' => ['more' => $more]]);
    }
}
