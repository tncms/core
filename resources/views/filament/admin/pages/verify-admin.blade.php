<x-filament-panels::page>
    <div class="space-y-6">
        @if ($message)
            <div role="status" @class([
                'rounded-lg p-4 text-sm',
                'bg-success-50 text-success-800 dark:bg-success-500/10 dark:text-success-300' => $message['tone'] === 'success',
                'bg-warning-50 text-warning-800 dark:bg-warning-500/10 dark:text-warning-300' => $message['tone'] === 'warning',
                'bg-danger-50 text-danger-800 dark:bg-danger-500/10 dark:text-danger-300' => $message['tone'] === 'danger',
            ])>{{ $message['text'] }}</div>
        @endif

        <x-filament::section>
            <x-slot name="heading">{{ tn_trans('Your account') }}</x-slot>
            <dl class="grid gap-2 text-sm sm:grid-cols-[12rem_1fr]">
                <dt class="font-medium text-gray-600 dark:text-gray-400">{{ tn_trans('E-mail address') }}</dt>
                <dd class="break-all">{{ $email ?? '—' }}</dd>
                <dt class="font-medium text-gray-600 dark:text-gray-400">{{ tn_trans('Status') }}</dt>
                <dd>
                    @if ($verified)
                        <x-filament::badge color="success">{{ tn_trans('Verified') }}</x-filament::badge>
                    @else
                        <x-filament::badge color="warning">{{ tn_trans('Not verified') }}</x-filament::badge>
                    @endif
                </dd>
            </dl>

            @unless ($verified)
                <div class="mt-4 space-y-3">
                    @if ($mail['deliverable'])
                        <p class="text-sm text-gray-600 dark:text-gray-400">
                            {{ tn_trans('We send a link to this address. Open it while signed in to this account. The link is valid for :minutes minutes; you can request it :max times every :window minutes.', ['minutes' => $expiry, 'max' => $sendMax, 'window' => $sendWindow]) }}
                        </p>
                        <x-filament::button wire:click="send" wire:loading.attr="disabled">
                            {{ tn_trans('Send verification link') }}
                        </x-filament::button>
                    @else
                        <div role="alert" class="rounded-lg bg-danger-50 p-4 text-sm text-danger-800 dark:bg-danger-500/10 dark:text-danger-300">
                            <p class="font-medium">{{ tn_trans('E-mail delivery is not available, so your address cannot be verified yet.') }}</p>
                            <p class="mt-1">
                                @if (! $showMailDetail)
                                    {{ tn_trans('Ask a Super Administrator to configure e-mail delivery.') }}
                                @else
                                @switch($mail['reason'])
                                    @case('mailer_does_not_deliver')
                                        {{ tn_trans('The current mailer (:mailer) only records messages and delivers nothing. Configure SMTP or another delivering transport.', ['mailer' => $mail['mailer']]) }}
                                        @break
                                    @case('smtp_not_configured')
                                        {{ tn_trans('SMTP is selected but no SMTP host is configured.') }}
                                        @break
                                    @case('sender_missing')
                                        {{ tn_trans('No sender address is configured.') }}
                                        @break
                                    @default
                                        {{ tn_trans('No usable mailer is configured.') }}
                                @endswitch
                                @endif
                            </p>
                            <p class="mt-1">{{ tn_trans('This does not block Core updates: e-mail verification is not required to upgrade.') }}</p>
                            @if ($mailSettingsUrl)
                                <p class="mt-2"><a class="font-medium underline" href="{{ $mailSettingsUrl }}">{{ tn_trans('Open mail settings') }}</a></p>
                            @endif
                        </div>
                    @endif
                </div>
            @endunless
        </x-filament::section>

        @if ($accounts !== [])
            <x-filament::section>
                <x-slot name="heading">{{ tn_trans('Super Administrator accounts') }}</x-slot>
                <p class="mb-3 text-sm text-gray-600 dark:text-gray-400">
                    {{ tn_trans('Each account owner verifies their own address. Verification does not prove that a Super Administrator role was legitimately assigned and does not approve a security identity cutover.') }}
                </p>
                <ul class="divide-y divide-gray-200 text-sm dark:divide-white/10">
                    @foreach ($accounts as $account)
                        <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                            <span class="break-all">#{{ $account['id'] }} {{ $account['name'] }} &lt;{{ $account['email'] }}&gt;@if ($account['id'] === $currentId) ({{ tn_trans('you') }})@endif</span>
                            @if ($account['verified'])
                                <x-filament::badge color="success">{{ tn_trans('Verified') }}</x-filament::badge>
                            @else
                                <x-filament::badge color="warning">{{ tn_trans('Not verified') }}</x-filament::badge>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </x-filament::section>
        @endif

        @if ($updaterUrl)
            <p class="text-sm">
                <a class="font-medium text-primary-600 underline dark:text-primary-400" href="{{ $updaterUrl }}">{{ tn_trans('Return to the Core updater') }}</a>
            </p>
        @endif
    </div>
</x-filament-panels::page>
