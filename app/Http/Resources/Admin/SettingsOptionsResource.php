<?php

namespace App\Http\Resources\Admin;

use App\Http\Requests\Admin\UpdateSettingsRequest;
use App\Models\User;
use App\Support\Payments\PaymentGatewayRegistry;
use App\Support\Payments\SystemProcessor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * WS-02 (admin) — the settings form dropdowns.
 *
 * The lists live on {@see UpdateSettingsRequest}, next to the rules that
 * validate them, so the SPA's selectable values and the validator can never
 * drift apart; this resource only shapes them (and turns the frequency map
 * into the `value`/`label` pairs the SPA renders).
 */
final class SettingsOptionsResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'og_types' => UpdateSettingsRequest::OG_TYPES,
            // The processors the platform can take every business's money
            // through. Same source as the validation rule above, so the picker
            // and the validator cannot drift.
            'system_payment_processors' => collect(SystemProcessor::selectableCodes())
                ->map(fn (string $code) => [
                    'value' => $code,
                    'label' => (string) (PaymentGatewayRegistry::get($code)['name'] ?? $code),
                ])
                ->values()
                ->all(),
            // Non-null only when a processor *is* selected and this build cannot
            // run it: the one state the switch can be in where nothing works and
            // the value alone does not explain why.
            'system_processor_problem' => SystemProcessor::unavailableReason(),
            'greeting_modal_frequencies' => collect(UpdateSettingsRequest::GREETING_FREQUENCIES)
                ->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])
                ->values()
                ->all(),
            'system_alert_frequencies' => collect(UpdateSettingsRequest::ALERT_FREQUENCIES)
                ->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])
                ->values()
                ->all(),
            // Who may be chosen as an alert recipient: active platform admins
            // only. Same eligibility the send applies, so the picker cannot
            // offer someone the service would then filter out.
            'admin_alert_candidates' => User::query()
                ->whereIn('role', [User::ROLE_SUPERADMIN, User::ROLE_ADMIN])
                ->whereNull('business_id')
                ->where('status', 'active')
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'role'])
                ->map(fn (User $user) => [
                    'id' => (int) $user->id,
                    'name' => (string) $user->name,
                    'email' => (string) $user->email,
                    'role' => (string) $user->role,
                ])
                ->values()
                ->all(),
        ];
    }
}
