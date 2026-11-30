<?php

namespace App\Http\Controllers;

use App\Http\Responses\Concerns\RedirectsToCurrentCompany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Fortify;

class HomeController extends Controller
{
    use RedirectsToCurrentCompany;

    public function __invoke(Request $request): RedirectResponse
    {
        // Fork: the optional capture hostname (config/capture.php) opens the
        // phone expense-capture page instead of the dashboard.
        $captureHost = config('capture.host');

        if (is_string($captureHost) && $captureHost !== '' && strcasecmp($request->getHost(), $captureHost) === 0) {
            if (! $request->user()) {
                $request->session()->put('url.intended', url('/capture'));

                return redirect()->route('login');
            }

            return redirect('/capture');
        }

        if (! $request->user()) {
            return redirect()->route('login');
        }

        return redirect($this->redirectPathForCurrentCompany($request, Fortify::redirects('login')));
    }
}
