<?php

namespace App\Http\Controllers\Memberships;

use App\Http\Controllers\Controller;
use App\Models\Memberships\Member;
use App\Models\Memberships\MemberApplication;
use App\Models\Roles\Role;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MembershipsController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            $this->rejectSystemFields($request, ['status']);
            return $next($request);
        });
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        $memberships = MemberApplication::with('member:id,member_application_id,membership_number')->latest()->get();
        return view('memberships.index', compact('memberships'));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        $stagedDocuments = request()->session()->get($this->applicationDocumentsSessionKey(request()), []);

        return view('memberships.create', compact('stagedDocuments'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request): RedirectResponse
    {
        $documentFields = $this->applicationDocumentFields();
        $sessionKey = $this->applicationDocumentsSessionKey($request);
        $stagedDocuments = $this->availableStagedDocuments($request, $sessionKey);

        $actionValidator = Validator::make($request->all(), [
            'submission_action' => ['required', Rule::in(['draft', 'submit'])],
        ]);
        if ($actionValidator->fails()) {
            $documentValidator = Validator::make($request->all(), $this->applicationDocumentRules());
            $actionValidator->errors()->merge($documentValidator->errors()->getMessages());
            try {
                $this->preserveApplicationUploads($request, $documentFields, $stagedDocuments, $documentValidator);
            } catch (\Throwable $exception) {
                report($exception);
                $actionValidator->errors()->add('documents', 'Some selected files could not be kept. Please reselect those files before submitting again.');
            }
            $request->session()->put($sessionKey, $stagedDocuments);

            return back()->withInput($request->except($documentFields))->withErrors($actionValidator);
        }

        $isDraft = $request->input('submission_action') === 'draft';
        $required = $isDraft ? 'nullable' : 'required';

        $validator = Validator::make($request->all(), [
            'submission_action' => ['required', Rule::in(['draft', 'submit'])],
            'application_channel' => ['nullable', Rule::in(['web', 'mobile', 'office', 'agent', 'import'])],

            // Personal details
            'last_name' => [$required, 'string', 'max:255'],
            'middle_name' => ['nullable', 'string', 'max:255'],
            'first_name' => [$required, 'string', 'max:255'],
            'date_of_birth' => [$required, 'date', 'before:today'],
            'place_of_birth' => [$required, 'string', 'max:255'],
            'national_id' => [
                $required,
                'string',
                'max:100',
                Rule::unique('member_applications', 'national_id'),
            ],
            'phone' => [$required, 'string', 'max:30'],
            'email' => [$required, 'email:rfc', 'max:255'],
            'current_address' => ['nullable', 'string'],
            'residential_address' => [$required, 'string'],

            // Employment details
            'employer_name' => ['nullable', 'string', 'max:255'],
            'working_station' => ['nullable', 'string', 'max:255'],
            'designation' => ['nullable', 'string', 'max:255'],
            'employer_address' => ['nullable', 'string'],
            'employer_phone' => ['nullable', 'string', 'max:30'],
            'employment_terms' => [
                'nullable',
                Rule::in(['permanent', 'contract', 'temporary', 'casual', 'seasonal', 'self_employed']),
            ],

            // Business details
            'business_name' => ['nullable', 'string', 'max:255'],
            'business_nature' => ['nullable', 'string', 'max:255'],
            'business_address' => ['nullable', 'string'],
            'business_phone' => ['nullable', 'string', 'max:30'],
            'business_location' => ['nullable', 'string'],

            // Next of kin
            'next_of_kin_name' => [$required, 'string', 'max:255'],
            'next_of_kin_id' => [$required, 'string', 'max:100'],
            'next_of_kin_relationship' => [
                $required,
                Rule::in(['spouse', 'parent', 'child', 'sibling', 'relative', 'guardian', 'other']),
            ],

            // Contributions
            'monthly_contribution' => [$required, 'numeric', 'gt:0', 'regex:/^\d+(\.\d{2})?$/'],
            'contribution_start_date' => [$required, 'date'],

            // Documents
            'national_id_front' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'national_id_back' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'passport_photo_1' => ['nullable', 'image', 'mimes:jpg,jpeg,png', 'max:5120'],
            'passport_photo_2' => ['nullable', 'image', 'mimes:jpg,jpeg,png', 'max:5120'],
            'nominee_form' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'applicant_signature' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],

            // Declaration
            'agreed_to_terms' => $isDraft ? ['nullable', 'boolean'] : ['required', 'accepted'],
            'application_date' => ['nullable', 'date', 'before_or_equal:today'],
        ]);

        if ($validator->fails()) {
            try {
                $this->preserveApplicationUploads($request, $documentFields, $stagedDocuments, $validator);
            } catch (\Throwable $exception) {
                report($exception);
                $validator->errors()->add('documents', 'Some selected files could not be kept. Please reselect those files before submitting again.');
            }
            $request->session()->put($sessionKey, $stagedDocuments);

            return back()->withInput($request->except($documentFields))->withErrors($validator);
        }

        $validated = $validator->validated();

        $applicationNumber = $this->generateApplicationNumber();
        $finalPaths = [];

        try {
            $this->preserveApplicationUploads($request, $documentFields, $stagedDocuments);
            $request->session()->put($sessionKey, $stagedDocuments);
            $payload = Arr::except($validated, ['submission_action']);
            foreach ($documentFields as $field) {
                unset($payload[$field]);
            }
            $payload = array_merge($payload, $this->copyStagedApplicationDocuments($stagedDocuments, $applicationNumber, $finalPaths));

            $payload['application_number'] = $applicationNumber;
            $payload['application_channel'] = $validated['application_channel'] ?? 'web';
            $payload['status'] = $isDraft ? 'draft' : 'pending';
            $payload['agreed_to_terms'] = $isDraft ? $request->boolean('agreed_to_terms') : true;
            $payload['application_date'] = $validated['application_date'] ?? ($isDraft ? null : today());

            $payload = $this->normalizeApplicationData($payload);

            $payload = array_merge($payload, [
                'reviewed_by' => null,
                'reviewed_at' => null,
                'approved_by' => null,
                'approved_at' => null,
                'rejected_by' => null,
                'rejected_at' => null,
                'rejection_reason' => null,
                'review_notes' => null,
            ]);

            // create membership
            $application = DB::transaction(fn() => MemberApplication::create($payload));
            $this->finishApplicationDocumentUploads($request, $sessionKey, $stagedDocuments);

            if ($isDraft) {
                return redirect()
                    ->route('memberships.index', $application)
                    ->with('success', "Draft {$application->application_number} was saved successfully.");
            }

            return redirect()
                ->route('memberships.show', $application)
                ->with('success', "Application {$application->application_number} was submitted successfully.");
        } catch (\Throwable $e) {
            $this->removeFinalApplicationDocuments($finalPaths);
            $request->session()->put($sessionKey, $stagedDocuments);

            $message = $isDraft
                ? 'The draft could not be saved. Please try again.'
                : 'The application could not be submitted. Please try again.';

            return errorHandler($message, $e);
        }
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show(MemberApplication $membership)
    {
        $application = $membership;
        $member = auth()->user()->member;
        $canDetachDocuments = $this->hasSaccoPermission('approve-membership')
            || ($member
                && (int) $member->member_application_id === (int) $application->id
                && $member->kyc_status !== 'complete');

        return view('memberships.view', compact('application', 'canDetachDocuments'));
    }

    public function detachDocument(MemberApplication $membership, string $field): RedirectResponse
    {
        $user = auth()->user();
        $member = $user->member;
        $isStaff = $this->hasSaccoPermission('approve-membership');

        if (!$isStaff) {
            abort_unless($member && (int) $member->member_application_id === (int) $membership->id, 403);

            if ($member->kyc_status === 'complete') {
                return redirect()->route('memberships.show', $membership)
                    ->with('warning', 'Your KYC details have been verified, so supporting documents can no longer be changed. Contact an administrator if a correction is needed.');
            }
        }

        abort_unless(in_array($field, $this->applicationDocumentFields(), true), 404);

        $detachedPath = null;
        try {
            DB::transaction(function () use ($membership, $field, &$detachedPath) {
                $application = MemberApplication::whereKey($membership->id)->lockForUpdate()->firstOrFail();
                $detachedPath = $application->{$field};

                if ($detachedPath) {
                    $application->update([$field => null]);
                }
            });
        } catch (\Throwable $exception) {
            return errorHandler('The supporting document could not be detached. Please try again.', $exception);
        }

        if (!$detachedPath) {
            return redirect()->route('memberships.show', $membership)
                ->with('info', 'That supporting document is already detached.');
        }

        try {
            $disk = Storage::disk('private');
            if (!$disk->delete($detachedPath) && $disk->exists($detachedPath)) {
                report(new \RuntimeException('Detached membership document could not be deleted from private storage.'));

                return redirect()->route('memberships.show', $membership)
                    ->with('warning', 'The document was detached from the application, but its stored file could not be removed.');
            }
        } catch (\Throwable $exception) {
            report($exception);

            return redirect()->route('memberships.show', $membership)
                ->with('warning', 'The document was detached from the application, but its stored file could not be removed.');
        }

        return redirect()->route('memberships.show', $membership)
            ->with('success', 'The supporting document was detached and deleted.');
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit(MemberApplication $membership, Request $request)
    {
        if (!$request->session()->hasOldInput()) {
            $request->merge($membership->toArray());
            $request->flash();
        }

        $stagedDocuments = $request->session()->get($this->applicationDocumentsSessionKey($request, $membership->id), []);

        return view('memberships.edit', compact('membership', 'stagedDocuments'));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, MemberApplication $membership)
    {
        $documentFields = $this->applicationDocumentFields();
        $sessionKey = $this->applicationDocumentsSessionKey($request, $membership->id);
        $stagedDocuments = $this->availableStagedDocuments($request, $sessionKey);

        $actionValidator = Validator::make($request->all(), [
            'submission_action' => ['required', Rule::in(['draft', 'submit'])],
        ]);
        if ($actionValidator->fails()) {
            $documentValidator = Validator::make($request->all(), $this->applicationDocumentRules());
            $actionValidator->errors()->merge($documentValidator->errors()->getMessages());
            try {
                $this->preserveApplicationUploads($request, $documentFields, $stagedDocuments, $documentValidator);
            } catch (\Throwable $exception) {
                report($exception);
                $actionValidator->errors()->add('documents', 'Some selected files could not be kept. Please reselect those files before submitting again.');
            }
            $request->session()->put($sessionKey, $stagedDocuments);

            return back()->withInput($request->except($documentFields))->withErrors($actionValidator);
        }

        $isDraft = $request->input('submission_action') === 'draft';
        $required = $isDraft ? 'nullable' : 'required';

        $validator = Validator::make($request->all(), [
            'submission_action' => ['required', Rule::in(['draft', 'submit'])],
            'application_channel' => ['nullable', Rule::in(['web', 'mobile', 'office', 'agent', 'import'])],

            // Personal details
            'last_name' => [$required, 'string', 'max:255'],
            'middle_name' => ['nullable', 'string', 'max:255'],
            'first_name' => [$required, 'string', 'max:255'],
            'date_of_birth' => [$required, 'date', 'before:today'],
            'place_of_birth' => [$required, 'string', 'max:255'],
            'national_id' => [
                $required,
                'string',
                'max:100',
                Rule::unique('member_applications', 'national_id')->ignore($membership),
            ],
            'phone' => [$required, 'string', 'max:30'],
            'email' => [$required, 'email:rfc', 'max:255'],
            'current_address' => ['nullable', 'string'],
            'residential_address' => [$required, 'string'],

            // Employment details
            'employer_name' => ['nullable', 'string', 'max:255'],
            'working_station' => ['nullable', 'string', 'max:255'],
            'designation' => ['nullable', 'string', 'max:255'],
            'employer_address' => ['nullable', 'string'],
            'employer_phone' => ['nullable', 'string', 'max:30'],
            'employment_terms' => [
                'nullable',
                Rule::in(['permanent', 'contract', 'temporary', 'casual', 'seasonal', 'self_employed']),
            ],

            // Business details
            'business_name' => ['nullable', 'string', 'max:255'],
            'business_nature' => ['nullable', 'string', 'max:255'],
            'business_address' => ['nullable', 'string'],
            'business_phone' => ['nullable', 'string', 'max:30'],
            'business_location' => ['nullable', 'string'],

            // Next of kin
            'next_of_kin_name' => [$required, 'string', 'max:255'],
            'next_of_kin_id' => [$required, 'string', 'max:100'],
            'next_of_kin_relationship' => [
                $required,
                Rule::in(['spouse', 'parent', 'child', 'sibling', 'relative', 'guardian', 'other']),
            ],

            // Contributions
            'monthly_contribution' => [$required, 'numeric', 'gt:0', 'regex:/^\d+(\.\d{2})?$/'],
            'contribution_start_date' => [$required, 'date'],

            // Documents
            'national_id_front' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'national_id_back' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'passport_photo_1' => ['nullable', 'image', 'mimes:jpg,jpeg,png', 'max:5120'],
            'passport_photo_2' => ['nullable', 'image', 'mimes:jpg,jpeg,png', 'max:5120'],
            'nominee_form' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'applicant_signature' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],

            // Declaration
            'agreed_to_terms' => $isDraft ? ['nullable', 'boolean'] : ['required', 'accepted'],
            'application_date' => ['nullable', 'date', 'before_or_equal:today'],
        ]);

        if ($validator->fails()) {
            try {
                $this->preserveApplicationUploads($request, $documentFields, $stagedDocuments, $validator);
            } catch (\Throwable $exception) {
                report($exception);
                $validator->errors()->add('documents', 'Some selected files could not be kept. Please reselect those files before submitting again.');
            }
            $request->session()->put($sessionKey, $stagedDocuments);

            return back()->withInput($request->except($documentFields))->withErrors($validator);
        }

        $validated = $validator->validated();

        $application = $membership;
        $applicationNumber = $application->application_number;
        $finalPaths = [];

        try {
            $this->preserveApplicationUploads($request, $documentFields, $stagedDocuments);
            $request->session()->put($sessionKey, $stagedDocuments);
            $payload = Arr::except($validated, ['submission_action']);
            foreach ($documentFields as $field) {
                unset($payload[$field]);
            }
            $payload = array_merge($payload, $this->copyStagedApplicationDocuments($stagedDocuments, $applicationNumber, $finalPaths));

            $payload['application_number'] = $applicationNumber;
            $payload['application_channel'] = $validated['application_channel'] ?? 'web';
            $payload['status'] = $isDraft ? 'draft' : 'pending';
            $payload['agreed_to_terms'] = $isDraft ? $request->boolean('agreed_to_terms') : true;
            $payload['application_date'] = $validated['application_date'] ?? ($isDraft ? null : today());

            $payload = $this->normalizeApplicationData($payload);

            // update membership
            DB::transaction(fn() => $application->update($payload));
            $this->finishApplicationDocumentUploads($request, $sessionKey, $stagedDocuments);

            if ($isDraft) {
                return redirect()
                    ->route('memberships.index', $application)
                    ->with('success', "Draft {$application->application_number} was updated successfully.");
            }

            return redirect()
                ->route('memberships.show', $application)
                ->with('success', "Application {$application->application_number} was submitted successfully.");

        } catch (\Throwable $e) {
            $this->removeFinalApplicationDocuments($finalPaths);
            $request->session()->put($sessionKey, $stagedDocuments);

            $message = $isDraft
                ? 'The draft could not be updated. Please try again.'
                : 'The application could not be submitted. Please try again.';

            return errorHandler($message, $e);
        }
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        //
    }

    private function applicationDocumentFields(): array
    {
        return [
            'national_id_front',
            'national_id_back',
            'passport_photo_1',
            'passport_photo_2',
            'nominee_form',
            'applicant_signature',
        ];
    }

    private function applicationDocumentRules(): array
    {
        return [
            'national_id_front' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'national_id_back' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'passport_photo_1' => ['nullable', 'image', 'mimes:jpg,jpeg,png', 'max:5120'],
            'passport_photo_2' => ['nullable', 'image', 'mimes:jpg,jpeg,png', 'max:5120'],
            'nominee_form' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
            'applicant_signature' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
        ];
    }

    private function applicationDocumentsSessionKey(Request $request, ?int $applicationId = null): string
    {
        return 'application_staged_documents_' . $request->user()->id . '_' . ($applicationId ?: 'new');
    }

    private function availableStagedDocuments(Request $request, string $sessionKey): array
    {
        $stagedDocuments = $request->session()->get($sessionKey, []);
        foreach ($stagedDocuments as $field => $path) {
            if (!Storage::disk('private')->exists($path)) {
                unset($stagedDocuments[$field]);
            }
        }

        $request->session()->put($sessionKey, $stagedDocuments);

        return $stagedDocuments;
    }

    private function preserveApplicationUploads(Request $request, array $fields, array &$stagedDocuments, $validator = null): void
    {
        foreach ($fields as $field) {
            if (!$request->hasFile($field) || ($validator && $validator->errors()->has($field))) {
                continue;
            }

            $file = $request->file($field);
            if (!$file->isValid()) {
                continue;
            }

            $temporaryPath = $file->store('temporary/membership-applications/' . $request->user()->id, 'private');
            if (!$temporaryPath) {
                throw new \RuntimeException("The {$field} upload could not be preserved.");
            }

            if (!empty($stagedDocuments[$field])) {
                Storage::disk('private')->delete($stagedDocuments[$field]);
            }

            $stagedDocuments[$field] = $temporaryPath;
        }
    }

    private function copyStagedApplicationDocuments(array $stagedDocuments, string $applicationNumber, array &$finalPaths): array
    {
        $paths = [];
        foreach ($stagedDocuments as $field => $temporaryPath) {
            if (!in_array($field, $this->applicationDocumentFields(), true) || !Storage::disk('private')->exists($temporaryPath)) {
                continue;
            }

            $extension = pathinfo($temporaryPath, PATHINFO_EXTENSION);
            $finalPath = "memberships/{$applicationNumber}/{$field}/" . Str::uuid() . ($extension ? ".{$extension}" : '');
            if (!Storage::disk('private')->copy($temporaryPath, $finalPath)) {
                throw new \RuntimeException("The {$field} document could not be prepared.");
            }

            $paths[$field] = $finalPath;
            $finalPaths[] = $finalPath;
        }

        return $paths;
    }

    private function finishApplicationDocumentUploads(Request $request, string $sessionKey, array $stagedDocuments): void
    {
        try {
            Storage::disk('private')->delete(array_values($stagedDocuments));
        } catch (\Throwable $exception) {
            report($exception);
        }

        $request->session()->forget($sessionKey);
    }

    private function removeFinalApplicationDocuments(array $paths): void
    {
        if (!$paths) {
            return;
        }

        try {
            Storage::disk('private')->delete($paths);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    public function approve(MemberApplication $membership)
    {
        $this->requireSaccoPermission('approve-membership');
        if ($membership->status === 'approved' && $membership->member) {
            throw ValidationException::withMessages([
                'application' => 'This application has already been approved.',
            ]);
        }

        DB::transaction(function () use ($membership) {
            $membership = MemberApplication::whereKey($membership->id)->lockForUpdate()->firstOrFail();
            if (!in_array($membership->status, ['pending', 'under_review'], true) || $membership->member()->exists()) {
                throw ValidationException::withMessages(['application' => 'Only pending or reviewed applications without a member can be approved.']);
            }
            $membership->update([
                'status' => 'approved',
                'approved_by' => auth()->id(),
                'approved_at' => now(),
                'review_notes' => request('review_notes'),
            ]);

            $newMember = $membership->member()->create([
                'member_application_id' => $membership->id,
                'membership_number' => $this->generateMembershipNumber(),

                'first_name' => $membership->first_name,
                'middle_name' => $membership->middle_name,
                'last_name' => $membership->last_name,

                'date_of_birth' => $membership->date_of_birth,
                'place_of_birth' => $membership->place_of_birth,

                'national_id' => $membership->national_id,
                'phone' => $membership->phone,
                'email' => $membership->email,

                'current_address' => $membership->current_address,
                'residential_address' => $membership->residential_address,

                'admission_date' => now()->toDateString(),
                'approved_by' => auth()->id(),
                'approved_at' => now(),

                'status' => 'active',
                'is_active' => true,
            ]);

            // Reuse an existing login without overwriting its credentials or profile.
            $user = User::firstOrCreate(['email' => $membership->email], [
                'name' => "{$newMember->first_name} {$newMember->last_name}",
                'phone' => $membership->phone,
                'employee_number' => null,
                'password' => $membership->phone,
                'is_active' => 1,
            ]);
            $roleId = Role::where('key_name', 'member')->value('id');
            $user->roles()->syncWithoutDetaching([$roleId]);

            $newMember->update(['user_id' => $user->id]);

            return $newMember;
        });

        return redirect()
            ->route('memberships.show', $membership)
            ->with('success', 'The application was approved and the member account created.');
    }


    public function reject(MemberApplication $membership)
    {
        $this->requireSaccoPermission('approve-membership');
        DB::transaction(fn() => $membership->update([
            'rejected_by' => auth()->id(),
            'rejected_at' => now(),
            'rejection_reason' => request('rejection_reason'),
            'review_notes' => request('review_notes'),
            'status' => 'rejected',
        ]));

        return redirect()
            ->route('memberships.show', $membership)
            ->with('success', 'The application has been rejected.');
    }

    public function review(MemberApplication $membership)
    {
        $this->requireSaccoPermission('approve-membership');
        DB::transaction(fn() => $membership->update([
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
            'status' => 'under_review',
        ]));

        return redirect()
            ->route('memberships.show', $membership)
            ->with('success', 'The application has been placed under review.');
    }

    public function verifyKyc(MemberApplication $membership)
    {
        $this->requireSaccoPermission('approve-membership');
        $member = $membership->member;
        abort_unless($member, 404);
        abort_if($member->kyc_status === 'complete' || !$member->kyc_submitted_at, 403);

        $missing = [];
        foreach (['date_of_birth', 'place_of_birth', 'national_id', 'phone', 'email', 'residential_address'] as $field) {
            $value = trim((string) ($member->{$field} ?? ''));
            if ($value === '' || strpos($value, 'PILOT-PENDING-') === 0 || strpos($value, '@upenyo.invalid') !== false) $missing[] = $field;
        }
        foreach (['next_of_kin_name', 'next_of_kin_id', 'next_of_kin_relationship', 'national_id_front', 'national_id_back'] as $field) {
            if (trim((string) ($membership->{$field} ?? '')) === '') $missing[] = $field;
        }
        if (!$member->kyc_submitted_at) $missing[] = 'member KYC submission';
        if ($missing) throw ValidationException::withMessages(['kyc' => 'KYC cannot be verified until all required details and both ID documents are submitted. Missing: ' . implode(', ', $missing) . '.']);

        DB::transaction(function () use ($membership, $member) {
            $member->update(['kyc_status' => 'complete', 'kyc_verified_at' => now(), 'kyc_verified_by' => auth()->id()]);
            $membership->update(['kyc_status' => 'complete']);
        });

        return redirect()->route('memberships.show', $membership)->with('success', 'Member KYC has been verified. The member can now access member workflows.');
    }


    private function normalizeApplicationData(array $payload): array
    {
        $trimFields = [
            'last_name',
            'middle_name',
            'first_name',
            'place_of_birth',
            'employer_name',
            'working_station',
            'designation',
            'business_name',
            'business_nature',
            'next_of_kin_name',
            'next_of_kin_relationship',
        ];

        foreach ($trimFields as $field) {
            if (!array_key_exists($field, $payload) || !is_string($payload[$field])) {
                continue;
            }

            $payload[$field] = trim($payload[$field]) ?: null;
        }

        if (!empty($payload['national_id'])) {
            $payload['national_id'] = strtoupper(trim($payload['national_id']));
        }

        if (!empty($payload['next_of_kin_id'])) {
            $payload['next_of_kin_id'] = strtoupper(trim($payload['next_of_kin_id']));
        }

        if (!empty($payload['email'])) {
            $payload['email'] = strtolower(trim($payload['email']));
        }

        foreach (['phone', 'employer_phone', 'business_phone'] as $field) {
            if (!empty($payload[$field])) {
                $payload[$field] = $this->normalizePhone($payload[$field]);
            }
        }

        return $payload;
    }

    private function generateApplicationNumber(): string
    {
        return sprintf(
            'MAPP-%s-%s',
            now()->format('Y'),
            strtoupper((string) Str::ulid())
        );
    }

    private function normalizePhone(string $phone): string
    {
        return preg_replace('/(?!^\+)[^\d]/', '', trim($phone));
    }

    private function generateMembershipNumber(): string
    {
        $year = now()->format('Y');
        $prefix = strtoupper((string) saccoSetting('MEMBERSHIP_NUMBER_PREFIX', 'MEM'));
        $sequenceLength = (int) saccoSetting('MEMBERSHIP_NUMBER_SEQUENCE_LENGTH', 6);

        $lastMembershipNumber = Member::query()
            ->where('membership_number', 'like', "{$prefix}-{$year}-%")
            ->lockForUpdate()
            ->orderByDesc('id')
            ->value('membership_number');

        $lastSequence = 0;
        if ($lastMembershipNumber && preg_match('/-(\d+)$/', $lastMembershipNumber, $matches)) {
            $lastSequence = (int) $matches[1];
        }

        return sprintf(
            "{$prefix}-%s-%0{$sequenceLength}d",
            $year,
            $lastSequence + 1
        );
    }
}
