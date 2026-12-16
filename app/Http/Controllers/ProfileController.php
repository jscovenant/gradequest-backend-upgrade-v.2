<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

class ProfileController extends Controller
{
    // View user profile
    public function show(Request $request)
    {
        return response()->json($request->user());
    }

    // Update user profile
    public function update(Request $request)
    {
        $user = User::find(Auth::id());
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $rules = [
            'firstname' => 'required|string|max:50',
            'surname'   => 'required|string|max:50',
            'phone'     => 'nullable|string|max:20',
            'address'   => 'nullable|string|max:255',
            'photo'     => 'nullable|image|mimes:jpg,jpeg,png,webp|max:2048',
        ];

        // If email is explicitly passed, validate uniqueness
        if ($request->has('email') && !empty($request->email)) {
            $rules['email'] = 'required|email|unique:users,email,' . $user->id;
        }

        $validated = $request->validate($rules);

        if (!isset($validated['email'])) {
            $validated['email'] = $user->email;
        }

        if ($request->hasFile('photo')) {
            $filename = time() . '_' . $request->photo->getClientOriginalName();

            if ($user->photo && file_exists(public_path(parse_url($user->photo, PHP_URL_PATH)))) {
                @unlink(public_path(parse_url($user->photo, PHP_URL_PATH)));
            }

            // Save directly to public/uploads/user
            $request->photo->move(public_path('uploads/user'), $filename);

            // Save the public URL in the DB
            $validated['photo'] = asset('uploads/user/' . $filename);
        }

        $user->update($validated);

        return response()->json($user);
    }

    public function updatePassword(Request $request)
    {
        $user = User::find(Auth::id());
        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $rateKey = 'update-pwd:' . $user->id;
        if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($rateKey, 5)) {
            $seconds = \Illuminate\Support\Facades\RateLimiter::availableIn($rateKey);
            return response()->json([
                'message' => "Too many password change attempts. Please try again in {$seconds} seconds.",
            ], 429);
        }

        $validator = Validator::make($request->all(), [
            'email'            => 'nullable|string|email',
            'old_password'     => 'nullable|string',
            'current_password' => 'nullable|string',
            'new_password'     => 'nullable|string|min:8|confirmed',
            'password'         => 'nullable|string|min:8|confirmed',
        ]);

        if ($validator->fails()) {
            \Illuminate\Support\Facades\RateLimiter::hit($rateKey, 300);
            return response()->json(['errors' => $validator->errors()], 422);
        }

        // 1. Strict Email Verification
        // If email is provided, it MUST match the authenticated user's registered email
        if ($request->filled('email')) {
            $enteredEmail = strtolower(trim((string) $request->email));
            $registeredEmail = strtolower(trim((string) $user->email));

            if ($enteredEmail !== $registeredEmail) {
                \Illuminate\Support\Facades\RateLimiter::hit($rateKey, 300);
                return response()->json([
                    'message' => 'The entered email address does not match your registered account email.',
                ], 422);
            }
        }

        // 2. Resolve new password
        $newPassword = $request->input('new_password') ?? $request->input('password');
        if (empty($newPassword) || strlen($newPassword) < 8) {
            return response()->json([
                'message' => 'The new password must be at least 8 characters long.',
            ], 422);
        }

        // 3. Verify current password if provided, or require email verification
        $currentPwd = $request->input('old_password') ?? $request->input('current_password');
        if ($currentPwd !== null && $currentPwd !== '') {
            if (!Hash::check($currentPwd, $user->password)) {
                \Illuminate\Support\Facades\RateLimiter::hit($rateKey, 300);
                return response()->json(['message' => 'Current password is incorrect.'], 422);
            }
        } elseif (!$request->filled('email') && !empty($user->password)) {
            return response()->json([
                'message' => 'Please enter your registered account email or current password to verify your identity.',
            ], 422);
        }

        // 4. Update password and clear default password flags
        $user->password = Hash::make($newPassword);
        $user->default_password = null;
        $user->force_password_change = false;
        $user->password_changed_at = now();
        $user->save();

        \Illuminate\Support\Facades\RateLimiter::clear($rateKey);

        return response()->json([
            'success' => true,
            'message' => 'Password updated successfully.',
        ], 200);
    }

}
