@props(['url'])
@php
    use App\Support\Brand;
    use App\Support\Skin;

    /*
     * THE SEASONAL SKIN reaches mail here, so the opening mail matches the
     * app it links to: the wordmark in snow on the night, and the field under
     * it. The field is a PNG of x-skin.scene, because Gmail strips SVG, and
     * its snowbank is the color of the paper the mail is printed on. It is
     * exactly as wide as the body below it, and a client that blocks images
     * still shows the night band with the wordmark on it.
     *
     * Every color is inline for the reason every color in this file is, and
     * each one falls back to exactly what it was: with no skin Skin answers
     * null and this header is the one that always shipped.
     */
    $band = Skin::color('midnight');
    $field = Skin::image('mail-header');
@endphp
<tr>
<td class="header"@if ($band !== null) style="padding: 0;"@endif>
@if ($band !== null)
<table class="night" align="center" width="570" cellpadding="0" cellspacing="0" role="presentation" style="background-color: {{ $band }}; margin: 0 auto; width: 570px;">
<tr>
<td align="center" style="background-color: {{ $band }}; padding: 25px 0 10px;">
@endif
{{--
    The lockup, in the shape the app uses everywhere else — a mark beside two
    lines of text — but built from an <img> and a table rather than inline SVG.

    Gmail STRIPS <svg> entirely, so `x-brand.mark` cannot be reused and the mark
    has to be a raster. `icon-192` is the smallest shipped PNG that still holds
    up scaled down, and it comes from Brand, so an upload on the App Branding
    page reaches the email too.

    The wordmark is real text, not part of the image, so it survives a client
    blocking images — which is the state a first email from an unknown sender is
    most likely to be read in. It will NOT render in Archivo: email clients do
    not load webfonts reliably, so the stack degrades to the system grotesque
    and the tracking does the recognising.

    Colors are INLINE rather than in the theme stylesheet because that file is
    read with file_get_contents, not rendered as Blade — it cannot call Brand,
    so anything the admin can retint has to be set here.
--}}
<a href="{{ $url }}" style="display: inline-block; text-decoration: none;">
<table cellpadding="0" cellspacing="0" role="presentation" style="margin: 0 auto;">
<tr>
<td style="padding-right: 10px; vertical-align: middle;">
<img src="{{ Brand::asset('icon-192') }}" width="36" height="36" alt="" style="display: block; width: 36px; height: 36px; border: 0;">
</td>
<td style="vertical-align: middle; text-align: left;">
<span style="display: block; font-size: 10px; font-weight: 600; letter-spacing: 3px; text-transform: uppercase; color: {{ Skin::color('mist') ?? '#71717a' }}; line-height: 1.1;">{{ Brand::wordmark()['lead'] }}</span>
<span style="display: block; font-size: 21px; font-weight: 800; letter-spacing: -0.5px; color: {{ Skin::color('snow') ?? Brand::color('ink') }}; line-height: 1.1;">{{ Brand::wordmark()['main'] }}</span>
</td>
</tr>
</table>
</a>
@if ($field !== null)
</td>
</tr>
<tr>
<td style="background-color: {{ Skin::color('snow') }}; font-size: 0; line-height: 0;">
<img src="{{ $field }}" width="570" alt="" style="display: block; width: 100%; height: auto; border: 0;">
</td>
</tr>
</table>
@endif
</td>
</tr>
