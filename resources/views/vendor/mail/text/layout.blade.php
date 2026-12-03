{!! strip_tags($header ?? '') !!}

{{-- EA-8 E-1: EmallNotification::plain() escapes Markdown marks for the HTML part; the plain-text part must show the words as written. --}}
{!! \App\Notifications\EmallNotification::unescapeMarkdown(strip_tags($slot)) !!}
@isset($subcopy)

{!! strip_tags($subcopy) !!}
@endisset

{!! strip_tags($footer ?? '') !!}
