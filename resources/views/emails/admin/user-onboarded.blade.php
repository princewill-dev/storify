<x-email.layout
    title="New User Onboarded"
    :preheader="$business->name.' completed onboarding on Storify.'"
    eyebrow="Instant Alert"
    heading="New user onboarded"
    badge="Onboarded"
    tone="info">

    <x-email.paragraph>
        A new business owner has completed onboarding setup on the platform.
    </x-email.paragraph>

    <x-email.panel>
        <x-email.rows>
            <x-email.row label="Business" :value="$business->name" strong />
            @if(!empty($business->business_code))
                <x-email.row label="Business code" :value="$business->business_code" mono />
            @endif
            <x-email.row label="Owner name" :value="$user->name" />
            <x-email.row label="Owner email" :value="$user->email" />
            <x-email.row label="Phone" :value="$user->phone ?? '—'" />
            @if(!empty($business->business_location))
                <x-email.row label="Location" :value="$business->business_location" />
            @endif
            <x-email.row label="Onboarded at" :value="$business->created_at?->format('M d, Y H:i:s') ?? now()->format('M d, Y H:i:s')" />
        </x-email.rows>
    </x-email.panel>

    <x-email.button href="{{ $businessUrl }}">View business in admin</x-email.button>
</x-email.layout>
