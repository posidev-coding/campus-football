@props([
    'url',
    'color' => 'primary',
    'align' => 'center',
])
<table class="action" align="{{ $align }}" width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td align="{{ $align }}">
<table width="100%" border="0" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td align="{{ $align }}">
<table border="0" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td>
{{-- The primary button takes the skin's action color, so the mail's one
     button and the app's are the same frost. Only the primary: green and red
     mean what they mean. The four borders ARE the button's padding (the
     theme draws it that way so Outlook keeps it), so they are re-colored
     with the fill. --}}
@php $frost = in_array($color, ['primary', 'blue'], true) ? App\Support\Skin::color('frost') : null; @endphp
<a href="{{ $url }}" class="button button-{{ $color }}" target="_blank" rel="noopener"@if ($frost !== null) style="background-color: {{ $frost }}; border-color: {{ $frost }};"@endif>{!! $slot !!}</a>
</td>
</tr>
</table>
</td>
</tr>
</table>
</td>
</tr>
</table>
