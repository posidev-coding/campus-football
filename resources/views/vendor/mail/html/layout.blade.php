<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml" lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<title>{{ config('app.name') }}</title>
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<style>
@media only screen and (max-width: 600px) {
.inner-body {
width: 100% !important;
}

.footer {
width: 100% !important;
}
}

@media only screen and (max-width: 500px) {
.button {
width: 100% !important;
}
}
</style>
@php
    /*
     * Under the seasonal skin a link in the body is the skin's link blue, the
     * one the app draws its own links in: the share link in the opening mail, the URL
     * under a button. It is set here because the theme stylesheet is a static
     * file. CssToInlineStyles reads <style> blocks as well as the theme, and
     * this selector outranks the theme's `a`. A button is an anchor too, and
     * its label stays white. The header's night is as wide as the body, so it
     * narrows with it. With no skin the block is not printed at all.
     */
    $link = App\Support\Skin::color('frost');
@endphp
@if ($link !== null)
<style>
.inner-body a:not(.button) {
color: {{ $link }};
}

@media only screen and (max-width: 600px) {
.night {
width: 100% !important;
}
}
</style>
@endif
{!! $head ?? '' !!}
</head>
<body>

{{-- The paper goes from cream to snow under the seasonal skin, inline so it
     beats the theme stylesheet's `.wrapper` and `.body` — and absent, byte
     for byte, with no skin. --}}
@php $paper = App\Support\Skin::color('snow'); @endphp
<table class="wrapper" width="100%" cellpadding="0" cellspacing="0" role="presentation"@if ($paper !== null) style="background-color: {{ $paper }};"@endif>
<tr>
<td align="center">
<table class="content" width="100%" cellpadding="0" cellspacing="0" role="presentation">
{!! $header ?? '' !!}

<!-- Email Body -->
<tr>
<td class="body" width="100%" cellpadding="0" cellspacing="0" style="border: hidden !important;@if ($paper !== null) background-color: {{ $paper }};@endif">
<table class="inner-body" align="center" width="570" cellpadding="0" cellspacing="0" role="presentation">
<!-- Body content -->
<tr>
<td class="content-cell">
{!! Illuminate\Mail\Markdown::parse($slot) !!}

{!! $subcopy ?? '' !!}
</td>
</tr>
</table>
</td>
</tr>

{!! $footer ?? '' !!}
</table>
</td>
</tr>
</table>
</body>
</html>
