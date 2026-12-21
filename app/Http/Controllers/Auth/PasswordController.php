<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PasswordController extends Controller
{
    public function changeRequired(): View
    {
        return view('auth.change-required-password');
    }

    /**
     * Update the user's password.
     */
    public function update(Request $request): RedirectResponse
    {
        try {
            $validated = $request->validateWithBag('updatePassword', [
                'current_password' => ['required', 'string'],
                'password' => ['required', Password::defaults(), 'confirmed'],
                'password_confirmation' => ['required', 'same:password'],
            ], [
                'current_password.required' => 'Password saat ini wajib diisi.',
                'current_password.current_password' => 'Password saat ini tidak sesuai.',
                'password.required' => 'Password baru wajib diisi.',
                'password.min' => 'Password baru minimal :min karakter.',
                'password.confirmed' => 'Konfirmasi password tidak cocok.',
                'password_confirmation.required' => 'Konfirmasi password baru wajib diisi.',
                'password_confirmation.same' => 'Konfirmasi password tidak cocok.',
            ]);

            $user = DB::transaction(function () use ($request, $validated): User {
                $user = User::query()->lockForUpdate()->findOrFail($request->user()->getAuthIdentifier());

                if (! Hash::check($validated['current_password'], $user->password)) {
                    throw ValidationException::withMessages([
                        'current_password' => 'Password saat ini tidak sesuai.',
                    ])->errorBag('updatePassword');
                }

                $user->password = $validated['password'];
                $user->save();

                return $user;
            });

            Auth::guard('web')->setUser($user);
        } catch (ValidationException $exception) {
            $request->session()->flash('profile_notification', [
                'type' => 'error',
                'message' => collect($exception->errors())->flatten()->first()
                    ?? 'Password belum dapat diperbarui.',
            ]);

            if ($request->user()?->isEmployee()) {
                $request->session()->flash('employee_profile_sheet', 'password');
                $request->session()->flash('employee_profile_password_errors', $exception->errors());
            }

            throw $exception;
        }

        return back()->with('profile_notification', [
            'type' => 'success',
            'message' => 'Password berhasil diperbarui.',
        ]);
    }
}
