@props([
    'label' => null,
    'prize',
    'text',
])
{{-- What first place wins. Under the seasonal skin it is the gold gift card
     from the Challenge's own page, as a PICTURE: no mail client draws foil, a
     ribbon or a bow. The prize is in its alt and in the line under it, so a
     client that blocks images still says it, on gold. With no skin it is the
     plain gold panel.

     The picture has the prize drawn into it. Change Bowl::PRIZE or
     Bowl::CHALLENGE and it has to be drawn again (docs/ui-system.md).

     Colors inline: no mail client reads a custom property, and the layout is
     light only. Nothing blank between the tags below, for the reason in
     button.blade.php. --}}
@php
    $card = App\Support\Skin::image('gift-card');
    $alt = 'First place: '.$prize.'. '.App\Support\Bowl::CHALLENGE.'.';
@endphp
<table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="margin: 24px 0;">
<tr>
@if ($card !== null)
<td align="center" style="text-align: center;">
<img src="{{ $card }}" width="358" alt="{{ $alt }}" style="display: block; width: 100%; max-width: 358px; height: auto; margin: 0 auto; border: 0; border-radius: 16px; background-color: #f0ca64; color: #221600; font-size: 18px; line-height: 26px; font-weight: bold;">
<div style="font-size: 16px; line-height: 24px; font-weight: bold; color: #0b1d3a; padding: 14px 0 0;">{{ $text }}</div>
</td>
@else
<td align="center" bgcolor="#fffbeb" style="background-color: #fffbeb; border: 2px solid #f2b441; border-radius: 12px; padding: 20px 16px; text-align: center;">@if ($label !== null)<div style="font-size: 14px; line-height: 20px; font-weight: bold; color: #6b4a06;">{{ $label }}</div>@endif
<div style="font-size: 26px; line-height: 32px; font-weight: bold; color: #0b1d3a; padding: 4px 0 6px;">{{ $prize }}</div>
<div style="font-size: 14px; line-height: 20px; color: #3f3f46;">{{ $text }}</div>
</td>
@endif
</tr>
</table>
