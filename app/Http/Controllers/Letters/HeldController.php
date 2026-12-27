<?php

namespace App\Http\Controllers\Letters;

use App\Domain\Letters\Models\LetterSigner;
use App\Domain\Letters\Services\AppointmentAcceptance;
use App\Domain\Letters\Services\LetterAcceptance;
use App\Domain\Letters\Services\LetterSigning;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The one page open to someone who has not accepted their appointment letter: open the letter, or sign out. */
class HeldController extends Controller
{
    public function __invoke(Request $request, AppointmentAcceptance $acceptance, LetterSigning $signing): Response|RedirectResponse
    {
        $held = $acceptance->holding($request->user());
        if ($held === null) {
            return redirect()->to('/admin');
        }
        $signer = $held->signers->first(fn (LetterSigner $s) => $s->isEmployee());
        $inHumiq = $signing->driverOf($held)->signsInHumiq();

        return response()->view('letters.held', [
            'number' => $held->letter->number,
            'link' => $signer !== null && $signing->mayAct($signer->setRelation('request', $held)) ? LetterAcceptance::link($signer) : null,
            'elsewhere' => ! $inHumiq && $held->isOpen(),
        ])->header('Cache-Control', 'no-store, private');
    }
}
