<x-email.layout
    :title="$typeLabel"
    :preheader="$businessName.' activated '.$plan->name.' ('.$typeLabel.').'"
    eyebrow="Instant Alert"
    :heading="$typeLabel"
    :badge="$activationType === 'payment' ? 'Paid' : ucfirst(str_replace('_', ' ', $activationType))"
    tone="success">

    <x-email.paragraph>
        <strong>{{ $businessName }}</strong> has activated the <strong>{{ $plan->name }}</strong> plan.
    </x-email.paragraph>

    <x-email.panel>
        <x-email.rows>
            <x-email.row label="Business" :value="$businessName" strong />
            <x-email.row label="User" :value="$user->name.' ('.$user->email.')'" />
            <x-email.row label="Plan" :value="$plan->name.' ('.ucfirst((string) $plan->interval).')'" strong />
            <x-email.row label="Activation type" :value="$typeLabel" />
            @if($payment)
                <x-email.row label="Amount paid" :value="strtoupper((string) ($payment->currency ?? $plan->currency ?? 'NGN')).' '.number_format((float) $payment->amount, 2)" tone="success" strong />
                <x-email.row label="Gateway" :value="ucfirst((string) ($payment->payment_gateway ?? '—'))" />
                <x-email.row label="Reference" :value="$payment->reference" mono />
            @else
                <x-email.row label="Amount paid" :value="strtoupper((string) ($plan->currency ?? 'NGN')).' 0.00'" />
                @if($code)
                    <x-email.row label="Code used" :value="$code" mono />
                @endif
                @if($trialEndsAt)
                    <x-email.row label="Trial ends" :value="$trialEndsAt->format('M d, Y H:i')" />
                @endif
            @endif
            @if($subscription?->expires_at)
                <x-email.row label="Plan expires" :value="$subscription->expires_at->format('M d, Y H:i')" />
            @endif
        </x-email.rows>
    </x-email.panel>

    <x-email.button href="{{ $subscriptionsUrl }}">View subscriptions in admin</x-email.button>
</x-email.layout>
