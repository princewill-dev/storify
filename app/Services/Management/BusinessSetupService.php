<?php

namespace App\Services\Management;

use App\Models\Business;
use App\Models\User;
use App\Services\Accounting\LedgerSetupService;
use App\Services\Admin\AdminAlertService;
use App\Support\Identity\DerivedName;
use Database\Seeders\SpatiePermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Permission;

/**
 * The onboarding "create my business" workflow.
 *
 * The controller keeps the HTTP shape (the 409/403 guards and the 201
 * envelope); this service owns the multi-table write: the business row, the
 * owner link on `users`, per-business role provisioning, and the accounting
 * bootstrap.
 *
 * The transaction deliberately wraps only the two row writes. Role
 * provisioning and the ledger bootstrap run after the commit, in that order,
 * as they did before this extraction — they are idempotent, touch other
 * tables, and a failure there must not roll the business back.
 */
final class BusinessSetupService
{
    public function __construct(private readonly LedgerSetupService $ledger) {}

    /**
     * The name and the intents are both optional and both have defaults: the
     * name is derived from the owner's email when the screen did not ask for
     * one, and the intents default to "sell online" — which is the answer the
     * interests screen arrives with already selected, so an owner who submits
     * it without touching anything has said the same thing as one who does not
     * reach that screen at all.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(User $user, array $data): Business
    {
        $business = DB::transaction(function () use ($user, $data) {
            $business = Business::create([
                'user_id' => $user->id,
                // Placeholder when absent, confirmed on the payment settings
                // screen. See DerivedName — `businesses.name` is NOT NULL and a
                // plan is priced against a business, so it cannot be skipped.
                'name' => $data['name'] ?? DerivedName::forBusiness($user->email),
                'description' => $data['description'] ?? null,
                'business_location' => $data['business_location'] ?? null,
                'status' => 'active',
                'onboarding_intents' => $data['intents'] ?? [Business::DEFAULT_ONBOARDING_INTENT],
            ]);

            // The legacy form validated a phone number and then dropped it.
            $user->forceFill([
                'business_id' => $business->id,
                'phone' => $user->phone ?: ($data['phone'] ?? null),
            ])->save();

            return $business;
        });

        $this->provisionRoles($business);
        $this->ledger->ensureForBusiness($business->id);
        app(AdminAlertService::class)->notifyUserOnboarded($user->fresh() ?? $user, $business);

        Log::info('api.management.business_setup', [
            'user_id' => $user->id,
            'business_id' => $business->id,
        ]);

        return $business;
    }

    /**
     * Roles are created per business. On a database where the permission
     * catalogue was never seeded the owner would silently end up with no
     * permissions at all, so seed it first when the table is empty.
     */
    private function provisionRoles(Business $business): void
    {
        $seeder = new SpatiePermissionSeeder;

        if (Permission::query()->doesntExist()) {
            $seeder->run();
        }

        $seeder->createRolesForBusiness($business);
    }
}
