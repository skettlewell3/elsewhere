<?php

namespace App\Http\Controllers;

use App\Models\App;
use App\Models\AppMembership;
use App\Services\Apps\AppDeactivationService;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

class AppDeactivationController extends Controller
{
    public function show(App $app): View|RedirectResponse
    {
        if (! Auth::guard('web')->check()) {
            return redirect()->guest(route('login'));
        }

        if ($app->status !== 'active') {
            return redirect()
                ->route('discover')
                ->with(
                    'app_launch_message',
                    "{$app->name} is not currently available."
                );
        }

        $user = Auth::guard('web')->user();

        $membership = AppMembership::query()
            ->where('auth_id', $user->auth_id)
            ->where('app_id', $app->app_id)
            ->first();

        if ($membership?->status !== 'active') {
            return redirect()
                ->route('discover')
                ->with(
                    'app_launch_message',
                    "Your {$app->name} membership cannot be deactivated."
                );
        }

        return view('pages.apps.deactivate', [
            'app' => $app,
        ]);
    }

    public function store(
        App $app,
        AppDeactivationService $deactivation
    ): RedirectResponse {
        if (! Auth::guard('web')->check()) {
            return redirect()->guest(route('login'));
        }

        $user = Auth::guard('web')->user();

        try {
            $deactivation->deactivate($user, $app);
        } catch (DomainException $exception) {
            return redirect()
                ->route('discover')
                ->with(
                    'app_launch_message',
                    $exception->getMessage()
                );
        }

        return redirect()
            ->route('discover')
            ->with([
                'app_launch_message' =>
                    "{$app->name} profile deactivated. You can reactivate it anytime from Discover.",
                'app_launch_type' => 'success',
            ]);
    }
}
