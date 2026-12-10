<x-filament-panels::page>
    <form wire:submit="confirm" class="space-y-6">
        <p class="text-sm text-gray-600 dark:text-gray-400">
            {{ tn_trans('This action changes a Super Administrator identity. Confirm your password to continue; the confirmation is valid for 15 minutes in this session.') }}
        </p>

        {{ $this->form }}

        <div class="flex items-center justify-end gap-3">
            <x-filament::button type="submit" wire:loading.attr="disabled">
                {{ tn_trans('Confirm') }}
            </x-filament::button>
        </div>
    </form>
</x-filament-panels::page>
