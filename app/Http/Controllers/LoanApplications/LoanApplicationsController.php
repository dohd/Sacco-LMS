<?php

namespace App\Http\Controllers\LoanApplications;

use App\Http\Controllers\Controller;
use App\Http\Controllers\LoanDisbursements\LoanDisbursementsController;
use App\Models\LoanApplications\Loan;
use App\Models\LoanApplications\LoanApplication;
use App\Models\LoanApplications\LoanApproval;
use App\Models\LoanApplications\LoanDisbursement;
use App\Models\LoanApplications\LoanGuarantor;
use App\Models\LoanApplications\LoanProduct;
use App\Models\LoanApplications\LoanRepaymentSchedule;
use App\Models\Memberships\Member;
use App\Services\LoanAmortizationService;
use App\Services\LoanGuarantorService;
use App\Services\LoanTopUpService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LoanApplicationsController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            $this->rejectSystemFields($request, ['status']);
            return $next($request);
        });
    }

    /**
     * Ensure an application is still in a state that permits the requested
     * page or workflow action.
     */
    protected function requireStatus(LoanApplication $application, array $statuses): void
    {
        if (!in_array($application->status, $statuses, true)) {
            throw ValidationException::withMessages([
                'application' => 'This loan application cannot be changed in its current status.',
            ]);
        }
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        $currentMember = $this->currentMember();
        $loanApplications = LoanApplication::with(['member', 'loanProduct'])
            ->when($currentMember, fn ($query) => $query->where('member_id', $currentMember->id))
            ->latest()->get();

        return view('loan_applications.index', compact('loanApplications'));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        $applicationNumber = $this->generateApplicationNumber();
        $currentMember = $this->currentMember();
        $loanProducts = LoanProduct::all();

        return view('loan_applications.create', compact('applicationNumber', 'currentMember', 'loanProducts'));
    }

    public function topUpQuote(Request $request)
    {
        $data = $request->validate([
            'loan_id' => ['required', 'integer', 'exists:loans,id'],
            'payment_date' => ['nullable', 'date'],
        ]);
        $currentMember = $this->currentMember();
        if (!$currentMember) {
            $this->requireSaccoPermission('manage-loan-applications');
            $memberId = (int) $request->input('member_id');
            abort_unless($memberId > 0, 422, 'Select a member first.');
        } else {
            $memberId = (int) $currentMember->id;
        }
        $loan = Loan::findOrFail($data['loan_id']);
        abort_unless((int) $loan->member_id === $memberId, 403);
        $quote = app(LoanTopUpService::class)->quote($loan, $data['payment_date'] ?? today()->toDateString());

        return response()->json(['quote' => $quote]);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        return $this->saveApplication($request, new LoanApplication);
    }

    private function validateApplication(Request $request, bool $isDraft, LoanApplication $application): array
    {
        return $request->validate([
            'submission_action' => ['required', Rule::in(['draft', 'submit'])],

            'member_id' => [$isDraft ? 'nullable' : 'required', 'integer', 'exists:members,id'],
            'loan_product_id' => [$isDraft ? 'nullable' : 'required', 'integer', 'exists:loan_products,id'],
            'top_up_loan_id' => ['nullable', 'integer', 'exists:loans,id'],

            'amount_requested' => [$isDraft ? 'nullable' : 'required', 'numeric', 'gt:0'],
            'amount_in_words' => ['nullable', 'string'],

            'repayment_period_months' => [$isDraft ? 'nullable' : 'required', 'integer', 'min:1'],
            'monthly_installment' => ['nullable', 'numeric', 'min:0'],

            'required_date' => ['nullable', 'date'],
            'payment_mode' => [$isDraft ? 'nullable' : 'required', Rule::in(['standing_order', 'check_off', 'post_dated_cheques', 'cash'])],

            'loan_purpose' => [$isDraft ? 'nullable' : 'required', 'string'],
            'purpose_amount' => ['nullable', 'numeric', 'min:0'],

            'employer_name' => ['nullable', 'string', 'max:255'],
            'employment_type' => ['nullable', Rule::in(['permanent', 'seasonal', 'contract', 'self_employed'])],
            'work_station' => ['nullable', 'string', 'max:255'],
            'employer_postal_address' => ['nullable', 'string', 'max:255'],

            'business_name' => ['nullable', 'string', 'max:255'],
            'business_postal_address' => ['nullable', 'string', 'max:255'],

            'total_compulsory_savings' => ['nullable', 'numeric', 'min:0'],
            'outstanding_loan_balance' => ['nullable', 'numeric', 'min:0'],
            'monthly_savings_contribution' => ['nullable', 'numeric', 'min:0'],

            'applicant_signature' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'declaration_date' => ['nullable', 'date', 'before_or_equal:today'],

            'guarantors' => ['nullable', 'array'],
            'guarantors.*.id' => ['nullable', 'integer', 'distinct', Rule::exists('loan_guarantors', 'id')->where('loan_application_id', $application->id ?? 0)],
            'guarantors.*.member_id' => ['required', 'integer', 'distinct', 'different:member_id', 'exists:members,id'],
            'guarantors.*.guarantor_name' => ['nullable', 'string', 'max:255'],
            'guarantors.*.member_number' => ['nullable', 'string', 'max:100'],
            'guarantors.*.savings_offered' => ['nullable', 'numeric', 'min:0'],
            'guarantors.*.national_id' => ['nullable', 'string', 'max:100'],
            'guarantors.*.signature' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'guarantors.*.witness_name' => ['nullable', 'string', 'max:255'],

            'securities' => ['nullable', 'array'],
            'securities.*.id' => ['nullable', 'integer', 'distinct', Rule::exists('loan_securities', 'id')->where('loan_application_id', $application->id ?? 0)],
            'securities.*.security_type' => ['required', Rule::in(['additional_collateral'])],
            'securities.*.security_name' => ['required', 'string', 'max:255'],
            'securities.*.description' => ['nullable', 'string'],
            'securities.*.security_value' => ['nullable', 'numeric', 'min:0'],
            'securities.*.reference_number' => ['nullable', 'string', 'max:255'],
            'securities.*.owner_name' => ['nullable', 'string', 'max:255'],
            'securities.*.owner_national_id' => ['nullable', 'string', 'max:100'],
            'securities.*.supporting_document' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:10240'],
            'securities.*.remarks' => ['nullable', 'string'],

            'witnesses' => ['nullable', 'array'],
            'witnesses.*.id' => ['nullable', 'integer', 'distinct', Rule::exists('loan_witnesses', 'id')->where('loan_application_id', $application->id ?? 0)],
            'witnesses.*.member_id' => ['nullable', 'integer', 'exists:members,id'],
            'witnesses.*.name' => ['required', 'string', 'max:255'],
            'witnesses.*.national_id' => ['required', 'string', 'max:100'],
            'witnesses.*.payroll_number' => ['nullable', 'string', 'max:100'],
            'witnesses.*.employer' => ['nullable', 'string', 'max:255'],
            'witnesses.*.station' => ['nullable', 'string', 'max:255'],
            'witnesses.*.address' => ['nullable', 'string'],
            'witnesses.*.phone' => ['nullable', 'string', 'max:50'],
            'witnesses.*.signature' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'witnesses.*.signed_at' => ['nullable', 'date', 'before_or_equal:today'],
        ]);

    }

    private function saveApplication(Request $request, LoanApplication $application)
    {
        $currentMember = $this->currentMember();
        if ($currentMember) {
            if ($application->exists) {
                abort_unless((int) $application->member_id === (int) $currentMember->id, 403);
            }
            $request->merge(['member_id' => $currentMember->id]);
        }

        $targetMemberId = $currentMember ? $currentMember->id : ($request->input('member_id') ?: $application->member_id);
        if ($targetMemberId && !\App\Models\Memberships\Member::whereKey($targetMemberId)->where('status', 'active')->where('is_active', true)->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['member_id' => 'Only active members can submit or update a loan application.']);
        }
        if ($targetMemberId && \App\Models\Memberships\MemberExitRequest::where('member_id', $targetMemberId)
            ->whereIn('status', ['pending_clearance', 'pending_approval', 'approved'])->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['member_id' => 'A new or updated loan application cannot be processed while a member exit case is in progress.']);
        }

        $isDraft = $request->input('submission_action') === 'draft';
        $validated = $this->validateApplication($request, $isDraft, $application);
        $uploadedFiles = [];
        $obsoleteFiles = [];

        try {
            $application = DB::transaction(function () use ($request, $validated, $application, $isDraft, &$uploadedFiles, &$obsoleteFiles) {
                if ($application->exists) {
                    $application = LoanApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();
                    $this->requireStatus($application, ['draft', 'deferred']);
                }
                $loanProduct = empty($validated['loan_product_id']) ? null : LoanProduct::findOrFail($validated['loan_product_id']);
                $member = empty($validated['member_id']) ? null : Member::findOrFail($validated['member_id']);
                $validated = array_merge($validated, $this->memberFinancials($member));
                if (!empty($validated['top_up_loan_id']) && $loanProduct && $member) {
                    $topUpLoan = app(LoanTopUpService::class)->validateExistingLoan(
                        (int) $validated['top_up_loan_id'], (int) $member->id, $loanProduct, $application->id
                    );
                    $quote = app(LoanTopUpService::class)->quote(
                        $topUpLoan, today()->toDateString()
                    );
                    $validated['outstanding_loan_balance'] = $quote['settlement_amount'];
                    if (!$isDraft && (float) $validated['amount_requested'] <= $quote['settlement_amount']) {
                        throw ValidationException::withMessages(['amount_requested' => 'The requested replacement loan must exceed the existing loan payoff.']);
                    }
                } elseif (!empty($validated['top_up_loan_id'])) {
                    throw ValidationException::withMessages(['top_up_loan_id' => 'Select a member and loan product before choosing a loan to top up.']);
                }
                if (!$isDraft) {
                    $this->validateEligibility($validated, $loanProduct, $application);
                }
                if (!empty($validated['securities']) && !$member) {
                    throw ValidationException::withMessages(['member_id' => 'Select the member before adding securities.']);
                }

                $signaturePath = $application->applicant_signature;

                if ($request->hasFile('applicant_signature')) {
                    $obsoleteFiles[] = $signaturePath;
                    $signaturePath = $request->file('applicant_signature')
                        ->store('loan_applications/applicant-signatures', 'private');

                    $uploadedFiles[] = $signaturePath;
                }

                $monthlyInstallment = 0;

                if ($loanProduct && !empty($validated['amount_requested']) && !empty($validated['repayment_period_months'])) {
                    $monthlyInstallment = $this->calculateMonthlyInstallment(
                        $validated['amount_requested'],
                        $validated['repayment_period_months'],
                        $loanProduct
                    );
                }

                $totalGuarantorSecurity = collect($validated['guarantors'] ?? [])
                    ->sum(fn($item) => (float) ($item['savings_offered'] ?? 0));

                $application->fill([
                    'member_id' => $validated['member_id'] ?? null,
                    'loan_product_id' => $validated['loan_product_id'] ?? null,
                    'top_up_loan_id' => $validated['top_up_loan_id'] ?? null,

                    'application_number' => $application->application_number ?: $this->generateApplicationNumber(),
                    'amount_requested' => $validated['amount_requested'] ?? 0,
                    'amount_in_words' => $validated['amount_in_words'] ?? null,

                    'repayment_period_months' => $validated['repayment_period_months'] ?? 0,
                    'monthly_installment' => $monthlyInstallment,

                    'required_date' => $validated['required_date'] ?? null,
                    'payment_mode' => $validated['payment_mode'] ?? null,

                    'loan_purpose' => $validated['loan_purpose'] ?? '',
                    'purpose_amount' => $validated['purpose_amount'] ?? 0,

                    'employer_name' => $validated['employer_name'] ?? null,
                    'employment_type' => $validated['employment_type'] ?? null,
                    'work_station' => $validated['work_station'] ?? null,
                    'employer_postal_address' => $validated['employer_postal_address'] ?? null,

                    'business_name' => $validated['business_name'] ?? null,
                    'business_postal_address' => $validated['business_postal_address'] ?? null,

                    'total_compulsory_savings' => $validated['total_compulsory_savings'] ?? 0,
                    'outstanding_loan_balance' => $validated['outstanding_loan_balance'] ?? 0,
                    'monthly_savings_contribution' => $validated['monthly_savings_contribution'] ?? 0,

                    'guarantor_security' => $totalGuarantorSecurity,

                    'applicant_signature' => $signaturePath,
                    'declaration_date' => $validated['declaration_date'] ?? null,

                    'status' => $isDraft ? 'draft' : 'submitted',

                    'drafted_by' => $application->drafted_by ?? ($isDraft ? Auth::id() : null),
                    'submitted_by' => $isDraft ? $application->submitted_by : Auth::id(),

                    'drafted_at' => $application->drafted_at ?? ($isDraft ? now() : null),
                    'submitted_at' => $isDraft ? $application->submitted_at : now(),
                    'defer_note' => null,
                    'deferred_by' => null,
                    'deferred_at' => null,
                ]);

                $application->save();
                foreach (['guarantors' => 'signature', 'securities' => 'supporting_document', 'witnesses' => 'signature'] as $relation => $fileField) {
                    $this->syncChildren($application, $relation, $fileField, $validated[$relation] ?? [], $request, $uploadedFiles, $obsoleteFiles);
                }

                return $application;
            });

        } catch (\Throwable $e) {
            foreach ($uploadedFiles as $path) {
                Storage::disk('private')->delete($path);
            }

            if ($e instanceof ValidationException) {
                throw $e;
            }
            return errorHandler("The loan application could not be saved. Please try again.", $e);
        }

        Storage::disk('private')->delete(array_filter($obsoleteFiles));
        return redirect()
            ->route('loan_applications.show', $application->id)
            ->with(
                'success',
                $isDraft
                    ? 'Loan application saved as draft.'
                    : 'Loan application submitted successfully.'
            );
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show(LoanApplication $application)
    {
        $currentMember = $this->currentMember();
        if ($currentMember) abort_unless((int) $application->member_id === (int) $currentMember->id, 403);

        $application->load(['member', 'loanProduct', 'topUpLoan', 'guarantors', 'securities', 'witnesses']);
        $topUpQuote = $application->topUpLoan
            ? app(\App\Services\LoanEarlySettlementService::class)->quote($application->topUpLoan, today()->toDateString())
            : null;
        return view('loan_applications.view', compact('application', 'topUpQuote'));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit(LoanApplication $application)
    {
        $currentMember = $this->currentMember();
        if ($currentMember) abort_unless((int) $application->member_id === (int) $currentMember->id, 403);

        $this->requireStatus($application, ['draft', 'deferred']);
        $application->load(['guarantors', 'securities', 'witnesses']);
        if (!session()->hasOldInput()) {
            $input = $application->toArray();
            foreach (['required_date', 'declaration_date'] as $date) {
                $input[$date] = optional($application->$date)->format('Y-m-d');
            }
            session()->flashInput($input);
        }
        $currentMember = $this->currentMember();
        $loanProducts = LoanProduct::all();
        return view('loan_applications.edit', compact('application', 'currentMember', 'loanProducts'));
    }

    public function update(Request $request, LoanApplication $application)
    {
        return $this->saveApplication($request, $application);
    }

    public function destroy(LoanApplication $application)
    {
        $currentMember = $this->currentMember();
        if ($currentMember) abort_unless((int) $application->member_id === (int) $currentMember->id, 403);

        $files = DB::transaction(function () use ($application) {
            $application = LoanApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();
            $this->requireStatus($application, ['draft']);
            $files = [$application->applicant_signature];
            foreach (['guarantors' => 'signature', 'securities' => 'supporting_document', 'witnesses' => 'signature'] as $relation => $field) {
                $files = array_merge($files, $application->$relation()->pluck($field)->all());
                $application->$relation()->delete();
            }
            $application->delete();
            return array_filter($files);
        });
        Storage::disk('private')->delete($files);
        return redirect()->route('loan_applications.index')->with('success', 'Draft deleted successfully.');
    }

    public function workflow(LoanApplication $application, Request $request)
    {
        $currentMember = $this->currentMember();
        if ($currentMember) abort_unless((int) $application->member_id === (int) $currentMember->id, 403);

        if (in_array($request->input('action'), ['review', 'defer', 'reject'])) {
            $this->requireSaccoPermission('review-loan');
        }
        $data = $request->validate([
            'action' => ['required', Rule::in(['submit', 'review', 'defer', 'reject'])],
            'note' => ['nullable', 'required_if:action,defer,reject', 'string'],
        ]);
        DB::transaction(function () use ($application, $data) {
            $application = LoanApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();
            $action = $data['action'];
            $allowed = ['submit' => ['draft', 'deferred'], 'review' => ['submitted'],
                'defer' => ['submitted', 'under_review'], 'reject' => ['submitted', 'under_review', 'deferred']];
            $this->requireStatus($application, $allowed[$action]);
            if ($action === 'submit') {
                $payload = $application->toArray();
                unset($payload['applicant_signature']);
                foreach (['guarantors' => 'signature', 'securities' => 'supporting_document', 'witnesses' => 'signature'] as $relation => $field) {
                    $payload[$relation] = $application->$relation->map(fn($row) => Arr::except($row->toArray(), [$field]))->all();
                }
                $payload['submission_action'] = 'submit';
                $payload = $this->validateApplication(new Request($payload), false, $application);
                $payload = array_merge($payload, $this->memberFinancials($application->member));
                $this->validateEligibility($payload, $application->loanProduct, $application);
                $application->fill(Arr::only($payload, ['total_compulsory_savings', 'monthly_savings_contribution', 'outstanding_loan_balance']));
                $application->monthly_installment = $this->calculateMonthlyInstallment($application->amount_requested, $application->repayment_period_months, $application->loanProduct);
            }
            $status = ['submit' => 'submitted', 'review' => 'under_review', 'defer' => 'deferred', 'reject' => 'rejected'][$action];
            $prefix = ['submit' => 'submitted', 'review' => 'reviewed', 'defer' => 'deferred', 'reject' => 'rejected'][$action];
            $application->fill(['status' => $status, $prefix . '_by' => Auth::id(), $prefix . '_at' => now()]);
            if ($action === 'submit') {
                $application->fill(['defer_note' => null, 'deferred_by' => null, 'deferred_at' => null]);
            } elseif (in_array($action, ['defer', 'reject'])) {
                $application->{$action === 'defer' ? 'defer_note' : 'rejection_note'} = $data['note'];
            }
            $application->save();
        });
        return back()->with('success', 'Application status updated successfully.');
    }

    public function verifySecurity(LoanApplication $application, Request $request)
    {
        $this->requireSaccoPermission('verify-loan-security');
        $data = $request->validate([
            'security_id' => ['required', 'integer'],
            'accepted_value' => ['required', 'numeric', 'gt:0'],
        ]);
        DB::transaction(function () use ($application, $data) {
            $application = LoanApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();
            $this->requireStatus($application, ['submitted', 'under_review']);
            $security = $application->securities()->findOrFail($data['security_id']);
            if ($data['accepted_value'] > $security->security_value) {
                throw ValidationException::withMessages(['accepted_value' => 'Accepted value cannot exceed declared value.']);
            }
            $security->update(['accepted_value' => $data['accepted_value'], 'is_verified' => true,
                'status' => 'verified', 'verified_by' => Auth::id(), 'verified_at' => now()]);
        });
        return back()->with('success', 'Security verified successfully.');
    }

    // Approve Loan
    public function approve(LoanApplication $application, Request $request)
    {
        $this->requireSaccoPermission('approve-loan');
        $validated = $request->validate([
            'approved_amount' => ['required', 'numeric', 'gt:0'],
            'repayment_period_months' => ['required', 'integer', 'min:1'],
            'approval_note' => ['nullable', 'string'],
        ]);

        try {
            DB::transaction(function () use ($application, $validated) {

                // Lock and isolate the application record immediately
                $lockedApp = LoanApplication::whereKey($application->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedApp->load(['loanProduct', 'guarantors', 'securities', 'witnesses']);

                if (!in_array($lockedApp->status, ['submitted', 'under_review', 'deferred'])) {
                    throw ValidationException::withMessages([
                        'status' => 'This application cannot be approved from its current status.',
                    ]);
                }

                $product = $lockedApp->loanProduct;
                if (!$product) {
                    throw ValidationException::withMessages([
                        'loan_product_id' => 'The loan product could not be found.',
                    ]);
                }

                $approvedAmount = round($validated['approved_amount'], 4);
                $repaymentMonths = (int) $validated['repayment_period_months'];

                $topUpQuote = null;
                if ($lockedApp->top_up_loan_id) {
                    $oldLoan = app(LoanTopUpService::class)->validateExistingLoan(
                        (int) $lockedApp->top_up_loan_id, (int) $lockedApp->member_id, $product, $lockedApp->id
                    );
                    $topUpQuote = app(LoanTopUpService::class)->quote(
                        $oldLoan, today()->toDateString()
                    );
                    if ($approvedAmount <= $topUpQuote['settlement_amount']) {
                        throw ValidationException::withMessages(['approved_amount' => 'The approved replacement loan must exceed the existing loan payoff.']);
                    }
                }

                if ($approvedAmount > $lockedApp->amount_requested) {
                    throw ValidationException::withMessages([
                        'approved_amount' => 'Approved amount cannot exceed the requested amount.',
                    ]);
                }

                // Verify collateral securities
                $unverifiedSecurities = $lockedApp->securities
                    ->where('status', '!=', 'rejected')
                    ->filter(fn($security) => !$security->is_verified);

                if ($unverifiedSecurities->isNotEmpty()) {
                    throw ValidationException::withMessages([
                        'securities' => 'All securities being used for this loan must be verified before approval.',
                    ]);
                }

                // Every guarantor must have accepted and signed.
                if ($lockedApp->guarantors->isNotEmpty()) {
                    app(LoanGuarantorService::class)->assertConsented($lockedApp);
                }

                // Assemble payload and validate structural eligibility rules
                $eligibility = array_merge(
                    $lockedApp->toArray(),
                    $this->memberFinancials($lockedApp->member),
                    [
                        'amount_approved' => $approvedAmount,
                        'coverage_base' => $approvedAmount,
                        'repayment_period_months' => $repaymentMonths,
                        'guarantors' => $lockedApp->guarantors->toArray(),
                    ]
                );
                $this->validateEligibility($eligibility, $product, $lockedApp);

                $amortizationService = app(LoanAmortizationService::class);
                $feesDue = $amortizationService->feesFor($product, $approvedAmount);
                $insuranceDue = round($approvedAmount * (float) $product->insurance_fee_percentage / 100, 2);
                $firstDueDate = now()->addMonthNoOverflow()->toDateString();
                $schedule = $amortizationService->buildOriginationSchedule(
                    $approvedAmount,
                    $feesDue,
                    $repaymentMonths,
                    (float) $product->interest_rate,
                    $product->interest_method,
                    $product->interest_frequency,
                    $firstDueDate
                );
                $monthlyInstallment = $schedule['monthly_installment'];

                /*
                 * 1. Transition application status
                 */
                $lockedApp->update([
                    'amount_approved' => $approvedAmount,
                    'approved_repayment_months' => $repaymentMonths,
                    'approved_monthly_installment' => $monthlyInstallment,
                    'approved_interest_rate' => $product->interest_rate,
                    'approved_interest_method' => $product->interest_method,
                    'approved_interest_frequency' => $product->interest_frequency,
                    'status' => 'approved',
                    'approved_by' => Auth::id(),
                    'approved_at' => now(),
                    'defer_note' => null,
                    'rejection_note' => null,
                ]);

                /*
                 * 2. Pledge collateral assets
                 */
                $lockedApp->securities()
                    ->where('is_verified', true)
                    ->whereIn('status', ['pending', 'verified'])
                    ->update([
                        'status' => 'pledged',
                        'pledged_date' => now()->toDateString(),
                    ]);

                /*
                 * 3. Archive audit record
                 */
                $approval = LoanApproval::create([
                    'loan_application_id' => $lockedApp->id,
                    'member_id' => $lockedApp->member_id,
                    'approved_amount' => $approvedAmount,
                    'repayment_months' => $repaymentMonths,
                    'monthly_installment' => $monthlyInstallment,
                    'interest_rate' => $product->interest_rate,
                    'decision' => 'approved',
                    'reason' => $validated['approval_note'] ?? null,
                    'approved_by' => Auth::id(),
                ]);

                /* Fees are financed into the opening loan balance. */
                $principalBal = round($approvedAmount + $feesDue, 2);
                $interestEstimate = $schedule['interest_total'];
                $totalBal = round($principalBal + $interestEstimate, 2);

                $loan = Loan::create([
                    'loan_application_id' => $lockedApp->id,
                    'member_id' => $lockedApp->member_id,
                    'loan_approval_id' => $approval->id,
                    'loan_number' => $this->generateLoanNumber(),
                    'approved_amount' => $approvedAmount,
                    'amount_disbursed' => 0, // Credited only after successful payment processing.
                    'repayment_period_months' => $repaymentMonths,
                    'interest_rate' => $product->interest_rate,
                    'monthly_installment' => $monthlyInstallment,
                    'interest_method' => $product->interest_method,
                    'payment_mode' => $lockedApp->payment_mode,
                    'first_repayment_date' => $firstDueDate,
                    'maturity_date' => $schedule['maturity_date'],
                    'status' => 'active',
                    'fees_due' => $feesDue,
                    'insurance_due' => $insuranceDue,
                    'principal_balance' => $principalBal,
                    'interest_balance' => $interestEstimate,
                    'total_outstanding_balance' => $totalBal,
                    'disbursement_method' => 'account_credit',
                    'disbursement_date' => null,
                    'disbursed_by' => null,
                ]);

                /*
                 * 4a. Hold the guarantors' pledged eligible savings against this loan
                 */
                if (!$lockedApp->top_up_loan_id) {
                    app(LoanGuarantorService::class)->placeHolds($lockedApp, $loan);
                }
                $lockedApp->update([
                    'guarantor_security' => $lockedApp->guarantors()->where('status', 'held')->sum('held_amount'),
                ]);

                /* Generate all installment rows from the same calculation used for the displayed installment. */
                foreach ($schedule['rows'] as $row) {
                    $row['loan_id'] = $loan->id;
                    $row['member_id'] = $loan->member_id;
                    $row['deferred_interest_due'] = $product->unearned_interest_account_id ? $row['interest_due'] : 0;
                    $row['future_interest_due'] = null;
                    $row['remarks'] = 'Installment ' . $row['installment_number'] . ' of ' . $repaymentMonths;
                    LoanRepaymentSchedule::create($row);
                }

                /*
                * 5. Log disbursement entry (No deductions subtracted from the payout)
                */
                LoanDisbursement::create([
                    'disbursement_number' => $this->generateDisbursementNumber(),
                    'loan_application_id' => $lockedApp->id,
                    'loan_id' => $loan->id,
                    'gross_amount' => $approvedAmount,
                    'deductions_amount' => 0.0000, // Zero deductions because fees are rolled over
                    'net_amount' => $topUpQuote
                        ? round($approvedAmount - $topUpQuote['settlement_amount'], 2)
                        : $approvedAmount,
                    'top_up_payoff_amount' => $topUpQuote['settlement_amount'] ?? null,
                    'disbursement_method' => 'account_credit',
                    'disbursement_date' => now(),
                    'status' => 'approved',
                    'approved_by' => Auth::id(),
                    'approved_at' => now(),
                    'remarks' => 'System generated with capitalized fees',
                ]);
            });

            return redirect()
                ->route('loan_applications.show', $application->id)
                ->with('success', 'Loan application approved and loan account created successfully.');

        } catch (Exception $e) {
            return errorHandler('Error approving loan application. Try again later', $e);
        }
    }

    /**
     * Record a guarantor's acceptance (with signature) or refusal.
     */
    public function recordGuarantorConsent(LoanApplication $application, LoanGuarantor $guarantor, Request $request)
    {
        $this->requireSaccoPermission('manage-guarantors');
        abort_unless((int) $guarantor->loan_application_id === (int) $application->id, 404);
        $data = $request->validate([
            'decision' => ['required', Rule::in(['accepted', 'declined'])],
            'consented_savings_amount' => ['required_if:decision,accepted', 'nullable', 'numeric', 'gt:0'],
            'signature' => ['required_if:decision,accepted', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'note' => ['nullable', 'required_if:decision,declined', 'string'],
        ]);
        $uploaded = null;
        $obsolete = null;

        try {
            DB::transaction(function () use ($application, $guarantor, $data, $request, &$uploaded, &$obsolete) {
                $application = LoanApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();
                $this->requireStatus($application, ['submitted', 'under_review']);
                $guarantor = LoanGuarantor::whereKey($guarantor->id)->lockForUpdate()->firstOrFail();
                if (!in_array($guarantor->status, ['pending', 'accepted', 'declined'], true)) {
                    throw ValidationException::withMessages(['guarantor' => 'This guarantee can no longer be changed.']);
                }

                $agreedAmount = null;
                if ($data['decision'] === 'accepted') {
                    if (\App\Models\Memberships\MemberExitRequest::where('member_id', $guarantor->member_id)
                        ->whereIn('status', ['pending_clearance', 'pending_approval', 'approved'])->exists()) {
                        throw ValidationException::withMessages(['guarantor' => 'A member with an active exit case cannot take on a new guarantee.']);
                    }
                    $agreedAmount = round((float) $data['consented_savings_amount'], 2);
                    if ($agreedAmount > (float) $guarantor->savings_offered) {
                        throw ValidationException::withMessages([
                            'consented_savings_amount' => 'The agreed amount cannot exceed the amount proposed by the borrower.',
                        ]);
                    }
                    if ($agreedAmount > $this->availableLoanSecuritySavings($guarantor->member_id)) {
                        throw ValidationException::withMessages([
                            'consented_savings_amount' => 'The guarantor does not currently have enough available loan-security savings for this amount.',
                        ]);
                    }
                }

                $signature = $guarantor->signature;
                if ($request->hasFile('signature')) {
                    $uploaded = $request->file('signature')->store('loan_applications/guarantors', 'private');
                    $obsolete = $signature;
                    $signature = $uploaded;
                }
                if ($data['decision'] === 'accepted' && !$signature) {
                    throw ValidationException::withMessages(['signature' => 'A signed guarantee form is required to record acceptance.']);
                }

                $guarantor->update([
                    'status' => $data['decision'],
                    'consented_savings_amount' => $agreedAmount,
                    'signature' => $signature,
                    'consented_at' => now(),
                    'consented_by' => Auth::id(),
                    'consent_note' => $data['note'] ?? null,
                ]);

                $application->update([
                    'guarantor_security' => $application->guarantors()
                        ->where('status', 'accepted')
                        ->sum('consented_savings_amount'),
                ]);
            });
        } catch (\Throwable $e) {
            if ($uploaded) {
                Storage::disk('private')->delete($uploaded);
            }
            if ($e instanceof ValidationException) {
                throw $e;
            }
            return errorHandler('The guarantor response could not be saved. Please try again.', $e);
        }

        if ($obsolete) {
            Storage::disk('private')->delete($obsolete);
        }
        return back()->with('success', 'Guarantor response and agreed security amount recorded.');
    }

    /**
     * Swap a guarantor on an approved, still-running loan.
     */
    public function replaceGuarantor(LoanApplication $application, LoanGuarantor $guarantor, Request $request)
    {
        $this->requireSaccoPermission('manage-guarantors');
        abort_unless((int) $guarantor->loan_application_id === (int) $application->id, 404);
        $data = $request->validate([
            'member_id' => ['required', 'integer', 'exists:members,id'],
            'savings_offered' => ['required', 'numeric', 'gt:0'],
            'witness_name' => ['nullable', 'string', 'max:255'],
            'signature' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
        ]);
        $uploaded = $request->file('signature')->store('loan_applications/guarantors', 'private');

        try {
            DB::transaction(function () use ($application, $guarantor, $data, $uploaded) {
                $application = LoanApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();
                $this->requireStatus($application, ['approved']);
                $application->load('loanProduct');
                $loan = Loan::where('loan_application_id', $application->id)->lockForUpdate()->first();
                if (!$loan || !in_array($loan->status, ['active', 'in_arrears', 'restructured'], true)) {
                    throw ValidationException::withMessages(['guarantor' => 'Guarantors can only be replaced on a running loan.']);
                }
                $old = LoanGuarantor::whereKey($guarantor->id)->lockForUpdate()->firstOrFail();
                if ($old->status !== 'held') {
                    throw ValidationException::withMessages(['guarantor' => 'Only a guarantor with currently held security can be replaced.']);
                }
                $newMemberId = (int) $data['member_id'];
                if ($newMemberId === (int) $application->member_id) {
                    throw ValidationException::withMessages(['member_id' => 'The applicant cannot guarantee their own loan.']);
                }
                if ($application->guarantors()->where('member_id', $newMemberId)->exists()) {
                    throw ValidationException::withMessages(['member_id' => 'This member has already been a guarantor on this application.']);
                }
                $member = Member::findOrFail($newMemberId);
                if (!$member->is_active || $member->status !== 'active' || $member->deleted_at) {
                    throw ValidationException::withMessages(['member_id' => 'The new guarantor must be an active member.']);
                }

                $product = $application->loanProduct;
                if ($product && $product->requires_guarantors) {
                    $covered = (float) $application->guarantors()->where('status', 'held')->where('id', '!=', $old->id)->sum('held_amount')
                        + (float) $data['savings_offered'];
                    $required = (float) $application->amount_approved * ((float) $product->minimum_guarantor_coverage_percentage / 100);
                    if ($covered < $required) {
                        throw ValidationException::withMessages(['savings_offered' => 'The remaining guarantors would not meet the required coverage.']);
                    }
                }

                $service = app(LoanGuarantorService::class);
                $service->releaseGuarantor($old, 'replaced');
                $new = $application->guarantors()->create([
                    'member_id' => $member->id,
                    'guarantor_name' => $member->full_name,
                    'member_number' => $member->membership_number,
                    'national_id' => $member->national_id,
                    'savings_offered' => $data['savings_offered'],
                    'consented_savings_amount' => $data['savings_offered'],
                    'witness_name' => $data['witness_name'] ?? null,
                    'signature' => $uploaded,
                    'status' => 'accepted',
                    'consented_at' => now(),
                    'consented_by' => Auth::id(),
                    'consent_note' => 'Replaced guarantor #' . $old->id,
                ]);
                $service->holdGuarantor($new, $loan);
                $application->update(['guarantor_security' => $application->guarantors()->where('status', 'held')->sum('held_amount')]);
            });
        } catch (\Throwable $e) {
            Storage::disk('private')->delete($uploaded);
            if ($e instanceof ValidationException) {
                throw $e;
            }
            return errorHandler('The guarantor could not be replaced. Please try again.', $e);
        }

        return back()->with('success', 'Guarantor replaced and eligible savings held.');
    }

    private function generateDisbursementNumber()
    {
        return app(LoanDisbursementsController::class)->generateDisbursementNumber();
    }

    private function generateLoanNumber()
    {
        do {
            $number = 'LN-' . now()->format('YmdHis') . '-' .
                strtoupper(Str::random(8));
        } while (Loan::where('loan_number', $number)->exists());

        return $number;
    }

    private function syncChildren(LoanApplication $application, string $relation, string $fileField, array $rows, Request $request, array &$uploaded, array &$obsolete): void
    {
        $fields = [
            'guarantors' => ['member_id', 'savings_offered', 'witness_name'],
            'securities' => ['security_type', 'security_name', 'description', 'security_value', 'reference_number', 'owner_name', 'owner_national_id', 'remarks'],
            'witnesses' => ['member_id', 'name', 'national_id', 'payroll_number', 'employer', 'station', 'address', 'phone', 'signed_at'],
        ];
        $retainedIds = array_filter(array_column($rows, 'id'));
        $removed = $application->$relation()->whereNotIn('id', $retainedIds);
        $obsolete = array_merge($obsolete, $removed->pluck($fileField)->all());
        $removed->delete();
        foreach ($rows as $index => $row) {
            $child = empty($row['id']) ? $application->$relation()->make() : $application->$relation()->findOrFail($row['id']);
            $data = Arr::only($row, $fields[$relation]);
            if ($relation === 'guarantors') {
                $member = Member::findOrFail($row['member_id']);
                $data += ['guarantor_name' => $member->full_name, 'member_number' => $member->membership_number, 'national_id' => $member->national_id];
                $data['savings_offered'] = $row['savings_offered'] ?? 0;
            } elseif ($relation === 'securities') {
                $data += ['member_id' => $application->member_id, 'accepted_value' => 0,
                    'is_verified' => false, 'verified_by' => null, 'verified_at' => null, 'status' => 'pending'];
                $data['security_value'] = $row['security_value'] ?? 0;
            } else {
                $data['member_id'] = $row['member_id'] ?? null;
            }

            $oldFile = $child->$fileField;
            $child->fill($data);
            // A changed signer cannot retain another person's signature.
            if ($relation !== 'securities' && $child->isDirty(['member_id', 'national_id', 'name'])) {
                $child->$fileField = null;
            }
            // A changed guarantor or guarantee amount needs fresh consent.
            if ($relation === 'guarantors' && $child->exists && (
                $child->isDirty('member_id')
                || round((float) $child->getOriginal('savings_offered'), 2) !== round((float) $data['savings_offered'], 2)
            )) {
                $child->fill(['status' => 'pending', 'consented_at' => null, 'consented_by' => null, 'consent_note' => null]);
                $child->consented_savings_amount = null;
                $child->signature = null;
            }
            if ($request->hasFile("$relation.$index.$fileField")) {
                $child->$fileField = $request->file("$relation.$index.$fileField")->store("loan_applications/$relation", 'private');
                $uploaded[] = $child->$fileField;
            }
            if ($oldFile && $oldFile !== $child->$fileField) {
                $obsolete[] = $oldFile;
            }
            $child->save();
        }
    }

    private function memberFinancials(?Member $member): array
    {
        return [
            'total_compulsory_savings' => $member ? $this->availableLoanSecuritySavings($member->id) : 0,
            'outstanding_loan_balance' => $member ? DB::table('loans')->where('member_id', $member->id)->sum('total_outstanding_balance') : 0,
            'monthly_savings_contribution' => $member ? (DB::table('member_applications')->where('id', $member->member_application_id)->value('monthly_contribution') ?? 0) : 0,
        ];
    }

    private function availableLoanSecuritySavings(int $memberId): float
    {
        $accounts = DB::table('savings_accounts as account')
            ->join('savings_products as product', 'product.id', '=', 'account.savings_product_id')
            ->where('account.member_id', $memberId)
            ->where('account.status', 'active')
            ->whereIn('product.product_type', ['compulsory', 'voluntary'])
            ->where('product.can_secure_loan', true)
            ->where('product.is_active', true)
            ->get(['account.ledger_balance', 'account.held_balance', 'account.fixed_deposit_locked_principal']);

        return round((float) $accounts->sum(fn($account) => max(
            0,
            (float) $account->ledger_balance - (float) $account->held_balance - (float) $account->fixed_deposit_locked_principal
        )), 2);
    }

    private function currentMember(): ?Member
    {
        if (!auth()->user()->hasRoleCode('member')) return null;

        $member = Member::where('user_id', auth()->id())->firstOrFail();
        foreach ($this->memberFinancials($member) as $field => $value) {
            $member->setAttribute($field, $value);
        }

        return $member;
    }

    private function validateEligibility(array $data, ?LoanProduct $product, LoanApplication $application): void
    {
        $member = Member::whereKey($data['member_id'])->lockForUpdate()->firstOrFail();
        if (!$member->is_active || $member->status !== 'active' || $member->deleted_at) {
            throw ValidationException::withMessages(['member_id' => 'The member must be active.']);
        }
        if (!$product || !$product->is_active || ($product->effective_from && $product->effective_from->isAfter(today())) || ($product->effective_to && $product->effective_to->isBefore(today()))) {
            throw ValidationException::withMessages(['loan_product_id' => 'The product is not available on this date.']);
        }
        $minimumMembershipMonths = (int) $product->minimum_membership_months;
        if ($minimumMembershipMonths > 0) {
            if (blank($member->admission_date)) {
                throw ValidationException::withMessages([
                    'member_id' => 'The member admission date is missing. Update the member record before applying for this loan product.',
                ]);
            }

            try {
                $admissionDate = \Carbon\Carbon::parse($member->admission_date);
            } catch (\Throwable $exception) {
                throw ValidationException::withMessages([
                    'member_id' => 'The member admission date is invalid. Update the member record before applying for this loan product.',
                ]);
            }

            if ($admissionDate->addMonths($minimumMembershipMonths)->isAfter(today())) {
                throw ValidationException::withMessages(['member_id' => 'The minimum membership period has not been met.']);
            }
        }
        $activeLoans = DB::table('loans')->where('member_id', $member->id)->whereIn('status', ['active', 'in_arrears', 'restructured'])->count();
        $approvedApplications = LoanApplication::where('member_id', $member->id)->where('status', 'approved')->where('id', '!=', $application->id ?? 0)->count();
        if ($product->maximum_active_loans !== null && $activeLoans + $approvedApplications >= $product->maximum_active_loans) {
            throw ValidationException::withMessages(['member_id' => 'The maximum active loan limit has been reached.']);
        }
        $this->validateLoanProductRules($data, $product);
        $this->validateGuarantors($data, $product);
    }

    private function generateApplicationNumber()
    {
        do {
            $number = 'LA-' . now()->format('Y') . '-' . strtoupper(Str::random(8));
        } while (LoanApplication::where('application_number', $number)->exists());

        return $number;
    }

    private function calculateMonthlyInstallment($amount, $months, LoanProduct $product)
    {
        return app(LoanAmortizationService::class)
            ->estimateInstallment((float) $amount, (int) $months, $product);
    }

    private function validateGuarantors(array $validated, LoanProduct $loanProduct)
    {
        $guarantors = collect($validated['guarantors'] ?? [])
            ->filter(fn($item) => !empty($item['member_id']));

        $count = $guarantors->count();

        if ($loanProduct->requires_guarantors && $count < $loanProduct->minimum_guarantors) {
            throw ValidationException::withMessages([
                'guarantors' => 'At least ' . $loanProduct->minimum_guarantors . ' guarantor(s) are required.',
            ]);
        }

        if ($loanProduct->maximum_guarantors !== null && $count > $loanProduct->maximum_guarantors) {
            throw ValidationException::withMessages([
                'guarantors' => 'A maximum of ' . $loanProduct->maximum_guarantors . ' guarantor(s) is allowed.',
            ]);
        }

        $memberIds = $guarantors->pluck('member_id');

        if ($memberIds->duplicates()->isNotEmpty()) {
            throw ValidationException::withMessages([
                'guarantors' => 'The same member cannot be added more than once as a guarantor.',
            ]);
        }

        if ($memberIds->contains((int) $validated['member_id'])) {
            throw ValidationException::withMessages([
                'guarantors' => 'The applicant cannot guarantee their own loan.',
            ]);
        }

        foreach ($guarantors as $guarantor) {
            $member = Member::findOrFail($guarantor['member_id']);
            $available = $this->availableLoanSecuritySavings($member->id);
            $pledgedAmount = isset($guarantor['consented_savings_amount'])
                && (float) $guarantor['consented_savings_amount'] > 0
                ? (float) $guarantor['consented_savings_amount']
                : (float) ($guarantor['savings_offered'] ?? 0);
            if (
                !$member->is_active ||
                $member->status !== 'active' ||
                $member->deleted_at ||
                $pledgedAmount <= 0 ||
                $pledgedAmount > $available
            ) {
                throw ValidationException::withMessages(['guarantors' => 'Each guarantor must be active, pledge a positive amount, and have enough available loan-security savings.']);
            }
        }

        if (!$loanProduct->requires_guarantors) {
            return;
        }

        $totalGuaranteed = $guarantors->sum(
            fn($item) => isset($item['consented_savings_amount'])
                && (float) $item['consented_savings_amount'] > 0
                    ? (float) $item['consented_savings_amount']
                    : (float) ($item['savings_offered'] ?? 0)
        );

        $requiredCoverage = (float) ($validated['coverage_base'] ?? $validated['amount_requested'])
            * ((float) $loanProduct->minimum_guarantor_coverage_percentage / 100);

        if ($totalGuaranteed < $requiredCoverage) {
            throw ValidationException::withMessages([
                'guarantors' => 'Guarantor security must cover at least ' .
                    number_format($loanProduct->minimum_guarantor_coverage_percentage, 2) .
                    '% of the ' . (isset($validated['coverage_base']) ? 'approved' : 'requested') . ' amount.',
            ]);
        }
    }

    private function validateLoanProductRules(array $validated, LoanProduct $loanProduct)
    {
        $amount = (float) $validated['amount_requested'];
        $months = (int) $validated['repayment_period_months'];

        if ($amount < $loanProduct->minimum_amount) {
            throw ValidationException::withMessages([
                'amount_requested' => 'The requested amount is below the product minimum of KES ' . number_format($loanProduct->minimum_amount, 2) . '.',
            ]);
        }

        if ($loanProduct->maximum_amount !== null && $amount > $loanProduct->maximum_amount) {
            throw ValidationException::withMessages([
                'amount_requested' => 'The requested amount exceeds the product maximum of KES ' . number_format($loanProduct->maximum_amount, 2) . '.',
            ]);
        }

        if ($months < $loanProduct->minimum_repayment_months || $months > $loanProduct->maximum_repayment_months) {
            throw ValidationException::withMessages([
                'repayment_period_months' => 'Repayment period must be between ' .
                    $loanProduct->minimum_repayment_months . ' and ' .
                    $loanProduct->maximum_repayment_months . ' months.',
            ]);
        }

        $savingsBalance = (float) ($validated['total_compulsory_savings'] ?? 0);
        $monthlyContribution = (float) ($validated['monthly_savings_contribution'] ?? 0);

        if ($savingsBalance < $loanProduct->minimum_savings_balance) {
            throw ValidationException::withMessages([
                'member_id' => 'Member does not meet the minimum eligible savings balance requirement.',
            ]);
        }

        if ($monthlyContribution < $loanProduct->minimum_monthly_contribution) {
            throw ValidationException::withMessages([
                'member_id' => 'Member does not meet the minimum monthly contribution requirement.',
            ]);
        }

        if ($loanProduct->savings_multiplier !== null) {
            $maximumBySavings = $savingsBalance * $loanProduct->savings_multiplier;

            if ($amount > $maximumBySavings) {
                throw ValidationException::withMessages([
                    'amount_requested' => 'Requested amount exceeds the member savings multiplier limit of KES ' .
                        number_format($maximumBySavings, 2) . '.',
                ]);
            }
        }
    }
}
