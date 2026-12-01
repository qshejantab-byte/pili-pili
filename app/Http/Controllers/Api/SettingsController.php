<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\LogoStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class SettingsController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function show(): JsonResponse
    {
        return response()->json(Setting::current()->toApi());
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'venue_name' => ['sometimes', 'required', 'string', 'max:120'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^\+?[0-9 ()\-]{6,30}$/'],
            'receipt_footer' => ['sometimes', 'nullable', 'string', 'max:255'],
            'idle_timeout_minutes' => ['sometimes', 'integer', 'min:'.Setting::MIN_IDLE_MINUTES, 'max:'.Setting::MAX_IDLE_MINUTES],
            'day_starts_hour' => ['sometimes', 'integer', 'between:0,12'],
            // Where devices find the venue agent when the internet is down (HTTPS on the venue network).
            'agent_lan_url' => ['sometimes', 'nullable', 'string', 'max:200', 'regex:#^https?://[A-Za-z0-9.\-]+(:\d{2,5})?/?$#'],
            'default_locale' => ['sometimes', Rule::in(['en', 'fr'])],
            'ticket_locale' => ['sometimes', Rule::in(['en', 'fr'])],
            'service_charge_enabled' => ['sometimes', 'boolean'],
            'service_charge_percent' => ['sometimes', 'numeric', 'min:0', 'max:'.Setting::MAX_SERVICE_CHARGE_PERCENT, 'decimal:0,2'],
            'service_charge_optional' => ['sometimes', 'boolean'],
            'tips_enabled' => ['sometimes', 'boolean'],
        ]);

        $settings = Setting::current();
        $settings->fill($data);
        $changed = array_keys($settings->getDirty());

        if ($changed !== []) {
            $before = array_intersect_key($settings->getOriginal(), array_flip($changed));
            $settings->save();
            $this->audit->record('settings.updated', $settings, $before, $settings->only($changed));
        }

        return $this->show();
    }

    public function uploadLogo(Request $request, LogoStore $logos): JsonResponse
    {
        $request->validate([
            'logo' => ['required', 'file', 'max:2048', 'mimes:png,jpg,jpeg,webp', 'dimensions:max_width=4000,max_height=4000'],
        ]);

        $settings = Setting::current();
        $old = $settings->logo_path;
        $settings->logo_path = $logos->store($request->file('logo'));
        $settings->save();
        $logos->delete($old);

        $this->audit->record('settings.logo_updated', $settings, ['logo_path' => $old], ['logo_path' => $settings->logo_path]);

        return $this->show();
    }

    public function deleteLogo(LogoStore $logos): JsonResponse
    {
        $settings = Setting::current();
        $old = $settings->logo_path;

        if ($old !== null) {
            $settings->logo_path = null;
            $settings->save();
            $logos->delete($old);
            $this->audit->record('settings.logo_removed', $settings, ['logo_path' => $old], ['logo_path' => null]);
        }

        return $this->show();
    }

    /** Public: the logo is printed on bills and shown before login, so it is not secret. */
    public function logo(): Response
    {
        $path = Setting::current()?->logo_path;
        abort_if($path === null || ! Storage::disk(LogoStore::DISK)->exists($path), 404);

        return Storage::disk(LogoStore::DISK)->response($path, 'logo.png', ['Content-Type' => 'image/png']);
    }
}
