<?php

declare(strict_types=1);

namespace Plugins\TwofaFixture;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use TheNguyen\CMS\Security\AdminAuth\AdminAuthException;
use TheNguyen\CMS\Security\AdminAuth\AdminAuthGate;

final class ChallengeController
{
    public function show(): Response
    {
        return response('<form method="post" action="/twofa-fixture/challenge"><input type="hidden" name="_token" value="'.e(csrf_token()).'">'
            .'<label for="code">Authentication code</label><input id="code" name="code" inputmode="numeric" autocomplete="one-time-code"><button>Verify</button></form>');
    }

    public function verify(Request $request, AdminAuthGate $gate, TotpProvider $provider): Response
    {
        $secret = TotpProvider::secretFor($request->user());
        $step = $secret === null ? null : Totp::verify($secret, (string) $request->input('code'), time());

        if ($step === null) {
            return response('Invalid or expired code.', 422);
        }

        try {
            return redirect()->to($gate->complete($request, $provider, 'totp:'.$step));
        } catch (AdminAuthException $e) {
            return response('Code refused ('.$e->reason.').', 422);
        }
    }
}
