@props([
    'url',
    'color' => 'primary',
    'align' => 'center',
])
@php
    /*
     * The primary button takes the seasonal skin's button color, so the mail's
     * one button and the app's are the same berry. Only the primary: green and
     * red mean what they mean. The four borders ARE the button's padding (the
     * theme draws it that way so Outlook keeps it), so they are re-colored
     * with the fill.
     *
     * COMPUTED UP HERE, ABOVE THE TABLE, AND NOWHERE BELOW IT. This component
     * renders inside the message body, which Markdown parses — and a blank
     * line ends an HTML block. A comment or a directive on a line of its own
     * between the tags leaves exactly that blank line, the anchor below stops
     * being HTML, and whatever the caller put in the slot (a group's name) is
     * read as Markdown: `[x](https://…)` becomes a live link.
     */
    $berry = in_array($color, ['primary', 'blue'], true) ? App\Support\Skin::color('berry') : null;
@endphp
<table class="action" align="{{ $align }}" width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td align="{{ $align }}">
<table width="100%" border="0" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td align="{{ $align }}">
<table border="0" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td>
<a href="{{ $url }}" class="button button-{{ $color }}" target="_blank" rel="noopener"@if ($berry !== null) style="background-color: {{ $berry }}; border-color: {{ $berry }};"@endif>{!! $slot !!}</a>
</td>
</tr>
</table>
</td>
</tr>
</table>
</td>
</tr>
</table>
