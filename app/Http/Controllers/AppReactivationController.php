<?php

namespace App\Http\Controllers;

use App\Models\App;
use App\Models\AppMembership;
use App\Services\Apps\AppReactivationService;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

class AppReactivationController extends Controller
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

        if ($membership?->status === 'active') {
            return redirect()->route('apps.launch', $app);
        }

        if (
            $membership?->status !== 'deactivated' ||
            $membership->registered_at === null
        ) {
            return redirect()
                ->route('discover')
                ->with(
                    'app_launch_message',
                    "Your {$app->name} membership cannot be reactivated."
                );
        }

        return view('pages.apps.reactivate', [
            'app' => $app,
        ]);
    }

    public function store(
        App $app,
        AppReactivationService $reactivation
    ): RedirectResponse {
        if (! Auth::guard('web')->check()) {
            return redirect()->guest(route('login'));
        }

        $user = Auth::guard('web')->user();

        try {
            $reactivation->reactivate($user, $app);
        } catch (DomainException $exception) {
            return redirect()
                ->route('discover')
                ->with(
                    'app_launch_message',
                    $exception->getMessage()
                );
        }

        return redirect()->route('apps.launch', $app);
    }
}
