@php
    use App\Support\Brand;
@endphp

{{-- The two one-off member messages: the season's thank-you and the bowl
     opening (App\Notifications\MemberMessageNotification). The notification
     decides the order; this only draws five kinds of block.

     Nothing here may be indented: four leading spaces is a Markdown code
     block. A `link` block writes its URL out in full on the line under its
     text, through x-mail::plain-link — NOT as a Markdown autolink in angle
     brackets, which the plain-text part strips as a tag, URL and all. The
     two spaces printed after the text are a Markdown line break, so the URL
     starts on a line of its own instead of breaking mid-word at 390px. A
     button's label is the only place a name somebody typed (a Bowl Group's)
     appears; it is escaped here and the button component prints it outside
     Markdown. --}}
<x-mail::message :unsubscribeUrl="$unsubscribeUrl" unsubscribeLabel="Stop pick'em emails">
# {{ $greeting }}

@foreach ($blocks as $block)
@if ($block['type'] === 'button')
<x-mail::button :url="$block['url']">
{{ $block['label'] }}
</x-mail::button>

@elseif ($block['type'] === 'link')
{{ $block['text'] }}{{ '  ' }}
<x-mail::plain-link :url="$block['url']" />

@elseif ($block['type'] === 'prize')
<x-mail::prize :label="$block['label']" :prize="$block['prize']" :text="$block['text']" />

@elseif ($block['type'] === 'heading')
## {{ $block['text'] }}

@else
{{ $block['text'] }}

@endif
@endforeach
— {{ Brand::name() }}
</x-mail::message>
