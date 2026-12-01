{{--
  disc-opening: what a browse page shows while the whole shop is empty (EA-5, U-01). The ticket-stub empty state with the same three
  ways on as the home page: sell, read how Emall works, sign in. Nothing here points back into browsing, so an empty shop never loops.
  Props: title (what this page would have listed), icon='store'. Slot: optional sentence that replaces the default one.
--}}
@props(['title', 'icon' => 'store'])
<x-ds.empty-state :title="$title" :icon="$icon" {{ $attributes }}>
    @if (trim((string) $slot) !== ''){{ $slot }}@else Emall is opening and sellers are setting up their stores, so nothing is for sale yet. Products appear here as soon as their listings are approved.@endif
    <x-slot:actions>
        <x-ds.button :href="route('sell.start')" iconRight="arrow-right">Sell on Emall</x-ds.button>
        <x-ds.button :href="route('help.index')" variant="quiet">How Emall works</x-ds.button>
        @guest<x-ds.button :href="\App\Support\CentralSignIn::login()" variant="link">Sign in</x-ds.button>@endguest
    </x-slot:actions>
</x-ds.empty-state>
