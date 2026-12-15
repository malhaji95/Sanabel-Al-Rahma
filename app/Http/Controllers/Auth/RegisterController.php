<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Donor;
use App\Models\Role;
use App\Models\User;
use App\Services\IdentityFormat;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/*
 | T-337 — «احتاج ان يتم اتاحة انشاء حساب للمتبرع من الواجهة بحيث يقدر يسجل
 | دخول عليه ويتابع تبرعاته حاليا يوجد فقط خيار تسجيل الدخول بدون تسجيل حساب
 | جديد», 2 December.
 |
 | The front end had a login and nothing behind it: every donor account in the
 | system had been made by hand in the panel. A donor who gave as a guest had
 | a `donors` row and no way to ever see it.
 |
 | Two things it is deliberately not:
 |
 | It is not an account for anybody but a donor. The role is fixed here and
 | not taken from the form, so the one public form that creates accounts
 | cannot be asked for a delegate's.
 |
 | It does not verify the address. Nothing is sent to it and nothing waits on
 | it: a donor account reads the donor's own giving and the masked list every
 | visitor already sees, so an unverified address costs the association
 | nothing it was not already giving away. The telephone is the identifier
 | that matters here, for the reason below.
 */
class RegisterController extends Controller
{
    public function show(): View
    {
        return view('auth.register');
    }

    public function store(Request $request): RedirectResponse
    {
        /*
         | T-464 — the phone field opens on «+963 », so a box nobody typed in
         | reaches here holding a country code and passes 'required'. Read the
         | way T-461 reads a guest's box, it is an empty box, and 'required'
         | refuses it as one: otherwise the first such registrant is keyed on
         | «963» and everybody after them is told the number is taken.
         */
        $phone = $request->input('phone');

        if (is_string($phone) && IdentityFormat::guestMsisdn($phone) === null) {
            $request->merge(['phone' => '']);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:160', 'unique:users,email'],
            // T-339 — the same rule at every counter, and it is the rule
            // that carries a country: without one, two donors in two
            // countries are one row.
            'phone' => ['required', 'string', IdentityFormat::phoneRule()],
            'password' => ['required', 'confirmed', Password::min(8)],
        ]);

        $phone = (string) IdentityFormat::msisdn($data['phone']);

        /*
         | T-108 made the telephone the thing that says a returning guest is
         | the same donor, so that a donor who gives every month is one row
         | rather than twelve. Registering is that same act — the same person
         | coming back — so it reads the same key, and the donor sees the
         | giving they already did.
         |
         | The cost, stated plainly: somebody who knows a telephone number can
         | claim the giving history behind it. Two things bound it. A row that
         | already belongs to an account is never taken over, and the link is
         | written to the audit log, because `Donor` is auditable. Closing it
         | properly needs a code sent to the telephone, and there is no SMS
         | gateway in phase one.
         */
        $existing = Donor::query()->where('phone_hash', Donor::hashPhone($phone))->first();

        if ($existing && $existing->user_id !== null) {
            throw ValidationException::withMessages(['phone' => __('sanabel.auth.phone_taken')]);
        }

        $role = Role::query()->where('key', 'donor')->first();

        if (! $role) {
            throw ValidationException::withMessages(['email' => __('sanabel.auth.no_donor_role')]);
        }

        $user = DB::transaction(function () use ($data, $phone, $existing, $role): User {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                // Hashed by the model's own cast, which does not hash twice.
                'password' => $data['password'],
                'role_id' => $role->id,
                'is_active' => true,
            ]);

            if ($existing) {
                // The name they gave at the counter stands; the address is new
                // information and the account is now the way back to the row.
                $existing->update(['user_id' => $user->id, 'email' => $data['email']]);

                return $user;
            }

            Donor::create([
                'user_id' => $user->id,
                'name_ar' => $data['name'],
                'email' => $data['email'],
                'phone_encrypted' => $phone,
                'phone_hash' => Donor::hashPhone($phone),
            ]);

            return $user;
        });

        Auth::login($user, remember: true);
        $request->session()->regenerate();

        return redirect()->route('donor.portal');
    }
}
