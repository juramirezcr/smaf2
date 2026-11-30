<?php

namespace App\Http\Middleware;

use App\Models\SipIpBlock;
use App\Support\Timezones;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'client_id' => $user->client_id,
                    'name' => $user->name,
                    'username' => $user->username,
                    'email' => $user->email,
                    'email_verified_at' => $user->email_verified_at,
                    'role' => $user->role,
                    'clientName' => $user->client?->name,
                    'isSystemAdmin' => $user->isSystemAdmin(),
                    'readOnly' => $user->read_only,
                    'timezone' => $user->timezone,
                    'effectiveTimezone' => $user->effectiveTimezone(),
                    'alertSound' => $user->alert_sound,
                ] : null,
            ],
            'timezoneOptions' => $user ? Timezones::options() : [],
            // Bloqueos automáticos de las últimas 24 horas, para avisar en el menú.
            'sipAutoBlocks' => fn () => $user?->isSystemAdmin()
                ? SipIpBlock::query()->active()->whereNull('user_id')->where('created_at', '>=', now()->subDay())->count()
                : 0,
        ];
    }
}
