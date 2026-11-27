{{-- Laravel ships its own errors::503 page, and an exact status wins over the
     5xx fallback — so this file exists only to hand 503 to errors/5xx. --}}
@include('errors.5xx')
