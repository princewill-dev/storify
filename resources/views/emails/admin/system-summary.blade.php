@php
    $symbol = $summary['currency_symbol'] ?? '₦';
    $users = $summary['users'] ?? [];
    $businesses = $summary['businesses'] ?? [];
    $stores = $summary['stores'] ?? [];
    $customers = $summary['customers'] ?? [];
    $orders = $summary['orders'] ?? [];
    $subscriptions = $summary['subscriptions'] ?? [];
    $revenue = $summary['revenue'] ?? [];
@endphp
<x-email.layout
    :title="'Platform System Update'"
    :preheader="$frequencyLabel.' system update: '.number_format((int) ($users['total'] ?? 0)).' total users, '.number_format((int) ($users['new_in_period'] ?? 0)).' new registrations.'"
    eyebrow="System Digest"
    :heading="$frequencyLabel.' platform update'"
    :badge="$frequencyLabel"
    tone="info">

    <x-email.paragraph>
        Here is your scheduled end-to-end platform snapshot covering <strong>{{ $summary['period_label'] }}</strong>.
    </x-email.paragraph>

    <x-email.heading>Users &amp; Onboarding</x-email.heading>

    <x-email.panel>
        <x-email.rows>
            <x-email.row label="Current users (owners + staff)" :value="number_format((int) ($users['total'] ?? 0))" strong />
            <x-email.row label="Business owners" :value="number_format((int) ($users['business_owners'] ?? 0))" />
            <x-email.row label="Staff accounts" :value="number_format((int) ($users['staff'] ?? 0))" />
            <x-email.row label="New users registered (period)" :value="'+'.number_format((int) ($users['new_in_period'] ?? 0))" tone="success" strong />
            <x-email.row label="New businesses onboarded (period)" :value="'+'.number_format((int) ($businesses['new_in_period'] ?? 0))" />
            <x-email.row label="Total businesses (active)" :value="number_format((int) ($businesses['total'] ?? 0)).' ('.number_format((int) ($businesses['active'] ?? 0)).' active)'" />
            <x-email.row label="Active stores" :value="number_format((int) ($stores['active'] ?? 0)).' / '.number_format((int) ($stores['total'] ?? 0))" />
            <x-email.row label="Customers (new in period)" :value="number_format((int) ($customers['total'] ?? 0)).' (+'.number_format((int) ($customers['new_in_period'] ?? 0)).')'" />
        </x-email.rows>
    </x-email.panel>

    <x-email.heading>End-to-End Platform Revenue</x-email.heading>

    <x-email.panel>
        <x-email.rows>
            <x-email.row label="Platform revenue (all-time)" :value="$symbol.number_format((float) ($revenue['platform_total'] ?? 0), 2)" strong />
            <x-email.row label="Platform revenue (period)" :value="$symbol.number_format((float) ($revenue['platform_in_period'] ?? 0), 2)" tone="success" strong />
            <x-email.row label="Subscription revenue (all-time)" :value="$symbol.number_format((float) ($revenue['subscription_total'] ?? 0), 2)" />
            <x-email.row label="Subscription revenue (period)" :value="$symbol.number_format((float) ($revenue['subscription_in_period'] ?? 0), 2)" />
            <x-email.row label="Platform commissions (all-time)" :value="$symbol.number_format((float) ($revenue['commission_total'] ?? 0), 2)" />
            <x-email.row label="Platform commissions (period)" :value="$symbol.number_format((float) ($revenue['commission_in_period'] ?? 0), 2)" />
            <x-email.row label="Gross merchandise volume (all-time)" :value="$symbol.number_format((float) ($revenue['gmv_total'] ?? 0), 2)" strong />
            <x-email.row label="Gross merchandise volume (period)" :value="$symbol.number_format((float) ($revenue['gmv_in_period'] ?? 0), 2)" />
        </x-email.rows>
    </x-email.panel>

    <x-email.heading>Orders &amp; Subscriptions</x-email.heading>

    <x-email.panel>
        <x-email.rows>
            <x-email.row label="Total orders (in period)" :value="number_format((int) ($orders['total'] ?? 0)).' (+'.number_format((int) ($orders['in_period'] ?? 0)).')'" />
            <x-email.row label="Active paid subscriptions" :value="number_format((int) ($subscriptions['active'] ?? 0))" />
            <x-email.row label="Active free trials" :value="number_format((int) ($subscriptions['active_trials'] ?? 0))" />
        </x-email.rows>
    </x-email.panel>

    <x-email.button href="{{ $dashboardUrl }}">Open Admin Dashboard</x-email.button>
</x-email.layout>
