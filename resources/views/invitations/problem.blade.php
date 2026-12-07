<x-layouts::auth :title="__('Invitation')">
    <div class="flex flex-col gap-4 text-center">
        <flux:heading size="lg">{{ __('Can’t accept this invitation') }}</flux:heading>
        <flux:text data-test="invitation-problem">{{ $message }}</flux:text>
        <flux:button :href="route('today')" variant="primary">{{ __('Go to Kippan') }}</flux:button>
    </div>
</x-layouts::auth>
