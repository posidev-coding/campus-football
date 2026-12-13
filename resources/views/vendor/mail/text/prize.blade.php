@props([
    'label' => null,
    'prize',
    'text',
])
{{ $label === null ? $prize : $label.': '.$prize }}
{{ $text }}
