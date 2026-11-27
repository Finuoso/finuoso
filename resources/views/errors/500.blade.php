{{-- Laravel ships its own errors::500 page, and an exact status wins over the
     5xx fallback — so this file exists only to hand 500 to errors/5xx. --}}
@include('errors.5xx')
