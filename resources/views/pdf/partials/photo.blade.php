{{-- Foto opcional del producto, para reconocer el elemento. Sin foto no se muestra nada. --}}
@if ($photo)
    <div style="margin: 0 0 8pt;"><img src="{{ $photo }}" alt="Foto de {{ $name }}" style="max-width: 220pt; max-height: 140pt; border: 1px solid #E2DFD8; border-radius: 4pt;"></div>
@endif
