<?php

use App\Enums\TransactionStatus;
use App\Mail\AdminPlanActivatedMail;
use App\Mail\AdminSystemSummaryMail;
use App\Mail\AdminUserOnboardedMail;
use App\Models\Coupon;
use App\Models\Currency;
use App\Models\EarlyPass;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\Store;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Management\BusinessSetupService;
use App\Services\Subscription\GatewayVerificationResult;
use App\Services\Subscription\PlanSelectionService;
use App\Services\Subscription\SubscriptionPaymentService;
use Illuminate\Support\Facades\Mail;

function aaAdminHeaders(User $admin): array
{
    $token = $admin->createToken('admin-access', ['admin'], now()->addHour())->plainTextToken;

    return [
        'Authorization' => 'Bearer '.$token,
        'Accept' => 'application/json',
    ];
}

function aaSuperAdmin(array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'role' => User::ROLE_SUPERADMIN,
        'status' => 'active',
        'is_verified' => true,
        'business_id' => null,
    ], $overrides));
}

function aaAdmin(array $overrides = []): User
{
    return User::factory()->create(array_merge([
        'role' => User::ROLE_ADMIN,
        'status' => 'active',
        'is_verified' => true,
        'business_id' => null,
    ], $overrides));
}

function aaSettingsPayload(array $overrides = []): array
{
    return array_merge([
        'company_name' => 'Storify',
        'company_description' => 'Multi-store commerce',
        'support_email' => 'help@storify.test',
        'support_phone' => '+2348012345678',
        'company_address' => '1 Marina, Lagos',
        'branch_address' => '2 Broad St, Lagos',
        'main_store_id' => null,
        'store_creation_limit' => 5,
        'trial_enabled' => true,
        'trial_days' => 7,
        'greeting_modal_enabled' => false,
        'greeting_modal_frequency' => 'never',
        'og_title' => null,
        'og_description' => null,
        'og_url' => null,
        'og_type' => 'website',
    ], $overrides);
}

test('admin settings persist periodic and instant alert toggles and preserve them on partial saves', function () {
    $superadmin = aaSuperAdmin(['email' => 'super@storify.test']);
    $admin = aaAdmin(['email' => 'ops@storify.test']);
    $staff = User::factory()->create([
        'role' => 'staff',
        'status' => 'active',
        'is_verified' => true,
    ]);

    $initial = $this->getJson('/api/v1/admin/settings', aaAdminHeaders($superadmin))
        ->assertOk();

    expect($initial->json('data.settings.system_alerts_enabled'))->toBeFalse()
        ->and($initial->json('data.settings.system_alerts_frequency'))->toBe('daily')
        ->and($initial->json('data.settings.instant_admin_alerts_enabled'))->toBeFalse()
        ->and($initial->json('data.settings.admin_alert_recipient_ids'))->toBe([])
        ->and(array_column($initial->json('data.options.system_alert_frequencies'), 'value'))
        ->toBe(['hourly', 'daily', 'weekly', 'monthly']);

    // Candidates are the eligible recipients, so the picker cannot offer a
    // staff account the service would then refuse to address.
    $candidateIds = array_column($initial->json('data.options.admin_alert_candidates'), 'id');

    expect($candidateIds)
        ->toContain($superadmin->id)
        ->toContain($admin->id)
        ->not->toContain($staff->id);

    $this->putJson('/api/v1/admin/settings', aaSettingsPayload([
        'system_alerts_enabled' => true,
        'system_alerts_frequency' => 'weekly',
        'instant_admin_alerts_enabled' => true,
        'admin_alert_recipient_ids' => [$superadmin->id, $admin->id],
    ]), aaAdminHeaders($superadmin))
        ->assertOk()
        ->assertJsonPath('data.settings.system_alerts_enabled', true)
        ->assertJsonPath('data.settings.system_alerts_frequency', 'weekly')
        ->assertJsonPath('data.settings.instant_admin_alerts_enabled', true)
        ->assertJsonPath('data.settings.admin_alert_recipient_ids', [$superadmin->id, $admin->id]);

    // Partial callers that omit the alert keys leave them intact.
    $this->putJson('/api/v1/admin/settings', aaSettingsPayload([
        'company_name' => 'Storify Updated',
    ]), aaAdminHeaders($superadmin))
        ->assertOk()
        ->assertJsonPath('data.settings.system_alerts_enabled', true)
        ->assertJsonPath('data.settings.system_alerts_frequency', 'weekly')
        ->assertJsonPath('data.settings.instant_admin_alerts_enabled', true)
        ->assertJsonPath('data.settings.admin_alert_recipient_ids', [$superadmin->id, $admin->id]);

    // A non-admin id is refused rather than stored and silently ignored.
    $this->putJson('/api/v1/admin/settings', aaSettingsPayload([
        'admin_alert_recipient_ids' => [$staff->id],
    ]), aaAdminHeaders($superadmin))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['admin_alert_recipient_ids.0']);

    // Selecting nobody is a real answer: the list is emptied, not preserved.
    $this->putJson('/api/v1/admin/settings', aaSettingsPayload([
        'admin_alert_recipient_ids' => [],
    ]), aaAdminHeaders($superadmin))
        ->assertOk()
        ->assertJsonPath('data.settings.admin_alert_recipient_ids', []);

    $this->putJson('/api/v1/admin/settings', aaSettingsPayload([
        'system_alerts_frequency' => 'every_minute',
    ]), aaAdminHeaders($superadmin))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['system_alerts_frequency']);
});

test('a multipart save can clear the recipient selection', function () {
    // The SPA posts multipart (the screen carries uploads), and multipart has
    // no way to express an empty array. The marker is what distinguishes
    // "nobody selected" from "this tab did not touch the list".
    $superadmin = aaSuperAdmin(['email' => 'super@storify.test']);
    $admin = aaAdmin(['email' => 'ops@storify.test']);

    Setting::create(aaSettingsPayload([
        'admin_alert_recipient_ids' => [$superadmin->id, $admin->id],
    ]));

    $this->post('/api/v1/admin/settings', array_merge(aaSettingsPayload(), [
        '_method' => 'PUT',
        'admin_alert_recipient_ids_present' => '1',
    ]), aaAdminHeaders($superadmin))
        ->assertOk()
        ->assertJsonPath('data.settings.admin_alert_recipient_ids', []);
});

test('periodic system alert command respects toggle, cadence, and mails only the selected admins', function () {
    Mail::fake();

    $superadmin = aaSuperAdmin(['email' => 'super@storify.test']);
    $admin = aaAdmin(['email' => 'ops@storify.test']);
    $suspended = aaAdmin(['email' => 'suspended@storify.test', 'status' => 'suspended']);
    $unselected = aaAdmin(['email' => 'other@storify.test']);
    [$owner, $business] = createBusinessOwner();
    $businessAdmin = aaAdmin(['email' => 'bizadmin@storify.test', 'business_id' => $business->id]);
    $staff = User::factory()->create([
        'role' => 'staff',
        'status' => 'active',
        'is_verified' => true,
        'business_id' => $business->id,
    ]);

    Currency::create(['name' => 'Naira', 'code' => 'NGN', 'symbol' => '₦', 'is_default' => true]);

    $plan = SubscriptionPlan::create([
        'name' => 'Pro',
        'amount' => 10000,
        'currency' => 'NGN',
        'interval' => 'monthly',
        'is_active' => true,
        'tier' => 2,
    ]);

    $subscription = Subscription::create([
        'user_id' => $owner->id,
        'business_id' => $business->id,
        'subscription_plan_id' => $plan->id,
        'status' => Subscription::STATUS_ACTIVE,
        'starts_at' => now()->subHour(),
        'expires_at' => now()->addMonth(),
    ]);

    Payment::create([
        'business_id' => $business->id,
        'user_id' => $owner->id,
        'subscription_id' => $subscription->id,
        'amount' => 10000.00,
        'currency' => 'NGN',
        'status' => Payment::STATUS_SUCCESS,
        'payment_type' => Payment::TYPE_SUBSCRIPTION,
        'payment_gateway' => 'paystack',
        'paid_at' => now()->subMinutes(10),
    ]);

    Transaction::create([
        'business_id' => $business->id,
        'amount' => 50000.00,
        'currency' => 'NGN',
        'status' => TransactionStatus::CONFIRMED,
        'platform_fee_kobo' => 125000, // ₦1,250.00 commission
    ]);

    $settings = Setting::create(aaSettingsPayload([
        'system_alerts_enabled' => false,
        'system_alerts_frequency' => 'daily',
        // The suspended id is selected on purpose: the send resolves the list
        // against active admins, so it must be filtered rather than failing the
        // whole save or being mailed.
        'admin_alert_recipient_ids' => [$superadmin->id, $admin->id, $suspended->id],
    ]));

    // Disabled -> nothing queued.
    $this->artisan('admin:send-system-alerts')->assertSuccessful();
    Mail::assertNothingQueued();

    // Enable -> only the selected, still-active admins receive it.
    $settings->update(['system_alerts_enabled' => true]);

    $this->artisan('admin:send-system-alerts')->assertSuccessful();

    Mail::assertQueued(AdminSystemSummaryMail::class, function (AdminSystemSummaryMail $mail) use ($superadmin, $admin, $businessAdmin, $unselected) {
        $hasSelected = $mail->hasTo($superadmin->email) && $mail->hasTo($admin->email);
        $excludesEveryoneElse = ! $mail->hasTo('suspended@storify.test')
            && ! $mail->hasTo($businessAdmin->email)
            && ! $mail->hasTo($unselected->email);

        $summary = $mail->summary;

        return $hasSelected
            && $excludesEveryoneElse
            && $summary['users']['total'] === 2
            && $summary['users']['new_in_period'] === 2
            && (float) $summary['revenue']['gmv_total'] === 50000.0
            && (float) $summary['revenue']['subscription_total'] === 10000.0
            && (float) $summary['revenue']['commission_total'] === 1250.0
            && (float) $summary['revenue']['platform_total'] === 11250.0;
    });

    // Running again immediately does not double-send within the same interval.
    Mail::fake();
    $this->artisan('admin:send-system-alerts')->assertSuccessful();
    Mail::assertNothingQueued();

    // Once the interval elapses, it sends again.
    $settings->forceFill(['system_alerts_last_sent_at' => now()->subDay()->subMinute()])->save();
    $this->artisan('admin:send-system-alerts')->assertSuccessful();
    Mail::assertQueued(AdminSystemSummaryMail::class, 1);

    // Manual endpoint queues immediately regardless of interval.
    Mail::fake();
    $this->postJson('/api/v1/admin/settings/send-system-alert', [], aaAdminHeaders($superadmin))
        ->assertOk()
        ->assertJsonStructure(['data' => ['settings' => ['system_alerts_last_sent_at']]]);
    Mail::assertQueued(AdminSystemSummaryMail::class, 1);

    // Nobody selected is a real state, not "send to everyone": the forced
    // manual send is refused and nothing is queued.
    Mail::fake();
    $settings->forceFill(['admin_alert_recipient_ids' => []])->save();

    $this->postJson('/api/v1/admin/settings/send-system-alert', [], aaAdminHeaders($superadmin))
        ->assertStatus(422);
    Mail::assertNothingQueued();
});

test('instant onboarding alert fires only when toggled on', function () {
    Mail::fake();

    $superadmin = aaSuperAdmin(['email' => 'super@storify.test']);
    $admin = aaAdmin(['email' => 'ops@storify.test']);

    $settings = Setting::create(aaSettingsPayload([
        'instant_admin_alerts_enabled' => false,
        'admin_alert_recipient_ids' => [$superadmin->id, $admin->id],
    ]));

    $userDisabled = User::factory()->create([
        'role' => User::ROLE_BUSINESS_OWNER,
        'status' => 'active',
        'is_verified' => true,
        'business_id' => null,
    ]);

    app(BusinessSetupService::class)->create($userDisabled, [
        'name' => 'Silent Shop',
        'phone' => '+2348011111111',
        'business_location' => 'Lagos',
    ]);

    Mail::assertNotQueued(AdminUserOnboardedMail::class);

    $settings->update(['instant_admin_alerts_enabled' => true]);

    $userEnabled = User::factory()->create([
        'role' => User::ROLE_BUSINESS_OWNER,
        'status' => 'active',
        'is_verified' => true,
        'business_id' => null,
    ]);

    $business = app(BusinessSetupService::class)->create($userEnabled, [
        'name' => 'Alerted Shop',
        'phone' => '+2348022222222',
        'business_location' => 'Abuja',
    ]);

    Mail::assertQueued(AdminUserOnboardedMail::class, function (AdminUserOnboardedMail $mail) use ($superadmin, $admin, $userEnabled, $business) {
        return $mail->hasTo($superadmin->email)
            && $mail->hasTo($admin->email)
            && $mail->user->id === $userEnabled->id
            && $mail->business->id === $business->id;
    });
});

test('instant plan activation alerts fire for paid payments, coupons, early passes, and trials when toggled on', function () {
    Mail::fake();

    $superadmin = aaSuperAdmin(['email' => 'super@storify.test']);
    $admin = aaAdmin(['email' => 'ops@storify.test']);

    $settings = Setting::create(aaSettingsPayload([
        'instant_admin_alerts_enabled' => true,
        'trial_enabled' => true,
        'trial_days' => 7,
        'admin_alert_recipient_ids' => [$superadmin->id, $admin->id],
    ]));

    $plan = SubscriptionPlan::create([
        'name' => 'Growth',
        'amount' => 15000,
        'currency' => 'NGN',
        'interval' => 'monthly',
        'is_active' => true,
        'is_default' => true,
        'tier' => 2,
    ]);

    // 1. Free trial start
    [$trialOwner] = createBusinessOwner();
    app(PlanSelectionService::class)->select($trialOwner, $plan, startTrial: false);
    Mail::assertNotQueued(AdminPlanActivatedMail::class);

    app(PlanSelectionService::class)->select($trialOwner, $plan, startTrial: true);
    Mail::assertQueued(AdminPlanActivatedMail::class, fn (AdminPlanActivatedMail $mail) => $mail->activationType === 'trial'
        && $mail->user->id === $trialOwner->id
        && $mail->hasTo($superadmin->email)
        && $mail->hasTo($admin->email));

    // 2. Paid plan payment
    Mail::fake();
    [$paidOwner, $paidBiz] = createBusinessOwner();
    $paymentService = app(SubscriptionPaymentService::class);
    [$subscription, $payment] = $paymentService->startAttempt(
        user: $paidOwner,
        plan: $plan,
        coupon: null,
        idempotencyKey: 'aa-paid-key-1',
        paymentType: Payment::TYPE_SUBSCRIPTION,
        ipAddress: '127.0.0.1',
        planAmountKobo: 1500000,
        discountKobo: 0,
        totalKobo: 1500000,
    );

    $paymentService->activate(
        $payment,
        new GatewayVerificationResult(true, ['status' => 'success'], 1500000, 1500000, 'NGN', 'paystack-ref-1', 'paystack'),
        $paidOwner,
    );

    Mail::assertQueued(AdminPlanActivatedMail::class, fn (AdminPlanActivatedMail $mail) => $mail->activationType === 'payment'
        && $mail->payment?->id === $payment->id
        && $mail->hasTo($superadmin->email)
        && $mail->hasTo($admin->email));

    // 3. 100% coupon activation
    Mail::fake();
    [$couponOwner] = createBusinessOwner();
    $coupon = Coupon::create([
        'code' => 'FREE100',
        'discount_type' => 'percentage',
        'discount_value' => 100,
        'is_active' => true,
    ]);
    $couponResult = $paymentService->activateWithCoupon($couponOwner, $plan, $coupon);
    $paymentService->announceCouponActivation($couponOwner, $coupon, $couponResult);

    Mail::assertQueued(AdminPlanActivatedMail::class, fn (AdminPlanActivatedMail $mail) => $mail->activationType === 'coupon'
        && $mail->code === 'FREE100'
        && $mail->user->id === $couponOwner->id);

    // 4. Early pass activation
    Mail::fake();
    [$passOwner, $passBiz] = createBusinessOwner();
    Store::create([
        'user_id' => $passOwner->id,
        'business_id' => $passBiz->id,
        'name' => 'Pass Store',
        'status' => Store::STATUS_PENDING,
    ]);
    EarlyPass::create([
        'code' => 'EARLY2026',
        'is_active' => true,
        'max_uses' => 10,
    ]);

    $passToken = $passOwner->createToken('mgmt-access', ['management'], now()->addHour())->plainTextToken;

    $this->postJson('/api/v1/management/subscription/check-early-pass', ['code' => 'EARLY2026'], [
        'Authorization' => 'Bearer '.$passToken,
        'Accept' => 'application/json',
    ])->assertOk();

    Mail::assertQueued(AdminPlanActivatedMail::class, fn (AdminPlanActivatedMail $mail) => $mail->activationType === 'early_pass'
        && $mail->code === 'EARLY2026'
        && $mail->user->id === $passOwner->id);

    // 5. Disabled -> nothing queued
    $settings->update(['instant_admin_alerts_enabled' => false]);
    Mail::fake();
    [$quietOwner] = createBusinessOwner();
    app(PlanSelectionService::class)->select($quietOwner, $plan, startTrial: true);
    Mail::assertNotQueued(AdminPlanActivatedMail::class);
});
