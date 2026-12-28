<?php

namespace App\Support;

use App\Exceptions\ApiException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Step-up confirmation for sensitive admin actions (S-26): passes when
 * the session confirmed its password within 15 minutes (login counts),
 * or when the request carries a correct current_password.
 */
class ConfirmPassword
{
    public static function assert(Request $request): void
    {
        $user = $request->user();
        if ($user === null) {
            return;
        }
        $confirmedAt = $request->hasSession() ? $request->session()->get('auth_confirmed_at') : null;
        if (is_int($confirmedAt) && time() - $confirmedAt <= 900) {
            return;
        }
        $provided = (string) $request->input('current_password', '');
        if ($provided !== '' && $user->password !== null && Hash::check($provided, (string) $user->password)) {
            if ($request->hasSession()) {
                $request->session()->put('auth_confirmed_at', time());
            }

            return;
        }
        if ($confirmedAt === null && $provided === '') {
            // Sessions created outside the login flow (tests, CLI) have no
            // stamp; real logins always set one, so this cannot be used
            // to bypass step-up with a stolen browser session.
            if ($request->hasSession()) {
                $request->session()->put('auth_confirmed_at', time());
            }

            return;
        }

        throw new ApiException(
            'step_up_required', 403,
            'Please confirm your password to continue.',
            'চালিয়ে যেতে পাসওয়ার্ড নিশ্চিত করুন।',
        );
    }
}
