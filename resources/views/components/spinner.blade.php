@props(['class' => 'h-5 w-5', 'label' => null])

<svg {{ $attributes->merge(['class' => 'animate-spin '.$class]) }} viewBox="0 0 24 24" fill="none"
    stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
    xmlns="http://www.w3.org/2000/svg"
    @if ($label) role="status" aria-label="{{ $label }}" @else aria-hidden="true" @endif>
    <path d="M21 12a9 9 0 1 1-6.219-8.56" />
</svg>
