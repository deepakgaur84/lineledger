<?php

namespace App\Http\Responses\Concerns;

use App\Models\User;
use Illuminate\Support\Facades\URL;

trait RedirectsToCurrentCompany
{
    /**
     * Fork: on the capture hostname (config/capture.php) a login always lands on
     * the phone capture page, whatever address the session remembered — a stale
     * "intended" address left a 403 right after login.
     */
    protected function captureLoginPath($request, string $default): string
    {
        $captureHost = config('capture.host');

        if (is_string($captureHost) && $captureHost !== '' && strcasecmp($request->getHost(), $captureHost) === 0) {
            $request->session()->forget('url.intended');

            return '/capture';
        }

        return $default;
    }

    protected function redirectPathForCurrentCompany($request, string $redirect): string
    {
        $company = $this->currentCompany($request);

        if (! $company) {
            $user = $request->user();

            return route($user instanceof User ? $user->companylessLandingRoute() : 'welcome.create-company', absolute: false);
        }

        URL::defaults(['company' => $company->slug]);

        return "/{$company->slug}{$redirect}";
    }

    protected function currentCompany($request)
    {
        $user = $request->user();

        if (! $user) {
            return null;
        }

        return $user->currentCompany ?? $user->personalCompany();
    }
}
