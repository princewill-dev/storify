<?php

namespace App\Services\Admin;

use App\Enums\TransactionStatus;
use App\Mail\AdminPlanActivatedMail;
use App\Mail\AdminSystemSummaryMail;
use App\Mail\AdminUserOnboardedMail;
use App\Models\Business;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\Store;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money\Naira;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Platform-wide admin email alerts:
 *  - Periodic system update digests (when `system_alerts_enabled` is on)
 *  - Instantaneous alerts for business onboarding and plan activations
 *    (when `instant_admin_alerts_enabled` is on).
 *
 * Every send is addressed to the admins chosen on the Admin Alerts tab —
 * `settings.admin_alert_recipient_ids`, intersected at send time with the
 * policy that makes an account eligible: `role` in `superadmin`/`admin`,
 * `business_id` null, `status = active`. An empty selection means nobody is
 * emailed; there is deliberately no "everyone" default and no fallback to a
 * configured address, because the platform owner asked to choose.
 *
 * It never throws back into user-facing flows.
 */
final class AdminAlertService
{
    /**
     * The selected admins' email addresses, deduplicated.
     *
     * Stale ids — an admin who was suspended, demoted, deleted, or moved into a
     * business since the selection was saved — are simply not resolved. That is
     * cheaper and safer than failing a send over a selection somebody has not
     * revisited, and the next save of the screen rewrites the list.
     *
     * @return array<int, string>
     */
    public function recipients(): array
    {
        // Through the model, not `value()`: the column is JSON and only the
        // `array` cast turns it into the list the map below expects.
        $selected = Setting::query()->first()?->admin_alert_recipient_ids ?? [];

        $ids = array_values(array_unique(array_map(
            static fn ($id): int => (int) $id,
            (array) $selected,
        )));

        if ($ids === []) {
            return [];
        }

        $emails = User::query()
            ->whereIn('id', $ids)
            ->whereIn('role', [User::ROLE_SUPERADMIN, User::ROLE_ADMIN])
            ->whereNull('business_id')
            ->where('status', 'active')
            ->pluck('email')
            ->all();

        return $this->normalizeEmails($emails);
    }

    public function periodicAlertsEnabled(): bool
    {
        return (bool) (Setting::query()->value('system_alerts_enabled') ?? false);
    }

    public function instantAlertsEnabled(): bool
    {
        return (bool) (Setting::query()->value('instant_admin_alerts_enabled') ?? false);
    }

    /**
     * Whether a periodic system update digest is due under the configured
     * cadence. Uses a small grace window so minor cron jitter never skips a
     * cycle while avoiding duplicate sends inside the same interval.
     */
    public function isDue(Setting $settings, ?CarbonInterface $now = null): bool
    {
        if (! $settings->system_alerts_enabled) {
            return false;
        }

        $nowImmutable = CarbonImmutable::instance($now ?? now());
        $lastSent = $settings->system_alerts_last_sent_at;

        if ($lastSent === null) {
            return true;
        }

        $last = CarbonImmutable::instance($lastSent);
        $frequency = (string) ($settings->system_alerts_frequency ?: 'daily');

        return match ($frequency) {
            'hourly' => $last->lte($nowImmutable->subHour()->addMinutes(5)),
            'weekly' => $last->lte($nowImmutable->subWeek()->addMinutes(30)),
            'monthly' => $last->lte($nowImmutable->subMonth()->addHour()),
            default => $last->lte($nowImmutable->subDay()->addMinutes(15)),
        };
    }

    public function periodStartFor(string $frequency, ?CarbonInterface $lastSentAt, CarbonInterface $now): CarbonImmutable
    {
        if ($lastSentAt !== null) {
            return CarbonImmutable::instance($lastSentAt);
        }

        $nowImmutable = CarbonImmutable::instance($now);

        return match ($frequency) {
            'hourly' => $nowImmutable->subHour(),
            'weekly' => $nowImmutable->subWeek(),
            'monthly' => $nowImmutable->subMonth(),
            default => $nowImmutable->subDay(),
        };
    }

    /**
     * Send the periodic system update digest to every active admin account.
     *
     * @return bool true when a digest was queued, false when skipped or no recipients existed
     */
    public function sendSystemSummary(bool $force = false): bool
    {
        $settings = Setting::query()->first();

        if (! $settings) {
            return false;
        }

        $now = CarbonImmutable::now();

        if (! $force && ! $this->isDue($settings, $now)) {
            return false;
        }

        $recipients = $this->recipients();

        if ($recipients === []) {
            Log::warning('api.admin.system_alerts_no_recipients');

            return false;
        }

        $frequency = (string) ($settings->system_alerts_frequency ?: 'daily');
        $periodStart = $this->periodStartFor($frequency, $settings->system_alerts_last_sent_at, $now);
        $summary = $this->buildSystemSummary($periodStart, $now, $frequency);

        try {
            Mail::to($recipients)->queue(new AdminSystemSummaryMail($summary));
        } catch (Throwable $e) {
            Log::error('api.admin.system_alerts_mail_failed', [
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        $settings->forceFill(['system_alerts_last_sent_at' => $now])->save();

        Log::info('api.admin.system_alerts_sent', [
            'recipients_count' => count($recipients),
            'frequency' => $frequency,
            'period_start' => $periodStart->toIso8601String(),
            'period_end' => $now->toIso8601String(),
        ]);

        return true;
    }

    /**
     * Collect end-to-end platform metrics for the periodic digest.
     *
     * @return array<string, mixed>
     */
    public function buildSystemSummary(CarbonInterface $periodStart, CarbonInterface $periodEnd, string $frequency): array
    {
        $start = CarbonImmutable::instance($periodStart);
        $end = CarbonImmutable::instance($periodEnd);

        $defaultCurrency = Currency::query()->where('is_default', true)->first(['code', 'symbol']);
        $currencyCode = (string) ($defaultCurrency?->code ?? 'NGN');
        $currencySymbol = (string) ($defaultCurrency?->symbol ?? '₦');

        // Users across the platform (business owners + staff, excluding deleted).
        $totalOwners = User::query()
            ->where('role', User::ROLE_BUSINESS_OWNER)
            ->where('status', '!=', 'deleted')
            ->count();

        $totalStaff = User::query()
            ->where('role', 'staff')
            ->where('status', '!=', 'deleted')
            ->count();

        $totalUsers = $totalOwners + $totalStaff;

        $newUsersInPeriod = User::query()
            ->whereIn('role', [User::ROLE_BUSINESS_OWNER, 'staff'])
            ->where('status', '!=', 'deleted')
            ->whereBetween('created_at', [$start, $end])
            ->count();

        $newOwnersInPeriod = User::query()
            ->where('role', User::ROLE_BUSINESS_OWNER)
            ->where('status', '!=', 'deleted')
            ->whereBetween('created_at', [$start, $end])
            ->count();

        $totalBusinesses = Business::query()->count();
        $activeBusinesses = Business::query()->where('status', 'active')->count();
        $newBusinessesInPeriod = Business::query()
            ->whereBetween('created_at', [$start, $end])
            ->count();

        $totalStores = Store::query()->where('status', '!=', Store::STATUS_DELETED)->count();
        $activeStores = Store::query()->where('status', Store::STATUS_ACTIVE)->count();

        $totalCustomers = Customer::query()->count();
        $newCustomersInPeriod = Customer::query()
            ->whereBetween('created_at', [$start, $end])
            ->count();

        $totalOrders = Order::query()->count();
        $ordersInPeriod = Order::query()
            ->whereBetween('created_at', [$start, $end])
            ->count();

        // Confirmed storefront / POS / invoice commerce volume (GMV).
        $confirmedTransactions = fn () => Transaction::query()->where('status', TransactionStatus::CONFIRMED);

        $gmvTotal = (float) $confirmedTransactions()->sum('amount');
        $gmvInPeriod = (float) $confirmedTransactions()
            ->whereBetween('created_at', [$start, $end])
            ->sum('amount');

        // Storify's platform-earned revenue: subscription payments + platform commission fees.
        $subscriptionRevenueTotal = (float) Payment::query()
            ->where('status', Payment::STATUS_SUCCESS)
            ->sum('amount');

        $subscriptionRevenueInPeriod = (float) Payment::query()
            ->where('status', Payment::STATUS_SUCCESS)
            ->where(function ($query) use ($start, $end) {
                $query->whereBetween('paid_at', [$start, $end])
                    ->orWhere(fn ($inner) => $inner->whereNull('paid_at')->whereBetween('created_at', [$start, $end]));
            })
            ->sum('amount');

        $platformCommissionTotal = Naira::floatFromKobo(
            (int) $confirmedTransactions()->sum('platform_fee_kobo')
        );

        $platformCommissionInPeriod = Naira::floatFromKobo(
            (int) $confirmedTransactions()
                ->whereBetween('created_at', [$start, $end])
                ->sum('platform_fee_kobo')
        );

        $platformRevenueTotal = $subscriptionRevenueTotal + $platformCommissionTotal;
        $platformRevenueInPeriod = $subscriptionRevenueInPeriod + $platformCommissionInPeriod;

        $activeSubscriptions = Subscription::query()->active()->count();
        $activeTrials = User::query()
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '>', $end)
            ->count();

        return [
            'frequency' => $frequency,
            'period_start' => $start->toIso8601String(),
            'period_end' => $end->toIso8601String(),
            'period_label' => $start->format('M d, Y H:i').' — '.$end->format('M d, Y H:i'),
            'currency_code' => $currencyCode,
            'currency_symbol' => $currencySymbol,
            'users' => [
                'total' => $totalUsers,
                'business_owners' => $totalOwners,
                'staff' => $totalStaff,
                'new_in_period' => $newUsersInPeriod,
                'new_owners_in_period' => $newOwnersInPeriod,
            ],
            'businesses' => [
                'total' => $totalBusinesses,
                'active' => $activeBusinesses,
                'new_in_period' => $newBusinessesInPeriod,
            ],
            'stores' => [
                'total' => $totalStores,
                'active' => $activeStores,
            ],
            'customers' => [
                'total' => $totalCustomers,
                'new_in_period' => $newCustomersInPeriod,
            ],
            'orders' => [
                'total' => $totalOrders,
                'in_period' => $ordersInPeriod,
            ],
            'subscriptions' => [
                'active' => $activeSubscriptions,
                'active_trials' => $activeTrials,
            ],
            'revenue' => [
                'gmv_total' => $gmvTotal,
                'gmv_in_period' => $gmvInPeriod,
                'subscription_total' => $subscriptionRevenueTotal,
                'subscription_in_period' => $subscriptionRevenueInPeriod,
                'commission_total' => $platformCommissionTotal,
                'commission_in_period' => $platformCommissionInPeriod,
                'platform_total' => $platformRevenueTotal,
                'platform_in_period' => $platformRevenueInPeriod,
            ],
        ];
    }

    /**
     * Send an instant alert to all active admins when a user completes business onboarding.
     */
    public function notifyUserOnboarded(User $user, Business $business): void
    {
        if (! $this->instantAlertsEnabled()) {
            return;
        }

        $recipients = $this->recipients();

        if ($recipients === []) {
            return;
        }

        try {
            Mail::to($recipients)->queue(new AdminUserOnboardedMail($user, $business));
        } catch (Throwable $e) {
            Log::error('api.admin.user_onboarded_alert_failed', [
                'user_id' => $user->id,
                'business_id' => $business->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Send an instant alert to all active admins when a user pays for or activates a plan.
     *
     * @param  'payment'|'coupon'|'early_pass'|'trial'  $activationType
     */
    public function notifyPlanActivated(
        User $user,
        SubscriptionPlan $plan,
        string $activationType,
        ?Payment $payment = null,
        ?Subscription $subscription = null,
        ?string $code = null,
        ?CarbonInterface $trialEndsAt = null,
    ): void {
        if (! $this->instantAlertsEnabled()) {
            return;
        }

        $recipients = $this->recipients();

        if ($recipients === []) {
            return;
        }

        $user->loadMissing('business');

        try {
            Mail::to($recipients)->queue(new AdminPlanActivatedMail(
                user: $user,
                plan: $plan,
                activationType: $activationType,
                payment: $payment,
                subscription: $subscription,
                code: $code,
                trialEndsAt: $trialEndsAt,
            ));
        } catch (Throwable $e) {
            Log::error('api.admin.plan_activated_alert_failed', [
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'activation_type' => $activationType,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<int, mixed>  $emails
     * @return array<int, string>
     */
    private function normalizeEmails(array $emails): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn ($email): string => trim((string) $email), $emails),
            static fn (string $email): bool => $email !== '',
        )));
    }
}
