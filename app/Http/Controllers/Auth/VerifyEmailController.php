<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

class VerifyEmailController extends Controller
{
    /**
     * Aktivasi akun lewat tautan bertanda tangan (signed URL).
     * GET /email/verify/{id}/{hash}
     */
    public function __invoke(Request $request, int $id, string $hash): RedirectResponse
    {
        abort_unless(URL::hasValidSignature($request), 403);

        $user = User::find($id);

        abort_unless(
            $user !== null && hash_equals(sha1($user->getEmailForVerification()), $hash),
            403,
        );

        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        return redirect()
            ->route('login')
            ->with('status', 'Akun berhasil diaktifkan. Silakan login.');
    }
}
