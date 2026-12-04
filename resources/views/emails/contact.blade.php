<x-mail::message>
@foreach ($paragraphs as $lines)
@foreach ($lines as $line)
{{ $line }}{{ $loop->last ? '' : '  ' }}
@endforeach

@endforeach
</x-mail::message>
