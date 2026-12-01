<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use App\Models\Roles\Role;
use App\Models\User;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class UsersController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            $this->requireSaccoPermission('manage-users');
            return $next($request);
        })->except(['active_profile', 'update_active_profile', 'delete_profile_pic']);
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        $excludedIds = array_filter([auth()->id(), config('app.super_user_id')]);
        $users = User::whereNotIn('id', $excludedIds)
            ->latest()
            ->get();

        return view('users.index', compact('users'));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        $roles = Role::where('is_active', true)->orderBy('name')->get();

        return view('users.create', compact('roles'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:255', 'unique:users,phone'],
            'employee_number' => ['nullable', 'string', 'max:255', 'unique:users,employee_number'],
            'password' => ['required', 'string', 'min:' . saccoSetting('PASSWORD_MIN_LENGTH', 10), 'confirmed'],
            'is_active' => ['nullable', 'boolean'],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['integer', 'exists:roles,id'],
        ]);

        try {
            DB::transaction(function () use ($validated, &$user) {

                $user = User::create([
                    'name' => $validated['name'],
                    'email' => $validated['email'],
                    'phone' => $validated['phone'] ?? null,
                    'employee_number' => $validated['employee_number'] ?? null,
                    'password' => $validated['password'],
                    'is_active' => $validated['is_active'] ?? false,
                ]);

                $user->roles()->sync($validated['roles']);
            });

            return redirect()
                ->route('users.show', $user->id)
                ->with('success', 'User created successfully.');

        } catch (Exception $e) {
            return errorHandler(
                'Error creating user. Please try again.',
                $e
            );
        }
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show(User $user)
    {
        $user->load('roles');
        return view('users.view', compact('user'));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit(User $user)
    {
        $roles = Role::where('is_active', true)->orderBy('name')->get();

        $user->load('roles');

        return view('users.edit', compact('user', 'roles'));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, User $user)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($user->id),
            ],
            'phone' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('users', 'phone')->ignore($user->id),
            ],
            'employee_number' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('users', 'employee_number')->ignore($user->id),
            ],
            'password' => ['nullable', 'string', 'min:' . saccoSetting('PASSWORD_MIN_LENGTH', 10), 'confirmed'],
            'is_active' => ['nullable', 'boolean'],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['integer', 'exists:roles,id'],
        ]);

        try {
            DB::transaction(function () use ($validated, $user) {

                $data = [
                    'name' => $validated['name'],
                    'email' => $validated['email'],
                    'phone' => $validated['phone'] ?? null,
                    'employee_number' => $validated['employee_number'] ?? null,
                    'is_active' => $validated['is_active'] ?? false,
                ];

                if (!empty($validated['password'])) {
                    $data['password'] = $validated['password'];
                }

                $user->update($data);

                $user->roles()->sync($validated['roles']);
            });

            return redirect()
                ->route('users.show', $user->id)
                ->with('success', 'User updated successfully.');

        } catch (Exception $e) {
            return errorHandler(
                'Error updating user. Please try again.',
                $e
            );
        }
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy(User $user)
    {
        //
    }

    public function deactivate($id)
    {
        try {

            DB::transaction(fn() => User::find($id)->update(['is_active' => 0]));

            return back()->with(['success' => 'User deactivated successfully']);
        } catch (\Exception $th) {
            return errorHandler('Error deactivating user. Trya again later', $th);
        }
    }

    public function activate($id)
    {
        try {

            DB::transaction(fn() => User::find($id)->update(['is_active' => 1]));

            return back()->with(['success' => 'User activated successfully']);
        } catch (\Exception $th) {
            return errorHandler('Error activating user. Trya again later', $th);
        }
    }

    /**
     * Display active user profile.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function active_profile()
    {
        $user = User::with('roles')->find(auth()->id());
        $role = optional($user ? $user->roles->first() : null);

        return view('users.active_profile', compact('user', 'role'));
    }

    /**
     * Update Active Profile
     */
    public function update_active_profile(Request $request, User $user)
    {
        abort_unless((int) $user->id === (int) auth()->id(), 403);
        if ($request->has('current_password') || $request->has('password') || $request->has('confirm_password')) {
            $request->validate([
                'current_password' => 'required',
                'password' => 'required|string|min:' . saccoSetting('PASSWORD_MIN_LENGTH', 10),
                'confirm_password' => 'required|same:password',
            ]);
            $isValid = password_verify($request->input('current_password'), auth()->user()->password);
            if (!$isValid) {
                return errorHandler('Current password is invalid!');
            }

            try {
                $user->update(['password' => $request->input('password')]);
                return redirect()->back()->with(['success' => 'Password updated successfully']);
            } catch (\Throwable $th) {
                return errorHandler('Error updating Password!', $th);
            }
        }

        $request->validate([
            'email' => [
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($user->id),
            ],
            'phone' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('users', 'phone')->ignore($user->id),
            ],
        ]);
        $input = $request->only('email', 'phone');

        $validator = Validator::make($request->all(), [
            'profile_pic' => $request->profile_pic
                ? 'required|mimes:png,jpg,jpeg'
                : 'nullable',
        ]);
        if ($validator->fails()) {
            return errorHandler('Unsupported image format! Use png, jpg or jpeg');
        }

        $file = $request->file('profile_pic');
        if ($file) {
            $input['profile_pic'] = $this->uploadFile($file);
        }

        try {
            $user->update($input);
            return redirect()->back()->with(['success' => 'User Profile updated successfully']);
        } catch (\Throwable $th) {
            return errorHandler('Error updating User Profile!', $th);
        }
    }

    /**
     * Remove the image from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function delete_profile_pic(Request $request, User $user)
    {
        abort_unless((int) $user->id === (int) auth()->id(), 403);
        try {
            $this->deleteFile($user->profile_pic);
            $user->update(['profile_pic' => null]);
            return response()->json(['success' => true, 'message' => 'Profile Picture removed successfully', 'redirectTo' => route('users.active_profile')]);
        } catch (\Throwable $th) {
            return response()->json(['success' => false, 'message' => $th->getMessage()], 500);
        }
    }

    /**
     * Upload file to storage
     */
    public function uploadFile($file)
    {
        $file_name = time() . '_' . $file->getClientOriginalName();
        $file_path = 'images' . DIRECTORY_SEPARATOR . 'users' . DIRECTORY_SEPARATOR;
        Storage::disk('public')->put($file_path . $file_name, file_get_contents($file->getRealPath()));
        return $file_name;
    }

    /**
     * Delete file from storage
     */
    public function deleteFile($file_name)
    {
        $file_path = 'images' . DIRECTORY_SEPARATOR . 'users' . DIRECTORY_SEPARATOR;
        $file_exists = Storage::disk('public')->exists($file_path . $file_name);
        if ($file_exists) Storage::disk('public')->delete($file_path . $file_name);
        return $file_exists;
    }
}
