<x-app-layout>
    @php($nameComponents = $user->nameComponents())
    <x-ui.page-header
        :title="$user->name"
        :breadcrumbs="[
            'Home' => route(\App\Support\AuthenticationContext::dashboardRoute()),
            'User Management' => route(\App\Support\AuthenticationContext::administrationRoute('users.index')),
            $user->name => null,
        ]">
        @if ($canManage)
            <x-slot:actions>
                <div class="flex flex-wrap items-center gap-2">
                    @if ($canUnlock)
                        <form method="POST" action="{{ route(\App\Support\AuthenticationContext::administrationRoute('users.unlock'), $user) }}"
                              data-confirm-title="Unlock account?"
                              data-confirm-message="This will allow the user to attempt signing in again."
                              data-confirm-label="Unlock Account">
                            @csrf
                            @method('PATCH')
                            <x-ui.button type="submit" data-loading-text="Unlocking account...">
                                Unlock Account
                            </x-ui.button>
                        </form>
                    @endif
                    <x-ui.button variant="secondary" :href="route(\App\Support\AuthenticationContext::administrationRoute('users.edit'), $user)" icon="pencil-square">
                        Edit
                    </x-ui.button>
                    @if (! $user->isPendingActivation() && ! $user->isCancelled() && ! $user->hasVerifiedEmail())
                        <form method="POST" action="{{ route(\App\Support\AuthenticationContext::administrationRoute('users.verification.send'), $user) }}">
                            @csrf
                            <x-ui.button type="submit" variant="secondary" data-loading-text="Sending activation email...">
                                Resend Activation
                            </x-ui.button>
                        </form>
                    @endif
                    @if ($user->isPendingActivation())
                        <x-ui.button
                            type="button"
                            variant="danger"
                            x-on:click="$dispatch('open-cancel-activation', { actionUrl: {{ Illuminate\Support\Js::from(route(\App\Support\AuthenticationContext::administrationRoute('users.cancel-invitation'), $user)) }}, accountName: {{ Illuminate\Support\Js::from($user->name) }}, userId: {{ Illuminate\Support\Js::from($user->getKey()) }} })">
                            Cancel Activation
                        </x-ui.button>
                    @elseif ($user->isCancelled())
                        <form method="POST" action="{{ route(\App\Support\AuthenticationContext::administrationRoute('users.cancellation-notification.send'), $user) }}">
                            @csrf
                            <x-ui.button type="submit" variant="secondary" data-loading-text="Sending cancellation notice...">
                                Resend Cancellation Notice
                            </x-ui.button>
                        </form>
                    @endif
                    @unless ($user->is(auth()->user()))
                        @if ($user->isArchived())
                            @can(\App\Enums\Permission::ManageArchive->value)
                                <form method="POST" action="{{ route(\App\Support\AuthenticationContext::administrationRoute('users.unarchive'), $user) }}"
                                      data-confirm-title="Restore User Account"
                                      data-confirm-message="Restore account for {{ $user->name }} ({{ $user->email }}) to active status? Duplicate email or account ID checks will be enforced."
                                      data-confirm-label="Restore Account">
                                    @csrf
                                    <x-ui.button
                                        type="submit"
                                        variant="secondary"
                                        icon="arrow-path"
                                        data-loading-text="Restoring account...">
                                        Restore Account
                                    </x-ui.button>
                                </form>
                            @endcan
                        @elseif (! $user->isPendingActivation())
                            @php($willReinvite = ! $user->isActive() && $user->requiresActivation())
                            <form method="POST" action="{{ route(\App\Support\AuthenticationContext::administrationRoute('users.toggle-status'), $user) }}"
                                  data-confirm-title="{{ $willReinvite ? 'Re-invite user?' : 'Confirm account status change' }}"
                                  data-confirm-message="{{ $willReinvite ? 'This will return the account to Pending Activation and send a new invitation.' : 'Are you sure you want to '.($user->isActive() ? 'deactivate' : 'reactivate').' this user?' }}"
                                  data-confirm-label="{{ $willReinvite ? 'Re-invite' : ($user->isActive() ? 'Deactivate' : 'Reactivate') }}"
                                  @if (auth()->user()?->isSuperAdministrator() && $user->isActive()) data-super-admin-deactivate="true" @endif>
                                @csrf
                                @method('PATCH')
                                <x-ui.button
                                    type="submit"
                                    data-loading-text="{{ $willReinvite ? 'Sending invitation...' : 'Updating account...' }}"
                                    :variant="$user->isActive() ? 'secondary' : 'primary'">
                                    {{ $willReinvite ? 'Re-invite' : ($user->isActive() ? 'Deactivate' : 'Reactivate') }}
                                </x-ui.button>
                            </form>

                            @can(\App\Enums\Permission::ManageArchive->value)
                                @unless ($user->isProtected())
                                    <x-ui.button
                                        type="button"
                                        variant="danger"
                                        @click="$dispatch('open-archive-modal', {
                                            actionUrl: '{{ route(\App\Support\AuthenticationContext::administrationRoute('users.archive'), $user) }}',
                                            title: '{{ addslashes($user->name) }}',
                                            identifier: '{{ $user->accountIdentifierLabel() }}: {{ addslashes($user->employee_id ?? 'N/A') }} · {{ addslashes($user->email) }}',
                                            context: 'Role: {{ addslashes($user->role?->label() ?? 'Staff') }}',
                                            type: 'User Account',
                                            presets: [
                                                'Employee resignation / separation from hospital',
                                                'Contract ended / tenure completed',
                                                'Department transfer / role access revoked',
                                                'Duplicate user account profile'
                                            ]
                                        })">
                                        Archive User
                                    </x-ui.button>
                                @endunless
                            @endcan
                        @endif
                    @endunless
                </div>
            </x-slot:actions>
        @endif
    </x-ui.page-header>

    @if ($errors->any() && ! $errors->cancelActivation->any())
        <x-ui.alert variant="danger" class="mt-4" title="Operation refused">
            <ul class="space-y-0.5 list-disc list-inside">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </x-ui.alert>
    @endif

    @if ($user->isArchived())
        <x-ui.alert variant="neutral" title="Archived Account" class="mt-4">
            This user account is archived and deactivated. Historical inventory movements, procurement orders, and audit logs remain preserved with full attribution.
        </x-ui.alert>
    @endif

    <div class="grid gap-6 lg:grid-cols-3">
        <div class="lg:col-span-1 space-y-6">
            <x-ui.card title="Account">
                <div class="flex items-center gap-3">
                    <x-ui.avatar :user="$user" size="lg" />
                    <div class="min-w-0">
                        <p class="text-sm font-semibold text-neutral-900 truncate">{{ $user->name }}</p>
                        <p class="text-xs text-neutral-500 truncate">{{ $user->email }}</p>
                    </div>
                </div>

                <dl class="mt-5 space-y-3 text-sm">
                    <div class="flex items-start justify-between gap-3">
                        <dt class="text-neutral-500">Surname</dt>
                        <dd class="text-neutral-800">{{ $nameComponents['surname'] ?? '—' }}</dd>
                    </div>
                    <div class="flex items-start justify-between gap-3">
                        <dt class="text-neutral-500">First Name</dt>
                        <dd class="text-neutral-800">{{ $nameComponents['first_name'] ?? '—' }}</dd>
                    </div>
                    <div class="flex items-start justify-between gap-3">
                        <dt class="text-neutral-500">Middle Name</dt>
                        <dd class="text-neutral-800">{{ $nameComponents['middle_name'] ?? '—' }}</dd>
                    </div>
                    <div class="flex items-start justify-between gap-3">
                        <dt class="text-neutral-500">Role</dt>
                        <dd>
                            <x-ui.badge :variant="$user->isAdministrator() ? 'primary' : 'neutral'">
                                {{ $user->role->label() }}
                            </x-ui.badge>
                            @if ($user->isProtected())
                                <x-ui.badge variant="warning">Protected</x-ui.badge>
                            @endif
                        </dd>
                    </div>
                    <div class="flex items-start justify-between gap-3">
                        <dt class="text-neutral-500">Status</dt>
                        <dd>
                            <x-ui.badge :status="$user->status->value" dot>{{ $user->status->label() }}</x-ui.badge>
                            @if (! $user->isPendingActivation() && ! $user->isCancelled() && ! $user->hasVerifiedEmail())
                                <x-ui.badge status="pending" dot>Pending Email Verification</x-ui.badge>
                            @endif
                            @if ($user->isTemporarilyLocked())
                                <x-ui.badge variant="warning" class="mt-1">Temporarily Locked</x-ui.badge>
                                <span class="mt-1 block text-right text-xs text-neutral-500">
                                    Until {{ $user->loginRestrictionUntil()->timezone(config('app.timezone'))->format('M d, Y g:i A') }}
                                </span>
                            @endif
                            @if (filled($user->sas_user_id))
                                <x-ui.badge variant="primary" class="mt-1">SAS Linked</x-ui.badge>
                            @endif
                        </dd>
                    </div>
                    <div class="flex items-start justify-between gap-3">
                        <dt class="text-neutral-500">{{ $user->accountIdentifierLabel() }}</dt>
                        <dd class="font-mono text-xs text-neutral-800">{{ $user->employee_id ?? '—' }}</dd>
                    </div>
                    @if (filled($user->sas_user_id))
                        <div class="flex items-start justify-between gap-3">
                            <dt class="text-neutral-500">Administration (SAS) ID</dt>
                            <dd class="font-mono text-xs text-neutral-800 dark:text-neutral-200">{{ $user->sas_user_id }}</dd>
                        </div>
                    @endif
                    <div class="flex items-start justify-between gap-3">
                        <dt class="text-neutral-500">Department</dt>
                        <dd class="text-neutral-800">{{ $user->department ?? '—' }}</dd>
                    </div>
                    <div class="flex items-start justify-between gap-3">
                        <dt class="text-neutral-500">Contact</dt>
                        <dd class="text-neutral-800">{{ $user->phone ?? '—' }}</dd>
                    </div>
                    <div class="flex items-start justify-between gap-3">
                        <dt class="text-neutral-500">Last sign-in</dt>
                        <dd class="text-neutral-800">{{ $user->last_login_at?->format('M d, Y g:i A') ?? 'Never' }}</dd>
                    </div>
                    <div class="flex items-start justify-between gap-3">
                        <dt class="text-neutral-500">Added</dt>
                        <dd class="text-neutral-800">{{ $user->created_at?->format('M d, Y') ?? '—' }}</dd>
                    </div>
                </dl>
            </x-ui.card>

            @if ($user->isCancelled())
                <x-ui.card title="Activation Cancellation">
                    <dl class="space-y-3 text-sm">
                        <div>
                            <dt class="text-xs font-medium text-neutral-500 dark:text-neutral-400">Reason</dt>
                            <dd class="mt-0.5 text-neutral-900 dark:text-neutral-100">{{ $user->activation_cancellation_reason?->label() ?? 'Not recorded' }}</dd>
                        </div>
                        @if (filled($user->activation_cancellation_details))
                            <div>
                                <dt class="text-xs font-medium text-neutral-500 dark:text-neutral-400">Additional Details</dt>
                                <dd class="mt-0.5 break-words text-neutral-900 dark:text-neutral-100">{{ $user->activation_cancellation_details }}</dd>
                            </div>
                        @endif
                        <div>
                            <dt class="text-xs font-medium text-neutral-500 dark:text-neutral-400">Cancelled</dt>
                            <dd class="mt-0.5 text-neutral-900 dark:text-neutral-100">
                                {{ $user->activation_cancelled_at?->timezone(config('app.timezone'))->format('M d, Y g:i A') ?? 'Not recorded' }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs font-medium text-neutral-500 dark:text-neutral-400">Cancelled By</dt>
                            <dd class="mt-0.5 text-neutral-900 dark:text-neutral-100">{{ $user->activationCancelledBy?->name ?? 'System' }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs font-medium text-neutral-500 dark:text-neutral-400">Cancellation Notice</dt>
                            <dd class="mt-0.5 text-neutral-900 dark:text-neutral-100">
                                {{ $user->activation_cancellation_notice_sent_at
                                    ? 'Sent '.$user->activation_cancellation_notice_sent_at->timezone(config('app.timezone'))->format('M d, Y g:i A')
                                    : 'Not sent' }}
                            </dd>
                        </div>
                    </dl>
                </x-ui.card>
            @endif

        </div>

        <div class="lg:col-span-2">
            {{-- This history is the reason accounts are deactivated rather than
                 deleted: every row below names this person. --}}
            <x-ui.card
                title="Recent Stock Movements"
                subtitle="The 10 most recent movements recorded by this account."
                :padding="false">
                <x-ui.table :sticky-header="false">
                    <x-ui.table.head>
                        <x-ui.table.th>Item</x-ui.table.th>
                        <x-ui.table.th>Type</x-ui.table.th>
                        <x-ui.table.th numeric>Qty</x-ui.table.th>
                        <x-ui.table.th>From</x-ui.table.th>
                        <x-ui.table.th>To</x-ui.table.th>
                        <x-ui.table.th>Recorded</x-ui.table.th>
                    </x-ui.table.head>
                    <tbody>
                        @forelse ($recentMovements as $movement)
                            <x-ui.table.row>
                                <x-ui.table.td>
                                    <span class="font-medium text-neutral-900">{{ $movement->item?->name ?? '—' }}</span>
                                    @if ($movement->item?->sku)
                                        <span class="block text-xs text-neutral-500">{{ $movement->item->sku }}</span>
                                    @endif
                                </x-ui.table.td>
                                <x-ui.table.td>
                                    <x-ui.badge :status="$movement->movement_type->value">
                                        {{ $movement->movement_type->label() }}
                                    </x-ui.badge>
                                </x-ui.table.td>
                                <x-ui.table.td numeric>{{ number_format($movement->quantity) }}</x-ui.table.td>
                                <x-ui.table.td muted>{{ $movement->fromLocation?->name ?? '—' }}</x-ui.table.td>
                                <x-ui.table.td muted>{{ $movement->toLocation?->name ?? '—' }}</x-ui.table.td>
                                <x-ui.table.td muted>{{ $movement->moved_at?->format('M d, Y g:i A') ?? '—' }}</x-ui.table.td>
                            </x-ui.table.row>
                        @empty
                            <x-ui.table.empty artwork="logistics"
                                :colspan="6"
                                icon="arrows-right-left"
                                title="No movements recorded"
                                message="Stock this person records will be listed here." />
                        @endforelse
                    </tbody>
                </x-ui.table>
            </x-ui.card>
        </div>
    </div>

    @if ($canManage)
        @include('admin.users.partials.cancel-activation-modal')
    @endif
</x-app-layout>
