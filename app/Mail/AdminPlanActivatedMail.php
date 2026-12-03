<?php

namespace App\Mail;

use App\Models\Payment;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Queue\WithQueueConfig;
use App\Support\SpaUrls;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class AdminPlanActivatedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels, WithQueueConfig;

    public function __construct(
        public User $user,
        public SubscriptionPlan $plan,
        public string $activationType,
        public ?Payment $payment = null,
        public ?Subscription $subscription = null,
        public ?string $code = null,
        public ?CarbonInterface $trialEndsAt = null,
    ) {
        $this->initQueueConfig();
    }

    public function build(): self
    {
        $typeLabel = match ($this->activationType) {
            'payment' => match ($this->payment?->payment_type) {
                Payment::TYPE_RENEWAL => 'Plan Renewal Paid',
                Payment::TYPE_PLAN_CHANGE => 'Plan Upgrade Paid',
                default => 'Plan Payment Confirmed',
            },
            'coupon' => 'Plan Activated (100% Coupon)',
            'early_pass' => 'Plan Activated (Early Access Pass)',
            'trial' => 'Free Trial Started',
            default => 'Plan Activated',
        };

        $businessName = $this->user->business?->name ?? $this->user->name;

        return $this->subject("[{$typeLabel}] {$businessName} — {$this->plan->name}")
            ->view('emails.admin.plan-activated')
            ->with([
                'user' => $this->user,
                'plan' => $this->plan,
                'activationType' => $this->activationType,
                'typeLabel' => $typeLabel,
                'payment' => $this->payment,
                'subscription' => $this->subscription,
                'code' => $this->code,
                'trialEndsAt' => $this->trialEndsAt,
                'businessName' => $businessName,
                'subscriptionsUrl' => SpaUrls::admin('/subscriptions'),
            ]);
    }
}
