<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\FamilyActivation;
use App\Services\IdentityFormat;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/*
 | T-442 — the page a family opens its own account on.
 |
 | Every link that cannot be used — never issued, expired, used, revoked or
 | locked — is answered by the same page with the same status, so the address
 | says nothing about whether a file stands behind it. The page itself shows
 | nothing of the file: not a name, not a number, not a village.
 |
 | The token is in the address, so these pages are on the no-store list
 | (`sanabel.security.no_store.paths`) and do not repeat their own address in
 | the card a link preview draws.
 */
class FamilyActivationController extends Controller
{
    public function __construct(private readonly FamilyActivation $activation) {}

    public function show(#[\SensitiveParameter] string $token): Response
    {
        if (! $this->activation->usable($token)) {
            return $this->closed();
        }

        return response()->view('auth.activate', ['token' => $token]);
    }

    public function store(Request $request, #[\SensitiveParameter] string $token): Response|RedirectResponse
    {
        if (! $this->activation->usable($token)) {
            return $this->closed();
        }

        // ٧٣٩١ typed on an Arabic keyboard is 7391, as everywhere else on the
        // site; the four-digit rule below then reads the digits.
        if (is_string($request->input('last4'))) {
            $request->merge(['last4' => IdentityFormat::digits($request->input('last4')) ?? '']);
        }

        $data = $request->validate([
            'last4' => ['required', 'string', 'regex:/^[0-9]{4}$/'],
            'email' => ['required', 'email', 'max:160', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(8)],
        ], [
            'last4.required' => __('sanabel.family_activation.last4_format'),
            'last4.regex' => __('sanabel.family_activation.last4_format'),
        ]);

        try {
            $result = $this->activation->redeem($token, $data['last4'], $data['email'], $data['password']);
        } catch (UniqueConstraintViolationException $taken) {
            // Another account took the address between the check above and
            // the insert. The same answer the check gives — and no report,
            // whose SQL would carry the address into the log (rule 10).
            if (! str_contains($taken->getMessage(), 'users_email_unique')) {
                throw $taken;
            }

            throw ValidationException::withMessages([
                'email' => __('validation.unique', ['attribute' => 'email']),
            ]);
        }

        if ($result['outcome'] === 'wrong') {
            throw ValidationException::withMessages([
                'last4' => __('sanabel.family_activation.wrong_digits', ['count' => $result['remaining']]),
            ]);
        }

        if ($result['outcome'] !== 'activated') {
            return $this->closed();
        }

        Auth::login($result['user']);
        $request->session()->regenerate();

        return redirect()->route('family.portal');
    }

    private function closed(): Response
    {
        return response()->view('auth.activate-closed', [], 404);
    }
}
