<?php

namespace App\Http\Requests\Admin;

use App\Models\Store;
use App\Models\User;
use App\Services\Subscription\PlatformBillingGateway;
use App\Support\Payments\SystemProcessor;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * WS-02 (admin) — the platform settings save payload.
 *
 * One screen saves every field, so one rule set covers the whole form.
 * Deliberate differences from the legacy screen (admin-dashboard-config audit,
 * corrections C2/C5):
 *  - `og_type` and `greeting_modal_frequency` are enum-validated instead of
 *    stored as arbitrary strings.
 *  - the write-only `api_keys` vault is not ported: it is absent from this
 *    rule set, so an ordinary save can no longer null the column, and no
 *    request can write it through this API.
 *  - the favicon accepts ICO again: legacy paired the `image` rule with
 *    `mimes:...,ico`, so a real .ico upload always failed validation.
 *  - validation failures return per-field errors, which the legacy form never
 *    rendered.
 *
 * The option lists live here, next to the rules that validate them, so the
 * SPA pickers (`SettingsOptionsResource`) and the validator can never drift
 * apart.
 */
class UpdateSettingsRequest extends FormRequest
{
    /** Open Graph types the SPA may choose from (legacy rendered exactly these). */
    public const OG_TYPES = ['website', 'article', 'product'];

    /** Greeting-modal frequencies; keys are stored, values are display labels. */
    public const GREETING_FREQUENCIES = [
        'never' => 'Never',
        'always' => 'Always (Every Page Load)',
        'once_per_session' => 'Once Per Session',
        'once_per_day' => 'Once Per Day',
        'once_per_week' => 'Once Per Week',
        'once_per_month' => 'Once Per Month',
    ];

    /** Periodic system alert digest frequencies; keys are stored, values are display labels. */
    public const ALERT_FREQUENCIES = [
        'hourly' => 'Hourly',
        'daily' => 'Daily',
        'weekly' => 'Weekly',
        'monthly' => 'Monthly',
    ];

    /**
     * Upload input name => settings column. Validation limits live in rules()
     * below.
     */
    public const UPLOADS = [
        'company_logo' => 'company_logo_path',
        'company_favicon' => 'company_favicon_path',
        'company_certificate' => 'company_certificate_path',
        'og_image' => 'og_image_path',
    ];

    public function authorize(): bool
    {
        // The platform-admin guard stays in the controller on purpose: guard
        // order (403 vs route binding and the 422s) is asserted behaviour.
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'company_name' => ['nullable', 'string', 'max:255'],
            'company_description' => ['nullable', 'string', 'max:2000'],
            // 5 MB: brand assets are often exported at 2x–3x and a retuned
            // PNG can clear the old 2 MB (and 1 MB favicon) ceilings.
            'company_logo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'company_favicon' => ['nullable', 'file', 'mimes:png,ico,jpg,jpeg,webp', 'max:5120'],
            'company_certificate' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'],
            'og_image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'support_email' => ['nullable', 'email', 'max:255'],
            'support_phone' => ['nullable', 'string', 'max:50'],
            'company_address' => ['nullable', 'string', 'max:2000'],
            'branch_address' => ['nullable', 'string', 'max:2000'],
            // The homepage store must exist and must not be soft-deleted —
            // the legacy rule accepted deleted rows the picker never showed.
            'main_store_id' => [
                'nullable',
                'integer',
                Rule::exists('stores', 'id')->whereNot('status', Store::STATUS_DELETED),
            ],
            'default_currency_id' => ['nullable', 'integer', 'exists:currencies,id'],
            'store_creation_limit' => ['nullable', 'integer', 'min:1'],
            'trial_enabled' => ['sometimes', 'boolean'],
            'trial_days' => ['nullable', 'integer', 'min:1', 'max:90'],
            'greeting_modal_enabled' => ['sometimes', 'boolean'],
            'greeting_modal_frequency' => ['nullable', Rule::in(array_keys(self::GREETING_FREQUENCIES))],
            'system_alerts_enabled' => ['sometimes', 'boolean'],
            'system_alerts_frequency' => ['nullable', Rule::in(array_keys(self::ALERT_FREQUENCIES))],
            'instant_admin_alerts_enabled' => ['sometimes', 'boolean'],
            // The chosen recipients. Only platform admins are eligible — a
            // staff or business-scoped user id is refused rather than silently
            // stored and ignored. `status` is not validated here: an admin can
            // be suspended after being selected, and the send filters them out
            // rather than forcing the next unrelated settings save to fail.
            'admin_alert_recipient_ids' => ['sometimes', 'array', 'max:100'],
            'admin_alert_recipient_ids.*' => [
                'integer',
                Rule::exists('users', 'id')
                    ->whereIn('role', [User::ROLE_SUPERADMIN, User::ROLE_ADMIN])
                    ->whereNull('business_id'),
            ],
            // Multipart forms cannot send an empty array, so the SPA marks the
            // save when the selection is present — that is how "nobody" is
            // distinguished from "another tab's partial save".
            'admin_alert_recipient_ids_present' => ['sometimes', 'boolean'],
            'og_title' => ['nullable', 'string', 'max:255'],
            // Only a gateway the platform holds credentials for can be billed
            // through, and the list comes from the billing seam rather than
            // being written out again here. What the request can validate is the
            // *code*; whether its keys are present is a runtime state that this
            // column cannot express, and is reported by the screen instead.
            'billing_gateway' => ['nullable', Rule::in(PlatformBillingGateway::selectableCodes())],
            // The processor the platform processes every business's payments
            // through. A shorter list than the billing gateways above, and a
            // different one: a provider the platform cannot provision a
            // settlement account for has no meaning as *the platform's*
            // processor, because there is nothing to split. Null is allowed and
            // is the switch's "off" — see SettingsService, where the difference
            // between an absent key and a null one is load-bearing.
            'system_payment_processor' => [
                'nullable',
                Rule::in(SystemProcessor::selectableCodes()),
            ],
            // Storify's cut of a sale it processed on a business's behalf. The
            // percentage is capped below 100 because a commission of the whole
            // sale is not a smaller number that happens to be wrong — it is a
            // total we could never take, and the provider refuses a fee that
            // leaves the business nothing. The ceiling here is the crude half of
            // that check; the real one is per sale, in
            // `PlatformCommission::on()`, because even a percentage below 100
            // can round up to the whole of a tiny sale.
            'platform_commission_percent' => ['nullable', 'numeric', 'min:0', 'lt:100'],
            // The most Storify keeps from one sale, in kobo. Zero or blank
            // means uncapped — a ceiling is not a charge, so a cap with no
            // percentage still takes nothing.
            'platform_commission_max_kobo' => ['nullable', 'integer', 'min:0'],
            // The payout policy, in kobo. Zero means "no floor" and "no fee";
            // a blank field reaches here as null and is treated the same way.
            'minimum_payout_kobo' => ['nullable', 'integer', 'min:0'],
            'payout_processing_fee_kobo' => ['nullable', 'integer', 'min:0'],
            'og_description' => ['nullable', 'string', 'max:2000'],
            'og_url' => ['nullable', 'url', 'max:255'],
            'og_type' => ['nullable', Rule::in(self::OG_TYPES)],
        ];
    }

    /**
     * The replacement uploads, keyed by the settings column each one
     * overwrites. The column map (and therefore the store order) is
     * {@see self::UPLOADS}; the service deletes the superseded file and stores
     * the replacement inside the save transaction.
     *
     * @return array<string, UploadedFile>
     */
    public function uploadedFiles(): array
    {
        $uploads = [];

        foreach (self::UPLOADS as $input => $column) {
            if ($this->hasFile($input)) {
                $uploads[$column] = $this->file($input);
            }
        }

        return $uploads;
    }
}
