@props([
    'label' => null,
    'prize',
    'text',
])
{{-- What first place wins, set apart in the gold the app's own card wears.
     Colors inline: no mail client reads a custom property, and the layout is
     light only. Nothing blank between the tags below, for the reason in
     button.blade.php. --}}
<table width="100%" cellpadding="0" cellspacing="0" role="presentation" style="margin: 24px 0;">
<tr>
<td align="center" bgcolor="#fffbeb" style="background-color: #fffbeb; border: 2px solid #f2b441; border-radius: 12px; padding: 20px 16px; text-align: center;">@if ($label !== null)<div style="font-size: 14px; line-height: 20px; font-weight: bold; color: #6b4a06;">{{ $label }}</div>@endif
<div style="font-size: 26px; line-height: 32px; font-weight: bold; color: #0b1d3a; padding: 4px 0 6px;">{{ $prize }}</div>
<div style="font-size: 14px; line-height: 20px; color: #3f3f46;">{{ $text }}</div>
</td>
</tr>
</table>
