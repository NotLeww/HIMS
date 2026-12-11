@props([
    'status' => null,
    'variant' => null,
    'dot' => false,
])

@php
    // Map domain statuses onto the semantic palette so a status string can be
    // passed straight from a model without the page deciding on a colour.
    $map = [
        // green — settled, healthy, done
        'in_stock' => 'success', 'active' => 'success', 'approved' => 'success',
        'fulfilled' => 'success', 'received' => 'success', 'completed' => 'success',
        'resolved' => 'success', 'delivered' => 'success', 'healthy' => 'success',
        'accepted' => 'success', 'arrived_at_dock' => 'success',
        'posted' => 'success', 'stored' => 'success', 'complete' => 'success',
        'verified' => 'success',
        'good' => 'success', 'sent' => 'success', 'paid' => 'success',

        // amber — needs attention, in flight
        'low_stock' => 'warning', 'pending' => 'warning', 'pending_activation' => 'warning', 'pending_approval' => 'warning', 'submitted' => 'warning',
        'pending_ap' => 'warning', 'on_hold' => 'warning',
        'expiring_soon' => 'warning', 'partially_fulfilled' => 'warning',
        'acknowledged' => 'warning', 'under_review' => 'warning',
        'pending_review' => 'warning', 'changes_requested' => 'warning', 'action_required' => 'danger',
        'warning' => 'warning', 'degraded' => 'warning',
        'pending_inspection' => 'warning', 'customs_hold' => 'warning', 'processing' => 'warning',
        'quarantined' => 'warning', 'under_qc' => 'warning', 'under_inspection' => 'warning',
        'partially_received' => 'warning', 'partially_disposed' => 'warning',
        'awaiting_put_away' => 'warning', 'pending_sample' => 'warning',

        // red — blocked, failed, critical
        'out_of_stock' => 'danger', 'expired' => 'danger', 'rejected' => 'danger',
        'cancelled' => 'danger', 'critical' => 'danger', 'open' => 'danger',
        'unhealthy' => 'danger', 'inspected_failed' => 'danger', 'revoked' => 'danger', 'reversed' => 'danger',

        // recovery incidents — a failure is red, work in flight is amber, a
        // verified recovery is green, and "no retry exists" is simply inert
        'recovery_failed' => 'danger', 'failed' => 'danger',
        'recovery_pending' => 'warning', 'retrying' => 'warning',
        'recovered' => 'success',
        'not_recoverable' => 'neutral', 'skipped' => 'neutral',

        // neutral — inert states
        'draft' => 'neutral', 'inactive' => 'neutral', 'archived' => 'neutral',
        'current' => 'success', 'suspended' => 'danger',
        'converted' => 'primary',
        'info' => 'primary',
        'inspected_passed' => 'primary',
        'in_transit' => 'primary',
        'dispatched' => 'primary',
        'voucher_created' => 'primary',
        'approved_for_payment' => 'primary',

        'matched' => 'success', 'exception' => 'danger', 'disputed' => 'danger',
        // item restock priority levels
        'high_priority' => 'danger',
        'medium_priority' => 'primary',
        'low_priority' => 'neutral',

        // movement types — direction of stock, not health
        'stock_in' => 'success', 'stock_out' => 'primary', 'transfer' => 'primary',
        'adjustment' => 'neutral', 'disposal' => 'danger',
        // issuance is ordinary consumption; a return is an exception worth spotting
        'issuance' => 'primary', 'return_to_supplier' => 'warning',
    ];

    $key = $variant ?? ($map[strtolower((string) $status)] ?? 'neutral');
    // Contrast checked against white and dark backgrounds:
    $styles = [
        'success' => 'bg-success-50 dark:bg-success-800 text-success-700 dark:text-success-300 ring-success-600/20 dark:ring-success-400/25',
        'warning' => 'bg-warning-50 dark:bg-warning-900 text-warning-700 dark:text-warning-300 ring-warning-600/20 dark:ring-warning-400/25',
        'danger' => 'bg-danger-50 dark:bg-danger-900 text-danger-700 dark:text-danger-300 ring-danger-600/20 dark:ring-danger-400/25',
        'primary' => 'bg-primary-50 dark:bg-primary-900 text-primary-600 dark:text-primary-400 ring-primary-600/20 dark:ring-primary-400/25',
        'neutral' => 'bg-neutral-50 dark:bg-neutral-800 text-neutral-600 dark:text-neutral-300 ring-neutral-200 dark:ring-neutral-700',
    ];

    $semanticIcons = [
        'success' => 'check-circle',
        'warning' => 'clock',
        'danger' => 'exclamation-circle',
        'primary' => 'information-circle',
        'neutral' => 'information-circle',
    ];

    $label = trim($slot) !== '' ? $slot : \Illuminate\Support\Str::headline((string) $status);
@endphp

<span {{ $attributes->merge([
    'class' => 'inline-flex shrink-0 items-center gap-1.5 px-2 py-0.5 rounded-full text-xs font-medium '
        .'ring-1 ring-inset whitespace-nowrap '.$styles[$key],
]) }}>
    @if ($dot || strtolower((string) $status) === 'approved')
        <x-ui.icon :name="$semanticIcons[$key]" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" :data-badge-icon="$semanticIcons[$key]" />
    @endif
    {{ $label }}
</span>
