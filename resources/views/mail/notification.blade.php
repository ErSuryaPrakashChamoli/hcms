<x-mail::message>
{!! nl2br(e($bodyText)) !!}

Thanks,<br>
{{ config('humiq.name') }}
</x-mail::message>
