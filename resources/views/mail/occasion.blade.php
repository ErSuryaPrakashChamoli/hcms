<x-mail::message>
<div style="text-align: center; font-size: 52px; line-height: 64px; margin-bottom: 8px;">{{ $emoji }}</div>

<div style="text-align: center; font-size: 22px; line-height: 30px; font-weight: bold; margin-bottom: 20px;">{{ $heading }}</div>

<div style="text-align: center;">{!! nl2br(e($bodyText)) !!}</div>

@if ($action ?? null)
<x-mail::button :url="$action['url']">
{{ $action['label'] }}
</x-mail::button>
@endif

</x-mail::message>
