<x-mail::message>
{!! nl2br(e($bodyText)) !!}

@if ($action ?? null)
<x-mail::button :url="$action['url']">
{{ $action['label'] }}
</x-mail::button>
@endif

Thanks,<br>
{{ config('humiq.name') }}
</x-mail::message>
