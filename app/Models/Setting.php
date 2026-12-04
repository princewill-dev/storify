<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    use HasFactory;

    protected $fillable = [
        'company_name',
        'company_description',
        'company_logo_path',
        'company_favicon_path',
        'company_certificate_path',
        'support_email',
        'support_phone',
        'company_address',
        'branch_address',
        'store_creation_limit',
        'api_keys',
        'main_store_id',
        'trial_enabled',
        'trial_days',
        // Which gateway the platform bills its own subscriptions through.
        'billing_gateway',
        // The one processor Storify takes every business's customer money
        // through, or null for the platform's original behaviour: each business
        // charges through whatever it has connected. See `SystemProcessor` —
        // null is not "unset", it is "off".
        'system_payment_processor',
        // Storify's commission on a sale it processed on a business's behalf:
        // a percentage and a per-sale maximum, in kobo.
        'platform_commission_percent',
        'platform_commission_max_kobo',
        // The platform-wide payout policy: a floor below which a destination's
        // takings wait, and a flat fee withheld from every transfer. Both are
        // kobo and both default to zero ("no floor", "no fee").
        'minimum_payout_kobo',
        'payout_processing_fee_kobo',
        // Legacy: the flat per-sale amount the cap replaced. Retained so old
        // rows and fixtures still read and a code rollback needs no schema
        // change, but nothing computes from it any more.
        'platform_commission_fixed_kobo',
        // SEO
        'og_title',
        'og_description',
        'og_image_path',
        'og_url',
        'og_type',
        // Greeting Modal
        'greeting_modal_enabled',
        'greeting_modal_frequency',
        // Admin Alerts
        'system_alerts_enabled',
        'system_alerts_frequency',
        'system_alerts_last_sent_at',
        'instant_admin_alerts_enabled',
        // Which platform admins receive the alerts. Null/empty means nobody,
        // deliberately: the platform owner asked for a choice, not a default.
        'admin_alert_recipient_ids',
    ];

    protected $casts = [
        'api_keys' => 'array',
        'main_store_id' => 'integer',
        'greeting_modal_enabled' => 'boolean',
        'system_alerts_enabled' => 'boolean',
        'system_alerts_last_sent_at' => 'datetime',
        'instant_admin_alerts_enabled' => 'boolean',
        'admin_alert_recipient_ids' => 'array',
        'store_creation_limit' => 'integer',
        'trial_enabled' => 'boolean',
        'trial_days' => 'integer',
        // Read as a float rather than a string: `PlatformCommission` does its
        // arithmetic in integer basis points, and handing it a decimal string
        // only to cast it there would put the same cast in two places.
        'platform_commission_percent' => 'float',
        // Zero means uncapped, not zero commission.
        'platform_commission_max_kobo' => 'integer',
        // Zero means "pay out every collected amount" and "charge no fee".
        'minimum_payout_kobo' => 'integer',
        'payout_processing_fee_kobo' => 'integer',
        // Legacy — see the comment on the fillable list above.
        'platform_commission_fixed_kobo' => 'integer',
    ];
}
