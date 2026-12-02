{{-- Ikon status beranimasi (Docs/DESIGN.md 22.1). Markup sama dengan statusIcon() di resources/js/ui.js. --}}
@php($type = $type ?? 'success')
<span class="status-icon is-{{ $type }}" aria-hidden="true"><span class="status-icon-ring"></span><svg viewBox="0 0 52 52">
@if($type === 'success')<path class="status-icon-mark" pathLength="1" d="M16 26.5l6.5 6.5L36.5 19"/>
@else<path class="status-icon-mark" pathLength="1" d="M26 15v13"/><path class="status-icon-dot" d="M26 36.5v.5"/>@endif
</svg></span>
