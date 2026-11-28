<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class WelcomeController extends Controller
{
    public function index(Request $request): RedirectResponse|Response
    {
        if ($request->user() !== null) {
            return redirect()->route('dashboard');
        }

        return Inertia::render('Public/Welcome', [
            'trialUrl' => route('trial.index'),
            'loginUrl' => route('login'),
        ]);
    }
}
