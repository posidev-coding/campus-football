@props([
    'url',
])
{{-- A URL written out in full, for a link the reader is meant to copy or
     forward. Its own component because the plain-text part of a mail is run
     through strip_tags (text/layout): a Markdown autolink — the URL in angle
     brackets — is a tag to strip_tags and vanishes from that part whole. --}}
<a href="{{ $url }}" style="word-break: break-all;">{{ $url }}</a>
