{{-- Ikon Phosphor: @include('partials.ph', ['name' => 'house', 'weight' => 'bold', 'class' => '']) --}}
{!! \App\Support\Icon::ph($name, $weight ?? 'regular', $class ?? '') !!}
