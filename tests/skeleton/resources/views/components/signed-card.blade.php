@php
/**
 * @bladestan-signature
 * @var string $title
 * @var string $size
 * @var string $color
 * @var string $user_id
 * @var \Illuminate\View\ComponentSlot $footer
 */
@endphp
@aware(['color'])
@props(['title', 'size' => 'md'])
<div>{{ $title }}{{ $size }}{{ $color }}{{ $footer }}</div>
