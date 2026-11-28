<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Controllers\Auth\GoogleAuthController;
use App\Support\Trials\TrialDraft;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

final class TrialController extends Controller
{
    public function index(Request $request): RedirectResponse|Response
    {
        if ($request->user() !== null) {
            return redirect()->route('dashboard');
        }

        return Inertia::render('Public/Trial', [
            'trialUrl' => route('trial.index'),
            'loginUrl' => route('login'),
            'registerUrl' => route('register'),
            'prepareUrl' => route('trial.prepare'),
            'googleUrl' => route('google.redirect'),
            'googleEnabled' => GoogleAuthController::isEnabled(),
            'units' => $this->unitOptions(),
            'currencies' => $this->currencyOptions(),
            'timezones' => $this->timezoneOptions(),
            'defaultCurrency' => (string) config('resto.currency.code', 'XOF'),
            'defaultTimezone' => (string) config('resto.timezone', 'Africa/Abidjan'),
        ]);
    }

    public function prepare(Request $request): RedirectResponse
    {
        $validated = Validator::make($request->all(), TrialDraft::rules())->validate();

        /** @var array<string, mixed> $draft */
        $draft = $validated['draft'] ?? [];

        $request->session()->put(TrialDraft::SESSION_KEY, TrialDraft::normalize($draft));

        return back()->with('trialPrepared', true);
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function unitOptions(): array
    {
        return DB::table('units')
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['code', 'name'])
            ->map(fn ($unit) => ['value' => $unit->code, 'label' => $unit->name])
            ->all();
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function currencyOptions(): array
    {
        return DB::table('currencies')
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['code', 'name'])
            ->map(fn ($currency) => ['value' => $currency->code, 'label' => sprintf('%s — %s', $currency->code, $currency->name)])
            ->all();
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function timezoneOptions(): array
    {
        return DB::table('timezones')
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['name', 'label'])
            ->map(fn ($timezone) => ['value' => $timezone->name, 'label' => $timezone->label])
            ->all();
    }
}
