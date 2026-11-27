{{-- Laravel ships its own errors::404 page, and an exact status wins over the
     4xx fallback — so this file exists only to hand 404 to errors/4xx. --}}
@include('errors.4xx')
