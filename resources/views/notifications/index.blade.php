<x-account-layout>
    <x-slot:title>Notifications</x-slot:title>
    <x-slot:heading>Notifications</x-slot:heading>
    <div>
        <p class="ds-muted">What happened to your orders, returns and listings. Read ones are kept for {{ (int) config('emall.notifications.keep_read_days', 90) }} days.</p>

        @if ($notifications->total() > 0)
            <form method="POST" action="{{ route('notifications.read-all') }}">@csrf <button type="submit" class="ds-btn ds-btn--quiet">Mark all read</button></form>
        @endif

        <ul style="list-style: none; padding: 0; margin: 1rem 0;">
            @forelse ($notifications as $n)
                <li style="padding: .75rem 0; border-top: 1px solid var(--ds-line, #ddd);">
                    @php($url = (string) ($n->data['url'] ?? ''))
                    <strong>@unless ($n->read_at)<span class="ds-visually-hidden">Unread: </span>@endunless{{ $n->data['title'] ?? 'Notification' }}</strong>
                    <p style="margin: .25rem 0;">{{ $n->data['message'] ?? '' }}</p>
                    <small>{{ $n->created_at->diffForHumans() }}@if ($url !== '') · <a href="{{ $url }}">{{ $n->data['action'] ?? 'Open' }}</a>@endif</small>
                </li>
            @empty
                <li>No notifications yet.</li>
            @endforelse
        </ul>

        {{ $notifications->links() }}
    </div>
</x-account-layout>
