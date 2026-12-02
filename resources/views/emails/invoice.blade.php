<x-mail::message>
@foreach ($paragraphs as $paragraph)
{{ $paragraph }}

@endforeach
Invoice {{ $invoiceNumber }} from {{ $organizationName }} is attached as a PDF.
</x-mail::message>
